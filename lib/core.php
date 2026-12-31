<?php declare(strict_types=1);
// 公共部分：配置、数据库、来源识别、限频、票据、响应

foreach (['JWTExceptionWithPayloadInterface', 'BeforeValidException', 'ExpiredException', 'SignatureInvalidException', 'Key', 'JWT'] as $c) {
    require_once __DIR__ . '/../third_party/php-jwt/' . $c . '.php';
}

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

const LG_PROTO = 1;
const LG_DB = '/data/lg.sqlite';
const LG_KEYS = '/run/lg';
const MIB = 1048576;
const CHECKS = ['loss', 'route', 'mtr', 'isp'];
const ISPS = ['telecom', 'unicom', 'mobile'];

final class HttpError extends RuntimeException
{
    public function __construct(public int $status, string $msg, public int $retry = 0)
    {
        parent::__construct($msg);
    }
}

function now(): int
{
    // 模拟时钟只对 CLI 测试有效
    return PHP_SAPI === 'cli' && isset($GLOBALS['LG_NOW']) ? (int)$GLOBALS['LG_NOW'] : time();
}

function load_config(string $file = '/app/config.php'): void
{
    if (!is_file($file)) {
        throw new RuntimeException('缺少 config.php');
    }
    require_once $file;
    date_default_timezone_set('Asia/Shanghai');
    $https = '#^https://[a-z0-9.-]+(:\d+)?$#';
    $get = fn(string $k) => defined($k) ? constant($k) : null;
    $role = $get('LG_ROLE');
    if (!in_array($role, ['controller', 'node'], true)) {
        throw new RuntimeException('LG_ROLE 只能是 controller 或 node');
    }
    if (!preg_match($https, (string)$get('LG_ORIGIN'))) {
        throw new RuntimeException('LG_ORIGIN 必须是完整 HTTPS 来源');
    }
    if ($role === 'controller') {
        if (!preg_match($https, (string)$get('LG_KOMARI_URL')) || !preg_match('#^/[A-Za-z0-9/_-]+$#', (string)$get('LG_KOMARI_PATH'))) {
            throw new RuntimeException('LG_KOMARI_URL 或 LG_KOMARI_PATH 无效');
        }
        if (!preg_match('/^[a-z0-9.-]{1,64}$/', (string)$get('LG_KOMARI_SOURCE'))) {
            throw new RuntimeException('LG_KOMARI_SOURCE 无效');
        }
        return;
    }
    if (!valid_node_id((string)$get('LG_NODE_ID'))) {
        throw new RuntimeException('LG_NODE_ID 无效');
    }
    if (!is_bool($get('LG_SPEED_ENABLED'))) {
        throw new RuntimeException('LG_SPEED_ENABLED 必须是 true 或 false');
    }
    limits();
    isp_targets();
    if (!read_keys(LG_KEYS . '/node.key')) {
        throw new RuntimeException('缺少节点密钥 secrets/node.key');
    }
}

/** 后台可调的频控：[默认值, 最小, 最大]。流量单位 MiB，单次测速预扣 80 MiB。 */
const LIMIT_RULES = [
    'site_gap' => [60, 0, 86400], 'site_hour' => [6, 1, 1000], 'site_day' => [15, 1, 5000], 'site_parallel' => [3, 1, 20],
    'speed_gap' => [120, 0, 86400], 'speed_hour' => [3, 1, 1000], 'speed_day' => [6, 1, 5000],
    'day_runs' => [12, 1, 5000], 'day_mib' => [1024, 80, 1048576], 'period_mib' => [20480, 80, 10485760],
];

/** 主站随签名票据下发的节点限额，本次请求内有效。不认识或越界的值忽略。 */
function remote_limits(?array $set = null): array
{
    static $cur = [];
    if ($set !== null) {
        $cur = [];
        foreach (['speed_gap', 'speed_hour', 'speed_day', 'day_runs', 'day_mib', 'period_mib'] as $k) {
            $v = $set[$k] ?? null;
            if (is_int($v) && $v >= LIMIT_RULES[$k][1] && $v <= LIMIT_RULES[$k][2]) {
                str_ends_with($k, '_mib') ? $cur[substr($k, 0, -3) . 'bytes'] = $v * MIB : $cur[$k] = $v;
            }
        }
    }
    return $cur;
}

