<?php declare(strict_types=1);
// 主站角色：登录、签票、Komari 同步、节点管理

const ADMIN_COOKIE = '__Host-lg_a';
const PRE_COOKIE = '__Host-lg_pre';

function controller_route(string $path): void
{
    header('X-Frame-Options: DENY');
    if (str_starts_with($path, '/assets/')) {
        asset(substr($path, 8));
        return;
    }
    $admin = str_starts_with($path, '/kidding/api/');
    switch ($path) {
        case '/':
            method('GET');
            page('main', ['csrf' => pre_csrf()], array_column(visible_nodes(), 'domain'));
            return;
        case '/login': // 旧的访客登录地址
            method('GET');
            redirect('/');
            return;
        case '/api/nodes':
            method('GET');
            json_out(['nodes' => visible_nodes()]);
            return;
        case '/api/tickets':
            method('POST');
            check_origin(pre_csrf());
            json_out(['tickets' => issue_tickets(body_json(), client_ip())]);
            return;
        case '/api/results':
            method('POST');
            check_origin(pre_csrf());
            save_result(body_json());
            json_out(['ok' => true]);
            return;
        case '/api/ops/pair':
        case '/api/ops/health':
        case '/api/ops/jobs':
        case '/api/ops/progress':
            method('POST');
            ops_api($path);
            return;
        case '/kidding':
            method('GET');
            session()
                ? page('admin', ['csrf' => csrf()], ['*'])
                : page('admin-login', ['csrf' => pre_csrf()]);
            return;
        case '/kidding/login':
            method('POST');
            login();
            return;
        case '/kidding/logout':
            method('POST');
            logout();
            return;
    }
    if ($admin) {
        admin_api(substr($path, 13));
        return;
    }
    throw new HttpError(404, '不存在');
}

function redirect(string $to): void
{
    header('Cache-Control: no-store');
    header('Location: ' . $to, true, 302);
}

function asset(string $name): void
{
    method('GET', 'HEAD');
    $types = ['bootstrap.min.css' => 'text/css', 'app.css' => 'text/css', 'theme.js' => 'text/javascript', 'common.js' => 'text/javascript',
        'login.js' => 'text/javascript', 'app.js' => 'text/javascript', 'admin.js' => 'text/javascript',
        'favicon.svg' => 'image/svg+xml', 'favicon.png' => 'image/png'];
    if (!isset($types[$name])) {
        throw new HttpError(404, '不存在');
    }
    header('Content-Type: ' . $types[$name] . ($name === 'favicon.png' ? '' : '; charset=utf-8'));
    readfile(__DIR__ . '/../assets/' . $name);
}

function page(string $view, array $vars, array $domains = []): void
{
    // 管理页会测试刚填写的域名，允许任意 HTTPS
    $connect = $domains === ['*'] ? 'https:' : implode(' ', array_map(fn($d) => 'https://' . $d, $domains));
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self' $connect; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $csrf = $e($vars['csrf'] ?? '');
    require __DIR__ . '/../views/' . $view . '.php';
}

// ---------- 会话 ----------

function put_cookie(string $name, string $value, int $expires = 0): void
{
    setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}

/** 当前管理员会话，闲置 15 分钟或满 12 小时失效。 */
function session(): ?array
{
    static $memo = false;
    if ($memo !== false) {
        return $memo;
    }
    $sid = $_COOKIE[ADMIN_COOKIE] ?? '';
    if (!is_string($sid) || !preg_match('/^[0-9a-f]{64}$/D', $sid)) {
        return $memo = null;
    }
    $t = now();
    $s = row("SELECT s.*, u.username FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.id=? AND s.kind='admin' AND s.seen>? AND s.created>?",
        [hash('sha256', $sid), $t - 900, $t - 43200]);
    if ($s && $s['seen'] < $t - 30) {
        q('UPDATE sessions SET seen=? WHERE id=?', [$t, $s['id']]);
    }
    return $memo = $s;
}

function csrf(): string
{
    return hash_hmac('sha256', 'csrf|' . (session()['id'] ?? ''), (string)meta('secret'));
}

/** 未登录页面（前台与管理登录页）使用的 CSRF 令牌。 */
function pre_csrf(): string
{
    $v = $_COOKIE[PRE_COOKIE] ?? '';
    if (!is_string($v) || !preg_match('/^[0-9a-f]{32}$/D', $v)) {
        $v = bin2hex(random_bytes(16));
        put_cookie(PRE_COOKIE, $v);
    }
    return hash_hmac('sha256', 'pre|' . $v, (string)meta('secret'));
}

function check_origin(string $expected): void
{
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== LG_ORIGIN || !hash_equals($expected, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        throw new HttpError(403, '页面已过期，请刷新后重试');
    }
}

function need(bool $write = false): array
{
    $s = session() ?? throw new HttpError(401, '请先登录');
    if ($write) {
        check_origin(csrf());
    }
    return $s;
}

