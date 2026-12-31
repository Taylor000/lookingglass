<?php declare(strict_types=1);
// 节点角色：验票、测速、固定诊断

function node_route(string $path): void
{
    $routes = [
        '/api/info' => ['GET', 'node_info'], '/api/latency' => ['GET', 'node_latency'],
        '/api/session' => ['POST', 'node_session'], '/api/down' => ['GET', 'node_down'],
        '/api/up' => ['POST', 'node_up'], '/api/stop' => ['POST', 'node_stop'],
        '/api/check' => ['POST', 'node_check'], '/api/health' => ['POST', 'node_health'],
    ];
    if (!isset($routes[$path])) {
        throw new HttpError(404, '不存在');
    }
    header('Vary: Origin');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($origin !== null && $origin !== LG_ORIGIN) {
        throw new HttpError(403, '来源不允许');
    }
    if ($origin !== null) {
        header('Access-Control-Allow-Origin: ' . LG_ORIGIN);
        header('Access-Control-Expose-Headers: Retry-After');
    }
    [$verb, $fn] = $routes[$path];
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        if ($origin === null) {
            throw new HttpError(403, '来源不允许');
        }
        header('Access-Control-Allow-Methods: GET, POST');
        header('Access-Control-Allow-Headers: Content-Type, X-LG-Ticket, X-Test-Token');
        header('Access-Control-Max-Age: 300');
        http_response_code(204);
        return;
    }
    method($verb);
    $fn();
}

function ticket(string $action): array
{
    $c = verify($_SERVER['HTTP_X_LG_TICKET'] ?? '', read_keys(LG_KEYS . '/node.key'), LG_ORIGIN, LG_NODE_ID);
    if (($c['act'] ?? '') !== $action) {
        throw new HttpError(403, '凭证与操作不符');
    }
    remote_limits((array)($c['lim'] ?? []));
    return $c;
}

/** 一次性消费，主键冲突即重放。 */
function consume(array $c, string $src): void
{
    $n = q('INSERT OR IGNORE INTO tickets(jti,action,node,src,ts,exp,uses) VALUES(?,?,?,?,?,?,1)',
        [$c['jti'], $c['act'], LG_NODE_ID, $src, now(), $c['exp']])->rowCount();
    if ($n !== 1) {
        throw new HttpError(403, '凭证已使用');
    }
}

/** probe 票可重复用于 info 和最多 12 次 latency，首次使用后绑定出口。 */
function use_probe(string $ip, bool $latency): void
{
    $c = ticket('probe');
    tx(function () use ($c, $ip, $latency) {
        $h = ip_hash($ip);
        q('INSERT OR IGNORE INTO tickets(jti,action,node,src,ts,exp) VALUES(?,?,?,?,?,?)', [$c['jti'], 'probe', LG_NODE_ID, $h, now(), $c['exp']]);
        $t = row('SELECT src,uses FROM tickets WHERE jti=?', [$c['jti']]);
        if ($t['src'] !== $h) {
            throw new HttpError(403, '出口地址已变化，请重试');
        }
        if (!$latency) {
            return;
        }
        if ($t['uses'] >= 12) {
            throw new HttpError(403, '探测凭证次数已用完');
        }
        rate('latency', source_key($ip), [60 => limits()['latency_minute']]);
        q('UPDATE tickets SET uses=uses+1 WHERE jti=?', [$c['jti']]);
    });
}

function period_start(): int
{
    $d = limits()['billing_day'];
    $t = now();
    $s = mktime(0, 0, 0, (int)date('n', $t), $d, (int)date('Y', $t));
    return $s <= $t ? $s : mktime(0, 0, 0, (int)date('n', $t) - 1, $d, (int)date('Y', $t));
}

/** 当前日、周期已用额度。 */
function budget(): array
{
    $l = limits();
    $dk = 'D' . date('Y-m-d', now());
    $ps = period_start();
    $pk = 'P' . date('Y-m-d', $ps);
    $d = row('SELECT bytes,runs FROM usage WHERE k=?', [$dk]) ?? ['bytes' => 0, 'runs' => 0];
    $p = row('SELECT bytes,runs FROM usage WHERE k=?', [$pk]) ?? ['bytes' => 0, 'runs' => 0];
    $cost = $l['down_bytes'] + $l['up_bytes'];
    $dayOk = $d['bytes'] + $cost <= $l['day_bytes'] && $d['runs'] < $l['day_runs'];
    $perOk = $p['bytes'] + $cost <= $l['period_bytes'];
    return ['dk' => $dk, 'pk' => $pk, 'cost' => $cost, 'ok' => $dayOk && $perOk,
        'retry' => $perOk ? day_start() + 86400 - now() : strtotime('+1 month', $ps) - now(),
        'day_left' => max(0, $l['day_bytes'] - $d['bytes']), 'period_left' => max(0, $l['period_bytes'] - $p['bytes']),
        'runs_left' => max(0, $l['day_runs'] - $d['runs']),
        'warn' => $d['bytes'] >= $l['day_bytes'] * 0.8 || $p['bytes'] >= $l['period_bytes'] * 0.8 || $d['runs'] >= $l['day_runs'] * 0.8];
}