/** 节点限额，config.php 的 LG_LIMITS 可覆盖，全部须为正整数；主站后台的设置优先。 */
function limits(): array
{
    $def = [
        'speed_gap' => 120, 'speed_hour' => 3, 'speed_day' => 6,
        'down_bytes' => 64 * MIB, 'down_secs' => 10, 'up_bytes' => 16 * MIB, 'up_secs' => 8,
        'day_bytes' => 1024 * MIB, 'period_bytes' => 20480 * MIB, 'day_runs' => 12, 'billing_day' => 1,
        'check_minute' => 2, 'check_hour' => 10, 'check_parallel' => 2, 'check_secs' => 20,
        'latency_minute' => 60,
    ];
    $cfg = defined('LG_LIMITS') ? LG_LIMITS : [];
    foreach ($cfg as $k => $v) {
        if (!isset($def[$k]) || !is_int($v) || $v <= 0) {
            throw new RuntimeException("LG_LIMITS[$k] 无效");
        }
    }
    $l = remote_limits() + $cfg + $def;
    // 上限与 Nginx、预扣额度绑定，只能调小
    if ($l['billing_day'] > 28 || $l['down_bytes'] > 64 * MIB || $l['up_bytes'] > 16 * MIB
        || $l['down_secs'] > 10 || $l['up_secs'] > 8 || $l['check_secs'] > 20) {
        throw new RuntimeException('LG_LIMITS 超出允许范围');
    }
    return $l;
}

/** 三网样本。未配置的项目为 null。 */
function isp_targets(): array
{
    $out = array_fill_keys(ISPS, null);
    foreach (defined('LG_ISP_TARGETS') ? LG_ISP_TARGETS : [] as $k => $t) {
        if (!in_array($k, ISPS, true)) {
            throw new RuntimeException('LG_ISP_TARGETS 键名无效');
        }
        if ($t === null) {
            continue;
        }
        if (!is_string($t['name'] ?? null) || !public_ip((string)($t['ip'] ?? ''))) {
            throw new RuntimeException("LG_ISP_TARGETS[$k] 须含名称和公网 IP");
        }
        $out[$k] = ['name' => $t['name'], 'ip' => $t['ip']];
    }
    return $out;
}

function valid_node_id(string $id): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/D', $id);
}

// ---------- 数据库 ----------

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    // 库丢失时不自动重建，否则额度会被清零
    if (!is_file(LG_DB)) {
        throw new HttpError(503, '状态库不存在，服务已停止');
    }
    $pdo = new PDO('sqlite:' . LG_DB, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE,
    ]);
    $pdo->exec('PRAGMA busy_timeout=5000; PRAGMA synchronous=NORMAL; PRAGMA foreign_keys=ON');
    migrate($pdo);
    return $pdo;
}

/** 库结构升级，每步只执行一次。 */
function migrate(PDO $pdo): void
{
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < 1) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS jobs(id TEXT PRIMARY KEY, node TEXT NOT NULL, kind TEXT NOT NULL, params TEXT NOT NULL,
            status TEXT NOT NULL, log TEXT NOT NULL DEFAULT '', error TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, updated INTEGER NOT NULL);
            PRAGMA user_version=1");
    }
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < 2) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS results(id INTEGER PRIMARY KEY, jti TEXT NOT NULL UNIQUE, ts INTEGER NOT NULL, node TEXT NOT NULL,
            ip TEXT NOT NULL, ua TEXT NOT NULL DEFAULT '', status TEXT NOT NULL, ping REAL, down_bytes INTEGER, down_ms INTEGER,
            up_bytes INTEGER, up_ms INTEGER, error TEXT NOT NULL DEFAULT '');
            CREATE INDEX IF NOT EXISTS results_ts ON results(ts);
            PRAGMA user_version=2");
    }
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    // 整数必须按整数绑定，否则 SQLite 会把它当文本比较
    foreach (array_values($args) as $i => $v) {
        $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
    }
    $st->execute();
    return $st;
}