/** 连续失败 5 次冷却 15 分钟。先计失败再验密，避免并发绕过。 */
function attempt(array $keys): void
{
    tx(function () use ($keys) {
        $t = now();
        foreach ($keys as $k) {
            $a = row('SELECT * FROM login_attempts WHERE k=?', [$k]);
            if ($a && $a['until'] > $t) {
                throw new HttpError(429, '尝试次数过多，请稍后再试', $a['until'] - $t);
            }
        }
        foreach ($keys as $k) {
            $a = row('SELECT * FROM login_attempts WHERE k=?', [$k]);
            $n = (!$a || $a['until'] > 0 ? 0 : $a['fails']) + 1;
            q('INSERT INTO login_attempts(k,fails,until,last) VALUES(?,?,?,?) ON CONFLICT(k) DO UPDATE SET fails=excluded.fails, until=excluded.until, last=excluded.last',
                [$k, $n, $n >= 5 ? $t + 900 : 0, $t]);
        }
    });
}

function login(): void
{
    check_origin(pre_csrf());
    $d = body_json();
    $pw = $d['password'] ?? '';
    $name = str_in($d, 'username', 64);
    if (!is_string($pw) || strlen($pw) > 72) {
        throw new HttpError(403, '登录失败');
    }
    $src = source_key(client_ip());
    $keys = ["admin|src|$src", 'admin|user|' . hash('sha256', $name)];
    attempt($keys);
    $u = row("SELECT * FROM users WHERE username=? AND kind='admin'", [$name]);
    // 账号不存在也做一次等价计算，避免时间差
    $ok = password_verify($pw, $u['hash'] ?? '$2y$10$7EqJtq98hPqEX7fNZaFWoOhi5l8r1Xq0kC9pQ5m1m9y5pP6n1vQ2W');
    if (!$u || !$ok) {
        audit('login:admin', 'fail', $src);
        throw new HttpError(403, '登录失败');
    }
    $sid = bin2hex(random_bytes(32));
    tx(function () use ($keys, $u, $sid, $src, $pw) {
        foreach ($keys as $k) {
            q('DELETE FROM login_attempts WHERE k=?', [$k]);
        }
        if (is_string($_COOKIE[ADMIN_COOKIE] ?? null)) {
            q('DELETE FROM sessions WHERE id=?', [hash('sha256', $_COOKIE[ADMIN_COOKIE])]);
        }
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) {
            q('UPDATE users SET hash=? WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        }
        q('INSERT INTO sessions(id,kind,user_id,created,seen) VALUES(?,?,?,?,?)', [hash('sha256', $sid), 'admin', $u['id'], now(), now()]);
        audit('login:admin', 'ok', $src, $u['username']);
    });
    put_cookie(ADMIN_COOKIE, $sid);
    json_out(['ok' => true]);
}

function logout(): void
{
    $s = need(true);
    q('DELETE FROM sessions WHERE id=?', [$s['id']]);
    put_cookie(ADMIN_COOKIE, '', 1);
    json_out(['ok' => true]);
}

function check_password(string $pw): void
{
    if (mb_strlen($pw) < 9 || strlen($pw) > 72) {
        throw new HttpError(400, '密码须为 9 至 72 字节');
    }
}

function set_password(int $id, string $pw): void
{
    check_password($pw);
    tx(function () use ($id, $pw) {
        q('UPDATE users SET hash=? WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
        q('DELETE FROM sessions WHERE user_id=?', [$id]);
    });
}

// ---------- 节点与签票 ----------

function visible_nodes(): array
{
    return q("SELECT id, CASE WHEN alias!='' THEN alias ELSE name END AS alias, region, line, domain, sort FROM nodes
        WHERE selected=1 AND enabled=1 AND domain IS NOT NULL ORDER BY sort, alias")->fetchAll();
}

function all_nodes(): array
{
    return q('SELECT * FROM nodes ORDER BY selected DESC, sort, name')->fetchAll();
}

function key_file(string $id): string
{
    if (!valid_node_id($id)) {
        throw new HttpError(400, '节点 ID 无效');
    }
    return LG_KEYS . "/nodes/$id.key";
}

/** 当前频控设置，未保存过的项目用默认值。每次请求都从库里读，保存后立即生效。 */
function site_limits(): array
{
    $s = json_decode(meta('limits') ?? '[]', true) ?: [];
    $out = [];
    foreach (LIMIT_RULES as $k => [$def]) {
        $out[$k] = $s[$k] ?? $def;
    }
    return $out;
}

/** 保存频控设置，返回变更说明。 */
function save_limits(array $in): string
{
    $new = [];
    foreach (LIMIT_RULES as $k => [, $min, $max]) {
        $v = $in[$k] ?? null;
        if (!is_int($v) || $v < $min || $v > $max) {
            throw new HttpError(400, "频控设置 $k 须为 $min 至 $max 的整数");
        }
        $new[$k] = $v;
    }
    return tx(function () use ($new) {
        $old = site_limits();
        set_meta('limits', json_encode($new));
        return implode('，', array_map(fn($k) => "$k {$old[$k]}→{$new[$k]}", array_keys(array_diff_assoc($new, $old))));
    });
}

/** 写进 probe 和 speed 票据、由节点执行的部分。 */
function ticket_limits(): array
{
    return ['lim' => array_filter(site_limits(), fn($k) => !str_starts_with($k, 'site_'), ARRAY_FILTER_USE_KEY)];
}

function make_ticket(string $node, string $act, int $ttl, array $extra = []): array
{
    $keys = read_keys(key_file($node));
    if (!$keys) {
        throw new HttpError(503, '节点尚未配对');
    }
    $t = now();
    $c = ['iss' => LG_ORIGIN, 'aud' => $node, 'act' => $act, 'jti' => bin2hex(random_bytes(16)), 'iat' => $t, 'exp' => $t + $ttl] + $extra;
    return [sign($c, $keys), $c];
}

function issue_tickets(array $d, string $ip): array
{
    $act = $d['action'] ?? null;
    $ids = $d['nodes'] ?? null;
    if (!in_array($act, ['probe', 'speed'], true) || !is_array($ids) || !array_is_list($ids) || !$ids
        || count($ids) > ($act === 'probe' ? 10 : 1) || array_diff(array_keys($d), ['action', 'nodes'])) {
        throw new HttpError(400, '请求无效');
    }
    foreach ($ids as $id) {
        if (!is_string($id) || !valid_node_id($id)) {
            throw new HttpError(400, '请求无效');
        }
    }
    $src = source_key($ip);
    return tx(function () use ($act, $ids, $src, $ip) {
        $ids = array_values(array_unique($ids));
        foreach ($ids as $id) {
            if (!row('SELECT 1 FROM nodes WHERE id=? AND enabled=1 AND selected=1 AND domain IS NOT NULL', [$id])) {
                throw new HttpError(404, '节点不可用');
            }
        }
        $t = now();
        $lim = site_limits();
        if ($act === 'speed') {
            // 每张测速票占用 80 秒全站名额，到期自动回收
            $busy = q("SELECT ts FROM tickets WHERE action='speed' AND ts>? ORDER BY ts", [$t - 80])->fetchAll();
            if (count($busy) >= $lim['site_parallel']) {
                throw new HttpError(429, '当前测速人数较多，请稍后再试', max(1, $busy[count($busy) - $lim['site_parallel']]['ts'] + 80 - $t));
            }
            rate('speed', $src, [$lim['site_gap'] => 1] + [3600 => $lim['site_hour']], $lim['site_day']);
        } else {
            rate($act, $src, [60 => 12]);
        }
        $out = [];
        foreach ($ids as $id) {
            [$jwt, $c] = make_ticket($id, $act, $act === 'probe' ? 60 : 30, ticket_limits());
            q('INSERT INTO tickets(jti,action,node,src,ts,exp) VALUES(?,?,?,?,?,?)', [$c['jti'], $act, $id, $src, $t, $c['exp']]);
            if ($act === 'speed') {
                $ua = mb_substr(mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 300);
                q("INSERT INTO results(jti,ts,node,ip,ua,status) VALUES(?,?,?,?,?,'started')", [$c['jti'], $t, $id, $ip, $ua]);
            }
            $out[$id] = $jwt;
        }
        if ($act !== 'probe') {
            audit("ticket:$act", 'ok', $src, $ids[0]);
        }
        return $out;
    });
}

// ---------- 测速结果 ----------

/** 浏览器上报的结果，只能填写自己那张测速票对应的记录，且只能写一次。 */
function save_result(array $d): void
{
    $st = $d['status'] ?? '';
    if (!in_array($st, ['ok', 'stopped', 'failed'], true)) {
        throw new HttpError(400, '请求无效');
    }
    $num = function (string $k, int $max) use ($d): ?int {
        $v = $d[$k] ?? null;
        if ($v !== null && (!is_int($v) || $v < 0 || $v > $max)) {
            throw new HttpError(400, '请求无效');
        }
        return $v;
    };
    $v = [$num('ping', 60000), $num('down_bytes', 64 * MIB), $num('down_ms', 120000), $num('up_bytes', 16 * MIB), $num('up_ms', 120000)];
    if ($st === 'ok' && (!$v[1] || !$v[2] || !$v[3] || !$v[4])) {
        throw new HttpError(400, '请求无效');
    }
    $n = q("UPDATE results SET status=?, ping=?, down_bytes=?, down_ms=?, up_bytes=?, up_ms=?, error=? WHERE jti=? AND status='started' AND ts>?",
        [$st, ...$v, str_in($d, 'error', 200), str_in($d, 'jti', 32), now() - 300])->rowCount();
    if ($n !== 1) {
        throw new HttpError(404, '记录不存在或已结束');
    }
}

/** 后台记录分页，按 ID 倒序，每页 50 条。 */
function records(string $kind, string $node, int $before): array
{
    $before = $before > 0 ? $before : PHP_INT_MAX;
    $rows = match ($kind) {
        'speed' => q("SELECT r.id,r.ts,r.node,COALESCE(NULLIF(n.alias,''),n.name,r.node) AS name,r.ip,r.ua,
                CASE WHEN r.status='started' AND r.ts<? THEN 'lost' ELSE r.status END AS status,
                r.ping,r.down_bytes,r.down_ms,r.up_bytes,r.up_ms,r.error
            FROM results r LEFT JOIN nodes n ON n.id=r.node WHERE r.id<? AND (?='' OR r.node=?) ORDER BY r.id DESC LIMIT 51",
            [now() - 120, $before, $node, $node])->fetchAll(),
        'audit' => q("SELECT id,ts,who,action,status,detail FROM audit WHERE id<? AND action NOT LIKE 'ticket:%' ORDER BY id DESC LIMIT 51", [$before])->fetchAll(),
        'sync' => q('SELECT id,ts,who,ok,count,error FROM sync_runs WHERE id<? ORDER BY id DESC LIMIT 51', [$before])->fetchAll(),
        default => throw new HttpError(400, '请求无效'),
    };
    $more = count($rows) > 50;
    $rows = array_slice($rows, 0, 50);
    $out = ['rows' => $rows, 'next' => $more ? end($rows)['id'] : null];
    if ($kind === 'speed') {
        $out['sum'] = row("SELECT COUNT(*) AS total, COALESCE(SUM(ts>=?),0) AS today, COALESCE(SUM(status='ok'),0) AS ok, COUNT(DISTINCT ip) AS ips
            FROM results WHERE (?='' OR node=?)", [day_start(), $node, $node]);
    }
    return $out;
}

// ---------- 对外 HTTPS ----------

/** 固定 HTTPS、校验证书、禁重定向、限制响应大小。 */
function https_call(string $url, array $headers = [], ?string $body = null, array $resolve = []): string
{
    $buf = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_PROTOCOLS_STR => 'https', CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_PROXY => '', CURLOPT_USERAGENT => 'lookingglass-controller',
        CURLOPT_HTTPHEADER => $headers, CURLOPT_RESOLVE => $resolve,
        CURLOPT_WRITEFUNCTION => function ($ch, $s) use (&$buf) {
            $buf .= $s;
            return strlen($buf) > 4 * MIB ? 0 : strlen($s);
        },
    ]);
    if ($body !== null) {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
    }
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($ok === false) {
        throw new RuntimeException('连接失败：' . curl_strerror(curl_errno($ch)));
    }
    if ($code !== 200) {
        throw new RuntimeException("返回状态 $code");
    }
    return $buf;
}

/** 解析节点域名并固定到已校验的公网地址。 */
function pin_domain(string $domain): array
{
    $ips = array_merge(array_column(@dns_get_record($domain, DNS_A) ?: [], 'ip'), array_column(@dns_get_record($domain, DNS_AAAA) ?: [], 'ipv6'));
    if (!$ips) {
        throw new RuntimeException('域名没有解析记录');
    }
    foreach ($ips as $ip) {
        if (!public_ip($ip)) {
            throw new RuntimeException('域名解析到非公网地址');
        }
    }
    // 主站容器通常没有 IPv6 出口，优先 IPv4
    $v4 = array_values(array_filter($ips, fn($i) => !str_contains($i, ':')));
    $pick = $v4 ?: array_map(fn($i) => "[$i]", $ips);
    return ["$domain:443:" . implode(',', $pick)];
}

function health_check(string $id): array
{
    $n = row('SELECT * FROM nodes WHERE id=?', [$id]) ?? throw new HttpError(404, '节点不存在');
    $ok = false;
    try {
        if (!$n['domain']) {
            throw new RuntimeException('尚未填写域名');
        }
        $keys = read_keys(key_file($id));
        if (!$keys) {
            throw new RuntimeException('尚未生成配对密钥');
        }
        $nonce = bin2hex(random_bytes(16));
        [$jwt] = make_ticket($id, 'health', 30, ['nonce' => $nonce]);
        $r = json_decode(https_call("https://{$n['domain']}/api/health", ["X-LG-Ticket: $jwt", 'Content-Type: application/json'], '{}', pin_domain($n['domain'])), true);
        try {
            $c = verify((string)($r['proof'] ?? ''), $keys, $id, LG_ORIGIN);
        } catch (HttpError) {
            throw new RuntimeException('节点签名不匹配');
        }
        if (!hash_equals($nonce, (string)($c['nonce'] ?? ''))) {
            throw new RuntimeException('挑战值不匹配');
        }
        if (($c['proto'] ?? 0) !== LG_PROTO) {
            throw new RuntimeException('协议版本不一致，请更新节点');
        }
        $ok = true;
        set_meta("lim|$id", ($c['lim'] ?? 0) === 1 ? '1' : '0');
        $msg = '正常' . (($c['speed'] ?? false) ? '' : '，测速开关关闭');
        // 新密钥验证通过后丢弃旧密钥
        if (count($keys) > 1) {
            write_keys($id, array_slice($keys, 0, 1, true));
        }
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
    }
    q('UPDATE nodes SET health_at=?, health_ok=?, health_msg=? WHERE id=?', [now(), (int)$ok, $msg, $id]);
    return ['ok' => $ok, 'msg' => $msg];
}

function write_keys(string $id, array $keys): void
{
    $file = key_file($id);
    $txt = '';
    foreach ($keys as $kid => $k) {
        $txt .= $kid . ':' . bin2hex($k) . "\n";
    }
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    $old = umask(0027);
    $ok = @file_put_contents($tmp, $txt) === strlen($txt) && rename($tmp, $file);
    umask($old);
    if (!$ok) {
        @unlink($tmp);
        throw new HttpError(503, '密钥目录不可写');
    }
}

/** 生成新密钥。旧密钥保留到下次健康检查通过，节点须立即换用新密钥。 */
function pair(string $id): string
{
    $kid = 'k' . dechex(now());
    $new = [$kid => random_bytes(32)];
    write_keys($id, $new + array_slice(read_keys(key_file($id)), 0, 1, true));
    q('UPDATE nodes SET enabled=0, health_ok=0, health_msg=?, browser_at=NULL WHERE id=?', ['已换发密钥，等待节点更新', $id]);
    return $kid . ':' . bin2hex($new[$kid]);
}

// ---------- Komari 同步 ----------

/** 拉取并校验完整快照，任何异常都抛错，绝不返回部分结果。 */
function komari_fetch(): array
{
    $h = ['Accept: application/json'];
    $f = LG_KEYS . '/komari.token';
    $tok = is_readable($f) ? trim((string)file_get_contents($f)) : '';
    if ($tok !== '') {
        $h[] = 'Authorization: Bearer ' . $tok;
    }
    $nodes = komari_parse(https_call(LG_KOMARI_URL . LG_KOMARI_PATH, $h));
    // 在线状态来自另一个只读接口，取不到时保持未知
    try {
        $r = json_decode(https_call(LG_KOMARI_URL . '/api/rpc2', [...$h, 'Content-Type: application/json'],
            '{"jsonrpc":"2.0","id":1,"method":"common:getNodesLatestStatus"}'), true);
        foreach (is_array($r['result'] ?? null) ? $r['result'] : [] as $u => $s) {
            if (isset($nodes[$u]) && is_bool($s['online'] ?? null)) {
                $nodes[$u]['online'] = (int)$s['online'];
            }
        }
    } catch (RuntimeException) {
    }
    return $nodes;
}

function komari_parse(string $json): array
{
    $r = json_decode($json, true);
    $list = $r['data'] ?? null;
    if (($r['status'] ?? '') !== 'success' || !is_array($list) || !array_is_list($list)) {
        throw new RuntimeException('Komari 返回结构异常');
    }
    if (!$list) {
        throw new RuntimeException('Komari 返回空列表，已忽略');
    }
    if (isset($r['total']) && (int)$r['total'] !== count($list)) {
        throw new RuntimeException('Komari 分页未完成，已忽略');
    }
    $out = [];
    foreach ($list as $n) {
        $u = $n['uuid'] ?? null;
        if (!is_string($u) || !preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $u) || isset($out[$u])) {
            throw new RuntimeException('Komari UUID 无效或重复');
        }
        if (!is_string($n['name'] ?? null) || !is_string($n['group'] ?? '') || !is_string($n['region'] ?? '')) {
            throw new RuntimeException('Komari 字段类型异常');
        }
        $out[$u] = ['uuid' => $u, 'name' => mb_substr($n['name'], 0, 100), 'grp' => mb_substr($n['group'] ?? '', 0, 60),
            'region' => mb_substr($n['region'] ?? '', 0, 30), 'online' => null];
    }
    return $out;
}

/** 只更新已勾选节点的远端字段。$fetch 可注入以便测试。 */
function sync_selected(string $who, ?callable $fetch = null): array
{
    $got = tx(function () {
        if ((int)(meta('sync_lease') ?? 0) > now()) {
            return false;
        }
        set_meta('sync_lease', (string)(now() + 60));
        return true;
    });
    if (!$got) {
        throw new HttpError(429, '同步正在进行', 10);
    }
    try {
        $snap = ($fetch ?? 'komari_fetch')();
        $n = tx(function () use ($snap) {
            $n = 0;
            foreach (q('SELECT * FROM nodes WHERE selected=1 AND source=?', [LG_KOMARI_SOURCE])->fetchAll() as $o) {
                $s = $snap[$o['uuid']] ?? null;
                if (!$s) {
                    $miss = $o['missing'] + 1;
                    // 连续两次完整快照都缺失才暂停，等待人工复核
                    q('UPDATE nodes SET missing=?, enabled=CASE WHEN ?>=2 THEN 0 ELSE enabled END, review=CASE WHEN ?>=2 THEN 1 ELSE review END WHERE id=?',
                        [$miss, $miss, $miss, $o['id']]);
                    continue;
                }
                apply_remote($o['id'], $s);
                $n++;
            }
            return $n;
        });
        q('INSERT INTO sync_runs(ts,who,ok,count) VALUES(?,?,1,?)', [now(), $who, $n]);
        return ['ok' => true, 'count' => $n];
    } catch (RuntimeException $e) {
        q('INSERT INTO sync_runs(ts,who,ok,count,error) VALUES(?,?,0,0,?)', [now(), $who, mb_substr($e->getMessage(), 0, 200)]);
        return ['ok' => false, 'count' => 0, 'error' => $e->getMessage()];
    } finally {
        set_meta('sync_lease', '0');
    }
}

function apply_remote(string $id, array $s): void
{
    // 未知值保留上次有效数据
    q("UPDATE nodes SET name=CASE WHEN ?!='' THEN ? ELSE name END, grp=CASE WHEN ?!='' THEN ? ELSE grp END,
        region=CASE WHEN ?!='' THEN ? ELSE region END, online=COALESCE(?,online), fetched=?, missing=0 WHERE id=?",
        [$s['name'], $s['name'], $s['grp'], $s['grp'], $s['region'], $s['region'], $s['online'], now(), $id]);
}

function select_node(array $s): string
{
    $o = row('SELECT id,selected FROM nodes WHERE source=? AND uuid=?', [LG_KOMARI_SOURCE, $s['uuid']]);
    if ($o) {
        if (!$o['selected']) {
            q('UPDATE nodes SET selected=1, enabled=0, missing=0, review=0 WHERE id=?', [$o['id']]);
        }
        $id = $o['id'];
    } else {
        $id = 'n-' . substr(str_replace('-', '', $s['uuid']), 0, 12);
        q('INSERT INTO nodes(id,source,uuid) VALUES(?,?,?)', [$id, LG_KOMARI_SOURCE, $s['uuid']]);
    }
    apply_remote($id, $s);
    return $id;
}

function clean_domain(string $d): ?string
{
    $d = strtolower($d);
    if ($d === '') {
        return null;
    }
    if (strlen($d) > 200 || !preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $d) || 'https://' . $d === LG_ORIGIN) {
        throw new HttpError(400, '域名无效');
    }
    return $d;
}