function node_info(): void
{
    $ip = client_ip();
    use_probe($ip, false);
    $b = budget();
    json_out(['name' => defined('LG_NODE_NAME') ? LG_NODE_NAME : LG_NODE_ID, 'ip' => $ip,
        'speed' => LG_SPEED_ENABLED && $b['ok'], 'speed_on' => LG_SPEED_ENABLED,
        'isp' => array_map(fn($t) => $t !== null, isp_targets()),
        'day_left' => $b['day_left'], 'period_left' => $b['period_left'], 'runs_left' => $b['runs_left'], 'warn' => $b['warn']]);
}

function node_latency(): void
{
    use_probe(client_ip(), true);
    header('Cache-Control: no-store');
    http_response_code(204);
}

function node_session(): void
{
    $c = ticket('speed');
    $ip = client_ip();
    body_json();
    json_out(['token' => start_speed($c, $ip), 'limits' => array_intersect_key(limits(),
        array_flip(['down_bytes', 'down_secs', 'up_bytes', 'up_secs']))]);
}

function start_speed(array $c, string $ip): string
{
    $src = source_key($ip);
    // 票据先独立提交，后续被限额拒绝也不能重用
    tx(fn() => consume($c, $src));
    $token = bin2hex(random_bytes(32));
    try {
        tx(function () use ($ip, $src, $token) {
            if (!LG_SPEED_ENABLED) {
                throw new HttpError(403, '本节点已关闭测速');
            }
            $l = limits();
            $t = now();
            $busy = val("SELECT MAX(expires) FROM leases WHERE kind='speed' AND phase!='done' AND expires>?", [$t]);
            if ($busy !== null) {
                throw new HttpError(429, '节点正忙，请稍后再试', max(1, (int)$busy - $t));
            }
            $b = budget();
            if (!$b['ok']) {
                throw new HttpError(429, '节点测速额度已用完', $b['retry']);
            }
            rate('speed', $src, [$l['speed_gap'] => 1] + [3600 => $l['speed_hour']], $l['speed_day']);
            foreach ([$b['dk'], $b['pk']] as $k) {
                q('INSERT INTO usage(k,bytes,runs) VALUES(?,?,1) ON CONFLICT(k) DO UPDATE SET bytes=bytes+excluded.bytes, runs=runs+1', [$k, $b['cost']]);
            }
            q("INSERT INTO leases(token,kind,ip,src,phase,created,expires) VALUES(?,'speed',?,?,'new',?,?)",
                [hash('sha256', $token), ip_hash($ip), $src, $t, $t + 45]);
        });
    } catch (HttpError $e) {
        audit('speed', 'reject', $src, $e->getMessage());
        throw $e;
    }
    audit('speed', 'start', $src);
    return $token;
}

function lease(): array
{
    $tok = $_SERVER['HTTP_X_TEST_TOKEN'] ?? '';
    if (!preg_match('/^[0-9a-f]{64}$/D', $tok)) {
        throw new HttpError(403, '缺少有效令牌');
    }
    $l = row("SELECT * FROM leases WHERE token=? AND kind='speed'", [hash('sha256', $tok)]);
    if (!$l || !hash_equals($l['ip'], ip_hash(client_ip()))) {
        throw new HttpError(403, '令牌无效');
    }
    return $l;
}

/** 原子进入某阶段，每阶段只能成功一次。 */
function enter_phase(array $l, string $from, string $to, int $secs): void
{
    if (!LG_SPEED_ENABLED) {
        throw new HttpError(403, '本节点已关闭测速');
    }
    $t = now();
    $n = tx(fn() => q('UPDATE leases SET phase=?, expires=MAX(expires,?) WHERE token=? AND phase=? AND cancel=0 AND created>?',
        [$to, $t + $secs + 20, $l['token'], $from, $t - 45])->rowCount());
    if ($n !== 1) {
        throw new HttpError(403, '令牌已使用、已取消或已过期');
    }
}

function cancelled(string $token): bool
{
    return (int)val('SELECT cancel FROM leases WHERE token=?', [$token]) !== 0;
}