function row(string $sql, array $args = []): ?array
{
    return q($sql, $args)->fetch() ?: null;
}

function val(string $sql, array $args = []): mixed
{
    $v = q($sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

/** 短写事务。回调抛出 HttpError 时回滚。 */
function tx(callable $fn): mixed
{
    db()->exec('BEGIN IMMEDIATE');
    try {
        $r = $fn();
        db()->exec('COMMIT');
        return $r;
    } catch (Throwable $e) {
        try {
            db()->exec('ROLLBACK');
        } catch (Throwable) {
        }
        throw $e;
    }
}

function meta(string $k): ?string
{
    $v = val('SELECT v FROM meta WHERE k=?', [$k]);
    return $v === null ? null : (string)$v;
}

function set_meta(string $k, string $v): void
{
    q('INSERT INTO meta(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, $v]);
}

function audit(string $action, string $status, string $who = '', string $detail = '', int $bytes = 0, int $ms = 0): void
{
    q('INSERT INTO audit(ts,who,action,status,detail,bytes,ms) VALUES(?,?,?,?,?,?,?)',
        [now(), $who, $action, $status, mb_substr($detail, 0, 200), $bytes, $ms]);
    if (random_int(1, 50) === 1) {
        purge();
    }
}

function purge(): void
{
    $t = now();
    q('DELETE FROM audit WHERE ts<?', [$t - 7 * 86400]);
    q('DELETE FROM events WHERE ts<?', [$t - 2 * 86400]);
    q('DELETE FROM tickets WHERE exp<?', [$t - 600]);
    q('DELETE FROM leases WHERE expires<?', [$t - 600]);
    q('DELETE FROM sessions WHERE created<?', [$t - 43200]);
    q('DELETE FROM login_attempts WHERE last<?', [$t - 86400]);
    q('DELETE FROM jobs WHERE updated<? AND id NOT IN (SELECT id FROM (SELECT id, MAX(created) FROM jobs GROUP BY node))', [$t - 30 * 86400]);
    q('DELETE FROM sync_runs WHERE ts<?', [$t - 30 * 86400]);
    q('DELETE FROM results WHERE ts<?', [$t - 90 * 86400]);
}

// ---------- 来源与限频 ----------

function norm_ip(string $ip): ?string
{
    $b = @inet_pton($ip);
    if ($b === false) {
        return null;
    }
    if (strlen($b) === 16 && str_starts_with($b, str_repeat("\0", 10) . "\xff\xff")) {
        $b = substr($b, 12);
    }
    return inet_ntop($b);
}

/** 只信任宿主 Nginx 覆盖后的 X-Real-IP。 */
function client_ip(): string
{
    return norm_ip($_SERVER['HTTP_X_REAL_IP'] ?? '') ?? throw new HttpError(400, '无法识别来源');
}

function in_cidr(string $ip, string $cidr): bool
{
    [$net, $bits] = explode('/', $cidr);
    $a = inet_pton($ip);
    $n = inet_pton($net);
    if (strlen($a) !== strlen($n)) {
        return false;
    }
    $bits = (int)$bits;
    $full = intdiv($bits, 8);
    if (substr($a, 0, $full) !== substr($n, 0, $full)) {
        return false;
    }
    $rest = $bits % 8;
    return $rest === 0 || (ord($a[$full]) >> (8 - $rest)) === (ord($n[$full]) >> (8 - $rest));
}

/** 是否为公网单播地址。 */
function public_ip(string $ip): bool
{
    $ip = norm_ip($ip);
    if ($ip === null) {
        return false;
    }
    if (str_contains($ip, ':')) {
        if (!in_cidr($ip, '2000::/3')) {
            return false;
        }
        $deny = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];
    } else {
        $deny = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
            '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
            '203.0.113.0/24', '224.0.0.0/3', '100.100.100.200/32', '168.63.129.16/32'];
    }
    foreach ($deny as $c) {
        if (in_cidr($ip, $c)) {
            return false;
        }
    }
    return true;
}

/** 匿名来源标识，IPv6 按 /64 归并。 */
function source_key(string $ip): string
{
    $b = inet_pton($ip);
    if (strlen($b) === 16) {
        $b = substr($b, 0, 8);
    }
    return substr(hash_hmac('sha256', $b, (string)meta('secret')), 0, 24);
}

/** 完整来源地址的摘要，用于令牌绑定。 */
function ip_hash(string $ip): string
{
    return hash_hmac('sha256', 'ip|' . $ip, (string)meta('secret'));
}

function day_start(): int
{
    return (int)strtotime('today', now());
}

/** 须在事务内调用。$rules 为 [窗口秒数 => 次数]，$day 为自然日上限。 */
function rate(string $kind, string $src, array $rules, int $day = 0): void
{
    $t = now();
    $wait = 0;
    foreach ($rules as $win => $max) {
        // 第 max 新的一次还在窗口内就拒绝
        $ts = val('SELECT ts FROM events WHERE kind=? AND src=? AND ts>? ORDER BY ts DESC LIMIT 1 OFFSET ?', [$kind, $src, $t - $win, $max - 1]);
        if ($ts !== null) {
            $wait = max($wait, (int)$ts + $win - $t);
        }
    }
    if ($day && (int)val('SELECT COUNT(*) FROM events WHERE kind=? AND src=? AND ts>=?', [$kind, $src, day_start()]) >= $day) {
        $wait = max($wait, day_start() + 86400 - $t);
    }
    if ($wait > 0) {
        throw new HttpError(429, '操作过于频繁，请稍后再试', $wait);
    }
    q('INSERT INTO events(kind,src,ts) VALUES(?,?,?)', [$kind, $src, $t]);
}

// ---------- 票据 ----------

/** 密钥文件每行一个 "kid:64位十六进制"，首行用于签发，其余仅供轮换期验证。 */
function read_keys(string $file): array
{
    $keys = [];
    foreach (is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        if (preg_match('/^([a-z0-9]{1,16}):([0-9a-f]{64})$/', trim($line), $m)) {
            $keys[$m[1]] = hex2bin($m[2]);
        }
    }
    return $keys;
}

function sign(array $claims, array $keys): string
{
    $kid = (string)array_key_first($keys);
    return JWT::encode($claims, $keys[$kid], 'HS256', $kid);
}

function verify(string $jwt, array $keys, string $iss, string $aud): array
{
    if ($jwt === '' || strlen($jwt) > 2048) {
        throw new HttpError(403, '缺少有效凭证');
    }
    JWT::$timestamp = now();
    JWT::$leeway = 5;
    try {
        $c = (array)JWT::decode($jwt, array_map(fn($k) => new Key($k, 'HS256'), $keys));
    } catch (Throwable) {
        throw new HttpError(403, '凭证无效或已过期');
    }
    if (($c['iss'] ?? '') !== $iss || ($c['aud'] ?? '') !== $aud || !is_string($c['jti'] ?? null)
        || !preg_match('/^[0-9a-f]{32}$/D', $c['jti']) || !is_int($c['iat'] ?? null) || !is_int($c['exp'] ?? null)
        || $c['exp'] - $c['iat'] > 60) {
        throw new HttpError(403, '凭证无效或已过期');
    }
    return $c;
}

// ---------- HTTP ----------

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function body_json(int $max = 4096): array
{
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $max) {
        throw new HttpError(413, '请求过大');
    }
    $raw = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($raw) > $max) {
        throw new HttpError(413, '请求过大');
    }
    if ($raw === '') {
        return [];
    }
    $d = json_decode($raw, true, 8);
    if (!is_array($d)) {
        throw new HttpError(400, '请求格式错误');
    }
    return $d;
}

function str_in(array $d, string $k, int $max = 200): string
{
    $v = $d[$k] ?? '';
    if (!is_string($v) || mb_strlen($v) > $max || preg_match('/[\x00-\x1f\x7f]/', $v)) {
        throw new HttpError(400, "参数 $k 无效");
    }
    return trim($v);
}

function method(string ...$allow): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'], $allow, true)) {
        header('Allow: ' . implode(', ', $allow));
        throw new HttpError(405, '请求方法不允许');
    }
}