/** 保存本地字段。域名变化后须重新检查并启用。 */
function save_node(string $id, array $f): void
{
    tx(function () use ($id, $f) {
        $n = row('SELECT * FROM nodes WHERE id=?', [$id]) ?? throw new HttpError(404, '节点不存在');
        $domain = array_key_exists('domain', $f) ? clean_domain($f['domain']) : $n['domain'];
        // 已移除的机器不再占用域名
        q('UPDATE nodes SET domain=NULL, health_ok=0, browser_at=NULL WHERE domain=? AND id!=? AND selected=0', [$domain, $id]);
        if ($domain !== null && row('SELECT 1 FROM nodes WHERE domain=? AND id!=?', [$domain, $id])) {
            throw new HttpError(409, '该域名已被其他节点使用');
        }
        q('UPDATE nodes SET alias=?, line=?, sort=?, domain=? WHERE id=?',
            [$f['alias'] ?? $n['alias'], $f['line'] ?? $n['line'], $f['sort'] ?? $n['sort'], $domain, $id]);
        if ($domain !== $n['domain']) {
            q("UPDATE nodes SET enabled=0, health_ok=0, health_msg='', browser_at=NULL WHERE id=?", [$id]);
        }
    });
}

// ---------- 运维工作台接口 ----------

/** 供自有运维工作台配对节点。需要独立令牌且来源在白名单内，不能启用节点。 */
function ops_api(string $path): void
{
    $f = LG_KEYS . '/ops.token';
    $tok = is_readable($f) ? trim((string)file_get_contents($f)) : '';
    $ip = client_ip();
    if (strlen($tok) < 32 || !in_array($ip, defined('LG_OPS_IPS') ? LG_OPS_IPS : [], true)) {
        throw new HttpError(404, '不存在');
    }
    $k = 'ops|src|' . source_key($ip);
    if ((int)val('SELECT until FROM login_attempts WHERE k=?', [$k]) > now()) {
        throw new HttpError(429, '尝试次数过多，请稍后再试', 60);
    }
    if (!hash_equals($tok, $_SERVER['HTTP_X_LG_OPS'] ?? '')) {
        attempt([$k]);
        audit('ops', 'fail', source_key($ip));
        throw new HttpError(403, '拒绝访问');
    }
    $d = body_json(16384);
    if ($path === '/api/ops/jobs') {
        json_out(['job' => claim_job()]);
        return;
    }
    if ($path === '/api/ops/progress') {
        job_progress($d);
        json_out(['ok' => true]);
        return;
    }
    if ($path === '/api/ops/health') {
        json_out(health_check(str_in($d, 'id', 32)));
        return;
    }
    $uuid = str_in($d, 'uuid', 36);
    $domain = clean_domain(str_in($d, 'domain')) ?? throw new HttpError(400, '域名无效');
    try {
        $s = komari_fetch()[$uuid] ?? null;
    } catch (RuntimeException $e) {
        throw new HttpError(502, $e->getMessage());
    }
    if (!$s) {
        throw new HttpError(404, 'Komari 中没有该机器');
    }
    $id = tx(fn() => select_node($s));
    $fields = ['domain' => $domain];
    foreach (['alias' => 60, 'line' => 60] as $key => $max) {
        if (str_in($d, $key, $max) !== '') {
            $fields[$key] = str_in($d, $key, $max);
        }
    }
    save_node($id, $fields);
    $key = pair($id);
    audit('ops:pair', 'ok', source_key($ip), $id);
    json_out(['id' => $id, 'key' => $key, 'origin' => LG_ORIGIN, 'proto' => LG_PROTO]);
}