function node_down(): void
{
    $l = lease();
    if (isset($_SERVER['HTTP_RANGE'])) {
        throw new HttpError(416, '不支持 Range');
    }
    $lim = limits();
    enter_phase($l, 'new', 'down', $lim['down_secs']);
    ignore_user_abort(true);
    $sent = 0;
    $t0 = hrtime(true);
    $ok = false;
    try {
        header('Content-Type: application/octet-stream');
        header('Cache-Control: no-store, no-transform');
        header('X-Accel-Buffering: no');
        $pool = random_bytes(MIB);
        $end = $t0 + $lim['down_secs'] * 1000000000;
        $poll = $t0;
        while ($sent < $lim['down_bytes'] && ($t = hrtime(true)) < $end) {
            if ($t - $poll > 250000000) {
                $poll = $t;
                if (cancelled($l['token'])) {
                    break;
                }
            }
            $n = min(65536, $lim['down_bytes'] - $sent);
            echo substr($pool, random_int(0, MIB - 65536), $n);
            flush();
            if (connection_aborted()) {
                break;
            }
            $sent += $n;
        }
        $ok = true;
    } finally {
        $ms = intdiv(hrtime(true) - $t0, 1000000);
        // 取消过的任务到这里才真正释放并发名额
        q("UPDATE leases SET down_bytes=?, down_ms=?, phase=CASE WHEN cancel=1 THEN 'done' ELSE 'ready' END WHERE token=?", [$sent, $ms, $l['token']]);
        audit('down', $ok ? 'ok' : 'error', $l['src'], '', $sent, $ms);
    }
}

function node_up(): void
{
    $l = lease();
    $lim = limits();
    if (!ctype_digit($_SERVER['CONTENT_LENGTH'] ?? '')) {
        throw new HttpError(411, '上传须声明长度');
    }
    if ((int)$_SERVER['CONTENT_LENGTH'] > $lim['up_bytes']) {
        throw new HttpError(413, '上传超过上限');
    }
    enter_phase($l, 'ready', 'up', $lim['up_secs']);
    ignore_user_abort(true);
    $got = 0;
    $over = false;
    $t0 = $last = hrtime(true);
    try {
        $in = fopen('php://input', 'rb');
        $end = $t0 + $lim['up_secs'] * 1000000000;
        $poll = $t0;
        while (($t = hrtime(true)) < $end) {
            if ($t - $poll > 250000000) {
                $poll = $t;
                if (cancelled($l['token'])) {
                    break;
                }
            }
            $buf = fread($in, 65536);
            if ($buf === false || $buf === '') {
                break;
            }
            if ($got === 0) {
                $t0 = hrtime(true); // 从首块到达开始计时
            }
            $got += strlen($buf);
            $last = hrtime(true);
            if ($got > $lim['up_bytes']) {
                $over = true;
                break;
            }
        }
    } finally {
        $ms = max(1, intdiv($last - $t0, 1000000));
        q("UPDATE leases SET up_bytes=?, up_ms=?, phase='done' WHERE token=?", [$got, $ms, $l['token']]);
        audit('up', $over ? 'over' : 'ok', $l['src'], '', $got, $ms);
    }
    if ($over) {
        throw new HttpError(413, '上传超过上限');
    }
    json_out(['bytes' => $got, 'ms' => $ms]);
}

/** 停止并返回服务端已记录的结果，可重复调用。 */
function node_stop(): void
{
    $l = lease();
    q("UPDATE leases SET cancel=1, phase=CASE WHEN phase IN('new','ready') THEN 'done' ELSE phase END WHERE token=?", [$l['token']]);
    for ($i = 0; $i < 30; $i++) {
        $l = row('SELECT * FROM leases WHERE token=?', [$l['token']]);
        if (!$l || $l['phase'] === 'done') {
            break;
        }
        usleep(100000);
    }
    json_out(['stopped' => ($l['phase'] ?? 'done') === 'done', 'down_bytes' => $l['down_bytes'] ?? null, 'down_ms' => $l['down_ms'] ?? null,
        'up_bytes' => $l['up_bytes'] ?? null, 'up_ms' => $l['up_ms'] ?? null]);
}