// ---------- 部署任务 ----------
// 管理页写入队列，由运维工作台主动领取执行并回报进度，主站不持有任何 SSH 权限。

function create_job(string $id, string $kind, int $billing): string
{
    return tx(function () use ($id, $kind, $billing) {
        $n = row('SELECT * FROM nodes WHERE id=? AND selected=1', [$id]) ?? throw new HttpError(404, '节点不存在');
        if ($kind === 'deploy' && !$n['domain']) {
            throw new HttpError(400, '请先填写节点域名');
        }
        expire_jobs();
        if (row("SELECT 1 FROM jobs WHERE node=? AND status IN('queued','running')", [$id])) {
            throw new HttpError(409, '该节点已有任务在执行');
        }
        $job = bin2hex(random_bytes(12));
        q("INSERT INTO jobs(id,node,kind,params,status,created,updated) VALUES(?,?,?,?,'queued',?,?)",
            [$job, $id, $kind, json_encode(['billing_day' => $billing]), now(), now()]);
        if ($kind === 'uninstall') {
            q("UPDATE nodes SET enabled=0, health_ok=0, health_msg='' WHERE id=?", [$id]);
        }
        return $job;
    });
}

/** 工作台失联时不让任务一直挂起。 */
function expire_jobs(): void
{
    q("UPDATE jobs SET status='failed', error='VPS 工作台没有响应，请确认它在运行后重试' WHERE status='queued' AND created<?", [now() - 60]);
    q("UPDATE jobs SET status='failed', error='与 VPS 工作台的连接中断，结果未知，请重新部署' WHERE status='running' AND updated<?", [now() - 180]);
}

function claim_job(): ?array
{
    // 空闲时只读，不产生写入
    if (!row("SELECT 1 FROM jobs WHERE status='queued'")) {
        return null;
    }
    return tx(function () {
        expire_jobs();
        $j = row("SELECT j.id,j.kind,j.params,n.uuid,n.domain FROM jobs j JOIN nodes n ON n.id=j.node WHERE j.status='queued' ORDER BY j.created LIMIT 1");
        if (!$j) {
            return null;
        }
        q("UPDATE jobs SET status='running', updated=? WHERE id=?", [now(), $j['id']]);
        $j['billing_day'] = json_decode($j['params'], true)['billing_day'];
        unset($j['params']);
        return $j;
    });
}

function job_progress(array $d): void
{
    $st = $d['status'] ?? '';
    $log = $d['log'] ?? '';
    $err = $d['error'] ?? '';
    if (!in_array($st, ['running', 'success', 'failed'], true) || !is_string($log) || !is_string($err)) {
        throw new HttpError(400, '参数无效');
    }
    $n = q("UPDATE jobs SET status=?, log=?, error=?, updated=? WHERE id=? AND status='running'",
        [$st, mb_scrub($log), mb_substr(mb_scrub($err), 0, 600), now(), str_in($d, 'id', 24)])->rowCount();
    if ($n !== 1) {
        throw new HttpError(404, '任务不存在或已结束');
    }
}