function node_health(): void
{
    $c = ticket('health');
    if (!is_string($c['nonce'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $c['nonce'])) {
        throw new HttpError(403, '缺少有效凭证');
    }
    tx(fn() => consume($c, 'health'));
    $t = now();
    json_out(['proof' => sign(['iss' => LG_NODE_ID, 'aud' => LG_ORIGIN, 'jti' => bin2hex(random_bytes(16)), 'iat' => $t, 'exp' => $t + 30,
        'nonce' => $c['nonce'], 'proto' => LG_PROTO, 'speed' => LG_SPEED_ENABLED, 'lim' => 1], read_keys(LG_KEYS . '/node.key'))]);
}

// ---------- 诊断 ----------

function emit(array $d): bool
{
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    flush();
    return !connection_aborted();
}

function node_check(): void
{
    $c = ticket('check');
    $ip = client_ip();
    $d = body_json();
    $type = $d['type'] ?? null;
    $isp = $d['isp'] ?? 'all';
    if (!in_array($type, CHECKS, true) || array_diff(array_keys($d), ['type', 'isp'])
        || ($type === 'isp' ? !in_array($isp, [...ISPS, 'all'], true) : isset($d['isp']))) {
        throw new HttpError(400, '诊断类型无效');
    }
    // 凭证绑定了具体诊断项
    if (($c['chk'] ?? '') !== ($type === 'isp' ? "isp:$isp" : $type)) {
        throw new HttpError(403, '凭证与操作不符');
    }
    if ($type !== 'isp' && !public_ip($ip)) {
        throw new HttpError(403, '来源不是公网地址，无法诊断');
    }
    $id = start_check($c, $ip, $type);
    ignore_user_abort(true);
    $t0 = hrtime(true);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-store, no-transform');
    header('X-Accel-Buffering: no');
    $status = 'error';
    try {
        if ($type === 'isp') {
            foreach ($isp === 'all' ? ISPS : [$isp] as $k) {
                if (!run_isp($k)) {
                    break;
                }
            }
        } else {
            emit(['t' => 'start', 'type' => $type, 'target' => $ip, 'time' => now()]);
            run_probe($type, $ip, 'emit');
        }
        emit(['t' => 'end']);
        $status = 'ok';
    } finally {
        q('DELETE FROM leases WHERE token=?', [$id]);
        audit("check:$type", $status, source_key($ip), '', 0, intdiv(hrtime(true) - $t0, 1000000));
    }
}

function start_check(array $c, string $ip, string $type): string
{
    $src = source_key($ip);
    tx(fn() => consume($c, $src));
    $id = bin2hex(random_bytes(16));
    try {
        tx(function () use ($src, $id) {
            $l = limits();
            $t = now();
            if ((int)val("SELECT COUNT(*) FROM leases WHERE kind='check' AND expires>?", [$t]) >= $l['check_parallel']) {
                throw new HttpError(429, '节点诊断繁忙，请稍后再试', 10);
            }
            rate('check', $src, [60 => $l['check_minute'], 3600 => $l['check_hour']]);
            q("INSERT INTO leases(token,kind,ip,src,phase,created,expires) VALUES(?,'check','',?,'run',?,?)", [$id, $src, $t, $t + 75]);
        });
    } catch (HttpError $e) {
        audit("check:$type", 'reject', $src, $e->getMessage());
        throw $e;
    }
    return $id;
}

function run_isp(string $k): bool
{
    $t = isp_targets()[$k];
    if ($t === null) {
        return emit(['t' => 'unset', 'isp' => $k]);
    }
    $key = "isp:$k:" . $t['ip'];
    $hit = row('SELECT v,ts FROM cache WHERE k=? AND ts>?', [$key, now() - 600]);
    emit(['t' => 'start', 'type' => 'isp', 'isp' => $k, 'name' => $t['name'], 'target' => $t['ip'],
        'time' => $hit ? (int)$hit['ts'] : now(), 'cached' => (bool)$hit]);
    if ($hit) {
        foreach (json_decode($hit['v'], true) as $r) {
            emit($r);
        }
        return !connection_aborted();
    }
    $rows = [];
    $done = run_probe('route', $t['ip'], function (array $r) use (&$rows): bool {
        $rows[] = $r;
        return emit($r);
    });
    // 只缓存完整跑完且有结果的路径
    if ($done && array_filter($rows, fn($r) => $r['t'] === 'hop')) {
        q('INSERT INTO cache(k,v,ts) VALUES(?,?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, ts=excluded.ts', [$key, json_encode($rows), now()]);
    }
    return !connection_aborted();
}

/** 执行固定程序。参数为数组，不经过 shell。返回是否正常跑完。 */
function run_probe(string $type, string $ip, callable $emit): bool
{
    if (!public_ip($ip)) {
        throw new HttpError(403, '目标地址不允许');
    }
    $v = str_contains($ip, ':') ? '-6' : '-4';
    $cmd = match ($type) {
        'loss' => ['/usr/bin/ping', $v, '-n', '-c', '10', '-i', '0.5', '-W', '2', $ip],
        'route' => ['/usr/sbin/traceroute', $v, '-I', '-n', '-q', '1', '-w', '2', '-m', '30', '-N', '6', $ip],
        'mtr' => ['/usr/bin/mtr', $v, '-n', '-c', '8', '-m', '30', '-G', '2', '--json', $ip],
    };
    $p = proc_open($cmd, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, '/tmp', ['LC_ALL' => 'C', 'PATH' => '/usr/bin:/usr/sbin']);
    if (!is_resource($p)) {
        throw new RuntimeException('诊断程序启动失败');
    }
    stream_set_blocking($pipes[1], false);
    $end = hrtime(true) + limits()['check_secs'] * 1000000000;
    $buf = '';
    $total = 0;
    $beat = hrtime(true);
    $done = false;
    try {
        while (true) {
            $r = [$pipes[1]];
            $w = $e = null;
            @stream_select($r, $w, $e, 0, 200000);
            $chunk = (string)fread($pipes[1], 8192);
            $total += strlen($chunk);
            $buf .= $chunk;
            if ($type !== 'mtr') {
                while (($i = strpos($buf, "\n")) !== false) {
                    $o = parse_line($type, substr($buf, 0, $i));
                    $buf = substr($buf, $i + 1);
                    if ($o && !$emit($o)) {
                        return false;
                    }
                }
            }
            if (feof($pipes[1])) {
                $done = true;
                break;
            }
            if ($total > 131072 || hrtime(true) > $end) {
                $emit(['t' => 'note', 'text' => '已达到时间或输出上限，结果不完整']);
                break;
            }
            // 空行心跳用于发现浏览器断开
            if (hrtime(true) - $beat > 1000000000) {
                $beat = hrtime(true);
                echo "\n";
                flush();
                if (connection_aborted()) {
                    return false;
                }
            }
        }
        if ($type === 'mtr' && $done) {
            foreach (json_decode($buf, true)['report']['hubs'] ?? [] as $h) {
                $hop = ($h['host'] ?? '???') === '???' ? null : (string)$h['host'];
                $emit(['t' => 'mtr', 'n' => (int)$h['count'], 'ip' => $hop, 'net' => backbone($hop), 'loss' => (float)$h['Loss%'],
                    'avg' => (float)$h['Avg'], 'best' => (float)$h['Best'], 'worst' => (float)$h['Wrst']]);
            }
        }
        return $done;
    } finally {
        if (proc_get_status($p)['running']) {
            proc_terminate($p, 9);
        }
        fclose($pipes[1]);
        proc_close($p);
    }
}

function parse_line(string $type, string $s): ?array
{
    if ($type === 'loss') {
        if (preg_match('/icmp_seq=(\d+) .*time=([\d.]+) ms/', $s, $m)) {
            return ['t' => 'ping', 'n' => (int)$m[1], 'ms' => (float)$m[2]];
        }
        if (preg_match('/^(\d+) packets transmitted, (\d+) received/', $s, $m)) {
            return ['t' => 'loss', 'sent' => (int)$m[1], 'recv' => (int)$m[2], 'loss' => $m[1] > 0 ? round(100 - $m[2] * 100 / $m[1], 1) : 100.0];
        }
        return null;
    }
    if (preg_match('/^\s*(\d+)\s+([0-9a-fA-F:.]+)\s+([\d.]+) ms/', $s, $m)) {
        return ['t' => 'hop', 'n' => (int)$m[1], 'ip' => $m[2], 'ms' => (float)$m[3], 'net' => backbone($m[2])];
    }
    if (preg_match('/^\s*(\d+)\s+\*/', $s, $m)) {
        return ['t' => 'hop', 'n' => (int)$m[1], 'ip' => null, 'ms' => null, 'net' => null];
    }
    return null;
}

/** 本地识别少数公认的骨干网段，其余一律未知，不做外部查询。 */
function backbone(?string $ip): ?string
{
    if ($ip === null || str_contains($ip, ':')) {
        return null;
    }
    foreach (['59.43.0.0/16' => '电信 CN2 (AS4809)', '202.97.0.0/16' => '电信 163 (AS4134)', '219.158.0.0/16' => '联通 169 (AS4837)',
                 '218.105.0.0/16' => '联通 9929 (AS9929)', '210.51.0.0/16' => '联通 9929 (AS9929)',
                 '221.183.0.0/16' => '移动 CMNET (AS9808)', '221.176.0.0/16' => '移动 CMNET (AS9808)',
                 '223.118.0.0/15' => '移动国际 CMI', '223.120.0.0/15' => '移动国际 CMI / CMIN2'] as $c => $n) {
        if (in_cidr($ip, $c)) {
            return $n;
        }
    }
    return null;
}