// ---------- 管理接口 ----------

function admin_api(string $op): void
{
    if ($op === 'state') {
        method('GET');
        need();
        json_out(admin_state());
        return;
    }
    if ($op === 'records') {
        method('GET');
        need();
        $g = fn(string $k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
        json_out(records($g('kind'), $g('node'), (int)$g('before')));
        return;
    }
    method('POST');
    $s = need(true);
    $who = $s['username'];
    $d = body_json();
    $id = isset($d['id']) ? str_in($d, 'id', 32) : '';
    $log = fn(string $detail = '') => audit("admin:$op", 'ok', $who, $detail ?: $id);
    switch ($op) {
        case 'preview':
            try {
                $snap = array_values(komari_fetch());
            } catch (RuntimeException $e) {
                throw new HttpError(502, $e->getMessage());
            }
            $sel = q('SELECT uuid FROM nodes WHERE selected=1 AND source=?', [LG_KOMARI_SOURCE])->fetchAll(PDO::FETCH_COLUMN);
            $log((string)count($snap));
            json_out(['nodes' => $snap, 'selected' => $sel]);
            return;
        case 'select':
            $add = is_array($d['add'] ?? null) ? $d['add'] : [];
            $rm = is_array($d['remove'] ?? null) ? $d['remove'] : [];
            try {
                $snap = $add ? komari_fetch() : [];
            } catch (RuntimeException $e) {
                throw new HttpError(502, $e->getMessage());
            }
            tx(function () use ($add, $rm, $snap) {
                foreach ($add as $u) {
                    if (!is_string($u) || !isset($snap[$u])) {
                        throw new HttpError(409, '候选列表已变化，请重新预览');
                    }
                    select_node($snap[$u]);
                }
                foreach ($rm as $u) {
                    q('UPDATE nodes SET selected=0, enabled=0 WHERE source=? AND uuid=?', [LG_KOMARI_SOURCE, (string)(is_string($u) ? $u : '')]);
                }
            });
            $log('+' . count($add) . ' -' . count($rm));
            break;
        case 'sync':
            $r = sync_selected($who);
            $log();
            json_out($r);
            return;
        case 'sync-pause':
            set_meta('sync_paused', ($d['paused'] ?? false) === true ? '1' : '0');
            $log(meta('sync_paused') === '1' ? '暂停' : '恢复');
            break;
        case 'node':
            $sort = $d['sort'] ?? 0;
            if (!is_int($sort) || abs($sort) > 9999) {
                throw new HttpError(400, '排序须为整数');
            }
            save_node($id, ['alias' => str_in($d, 'alias', 60), 'line' => str_in($d, 'line', 60), 'sort' => $sort, 'domain' => str_in($d, 'domain')]);
            $log();
            break;
        case 'pair':
            row('SELECT 1 FROM nodes WHERE id=?', [$id]) ?? throw new HttpError(404, '节点不存在');
            $key = pair($id);
            $log();
            json_out(['key' => $key, 'origin' => LG_ORIGIN]);
            return;
        case 'health':
            $r = health_check($id);
            $log();
            json_out($r);
            return;
        case 'deploy':
        case 'uninstall':
            $day = $d['billing_day'] ?? 1;
            if (!is_int($day) || $day < 1 || $day > 28) {
                throw new HttpError(400, '流量重置日须为 1 至 28');
            }
            $job = create_job($id, $op, $day);
            $log();
            json_out(['job' => $job]);
            return;
        case 'job':
            expire_jobs();
            json_out(row('SELECT id,kind,status,log,error FROM jobs WHERE id=?', [$id]) ?? throw new HttpError(404, '任务不存在'));
            return;
        case 'probe': // 启用前的浏览器直连测试
            row('SELECT 1 FROM nodes WHERE id=? AND domain IS NOT NULL', [$id]) ?? throw new HttpError(400, '尚未填写域名');
            json_out(['ticket' => make_ticket($id, 'probe', 60, ticket_limits())[0]]);
            return;
        case 'browser-ok':
            q('UPDATE nodes SET browser_at=? WHERE id=?', [now(), $id]);
            $log();
            break;
        case 'enable':
            $on = ($d['on'] ?? false) === true;
            tx(function () use ($id, $on) {
                $n = row('SELECT * FROM nodes WHERE id=?', [$id]) ?? throw new HttpError(404, '节点不存在');
                if ($on) {
                    if (!$n['selected'] || !$n['domain']) {
                        throw new HttpError(409, '节点未勾选或未填写域名');
                    }
                    if (!$n['health_ok'] || $n['health_at'] < now() - 900) {
                        throw new HttpError(409, '请先通过身份校验（15 分钟内有效）');
                    }
                    if (!$n['browser_at'] || $n['browser_at'] < now() - 900) {
                        throw new HttpError(409, '请先通过浏览器直连测试（15 分钟内有效）');
                    }
                }
                q('UPDATE nodes SET enabled=?, review=CASE WHEN ?=1 THEN 0 ELSE review END WHERE id=?', [(int)$on, (int)$on, $id]);
            });
            $log($id . ($on ? ' 启用' : ' 停用'));
            break;
        case 'rebind':
            $uuid = str_in($d, 'uuid', 36);
            try {
                $s2 = komari_fetch()[$uuid] ?? throw new HttpError(404, 'Komari 中没有该 UUID');
            } catch (HttpError $e) {
                throw $e;
            } catch (RuntimeException $e) {
                throw new HttpError(502, $e->getMessage());
            }
            tx(function () use ($id, $uuid, $s2) {
                if (row('SELECT 1 FROM nodes WHERE source=? AND uuid=? AND id!=?', [LG_KOMARI_SOURCE, $uuid, $id])) {
                    throw new HttpError(409, '该 UUID 已绑定其他节点');
                }
                q('UPDATE nodes SET uuid=?, enabled=0, review=0 WHERE id=?', [$uuid, $id]);
                apply_remote($id, $s2);
            });
            $log("$id $uuid");
            break;
        case 'limits':
            $diff = save_limits($d);
            if ($diff !== '') {
                $log($diff);
            }
            break;
        case 'account':
            $u = row('SELECT * FROM users WHERE id=?', [(int)($d['uid'] ?? 0)]) ?? throw new HttpError(404, '账号不存在');
            $pw = $d['password'] ?? '';
            if (!is_string($pw)) {
                throw new HttpError(400, '密码无效');
            }
            if ($pw !== '') {
                check_password($pw);
            }
            $name = str_in($d, 'username', 64);
            $mail = str_in($d, 'email', 120);
            if (!preg_match('/^[A-Za-z0-9_.-]{2,64}$/D', $name) || ($mail !== '' && !filter_var($mail, FILTER_VALIDATE_EMAIL))) {
                throw new HttpError(400, '账号或邮箱无效');
            }
            if (row('SELECT 1 FROM users WHERE username=? AND id!=?', [$name, $u['id']])) {
                throw new HttpError(409, '账号已存在');
            }
            q('UPDATE users SET username=?, email=? WHERE id=?', [$name, $mail, $u['id']]);
            if ($pw !== '') {
                set_password($u['id'], $pw);
            }
            $log($u['username'] . ($pw !== '' ? ' 改密' : ''));
            break;
        default:
            throw new HttpError(404, '不存在');
    }
    json_out(['ok' => true]);
}

function admin_state(): array
{
    expire_jobs();
    $jobs = [];
    foreach (q('SELECT id,node,kind,status,error,params FROM jobs ORDER BY created')->fetchAll() as $j) {
        // 最近一次成功的操作决定是否已部署
        $jobs[$j['node']] = ['id' => $j['id'], 'kind' => $j['kind'], 'status' => $j['status'], 'error' => $j['error'],
            'billing_day' => json_decode($j['params'], true)['billing_day'],
            'deployed' => $j['status'] === 'success' ? $j['kind'] === 'deploy' : ($jobs[$j['node']]['deployed'] ?? false)];
    }
    return [
        'nodes' => array_map(fn($n) => $n + ['paired' => (bool)read_keys(key_file($n['id'])), 'job' => $jobs[$n['id']] ?? null, 'lim' => meta('lim|' . $n['id']) === '1'], all_nodes()),
        'paused' => meta('sync_paused') === '1',
        'users' => q('SELECT id,username,email FROM users ORDER BY id')->fetchAll(),
        'limits' => site_limits(),
        'limit_rules' => LIMIT_RULES,
        'komari' => LG_KOMARI_URL,
        'now' => now(),
    ];
}
