<?php declare(strict_types=1);
// 在一次性容器内运行：模拟时钟验证限额、票据与同步规则
require '/app/lib/core.php';
require '/app/lib/node.php';
require '/app/lib/controller.php';
const LG_ROLE = 'node';
const LG_ORIGIN = 'https://lg.test';
const LG_NODE_ID = 'n-a';
const LG_SPEED_ENABLED = true;
const LG_KOMARI_SOURCE = 'k.test';
date_default_timezone_set('Asia/Shanghai');
$pass = $fail = 0;
function ok(string $name, bool $c): void { global $pass, $fail; $c ? $pass++ : $fail++; echo $c ? '通过 ' : '失败 ', $name, "\n"; }
function code(callable $f): int { try { $f(); return 200; } catch (HttpError $e) { return $e->status; } }
function at(string $t): void { $GLOBALS['LG_NOW'] = strtotime($t); }
function c(string $act = 'speed'): array { return ['jti' => bin2hex(random_bytes(16)), 'act' => $act, 'exp' => now() + 30]; }
function done(): void { q("UPDATE leases SET phase='done'"); }
function clean(): void { foreach (['events', 'leases', 'usage', 'tickets'] as $t) q("DELETE FROM $t"); }

ok('公网判断', public_ip('8.8.8.8') && public_ip('2606:4700::1') && !array_filter(['10.1.1.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '::1', 'fd00::1', 'fe80::1', '::ffff:10.0.0.1', '224.0.0.1', 'x', '2001:db8::1'], 'public_ip'));
ok('IPv4 映射规范化', norm_ip('::ffff:1.2.3.4') === '1.2.3.4');
ok('同 /64 归并', source_key('2606:4700:1:2::1') === source_key('2606:4700:1:2:ffff::9') && source_key('2606:4700:1:2::1') !== source_key('2606:4700:1:3::1'));

at('2026-03-10 10:00:00');
ok('首次测速', code(fn() => start_speed(c(), '8.8.8.8')) === 200);
ok('并发拒绝', code(fn() => start_speed(c(), '9.9.9.9')) === 429);
done();
at('2026-03-10 10:01:59');
ok('119 秒拒绝', code(fn() => start_speed(c(), '8.8.8.8')) === 429);
at('2026-03-10 10:02:00');
ok('120 秒放行', code(fn() => start_speed(c(), '8.8.8.8')) === 200); done();
at('2026-03-10 10:04:00');
start_speed(c(), '8.8.8.8'); done();
at('2026-03-10 10:30:00');
ok('小时第 4 次拒绝', code(fn() => start_speed(c(), '8.8.8.8')) === 429);
at('2026-03-10 11:00:00');
ok('滚动小时恢复', code(fn() => start_speed(c(), '8.8.8.8')) === 200); done();
at('2026-03-10 13:00:00'); start_speed(c(), '8.8.8.8'); done();
at('2026-03-10 15:00:00'); start_speed(c(), '8.8.8.8'); done();
at('2026-03-10 23:59:59');
ok('自然日第 7 次拒绝', code(fn() => start_speed(c(), '8.8.8.8')) === 429);
at('2026-03-11 00:00:00');
ok('跨日恢复', code(fn() => start_speed(c(), '8.8.8.8')) === 200); done();

clean(); at('2026-03-10 08:00:00');
for ($i = 1; $i <= 12; $i++) { start_speed(c(), "8.8.4.$i"); done(); }
ok('每日 12 场后拒绝', code(fn() => start_speed(c(), '8.8.4.99')) === 429);
ok('预扣 80 MiB', budget()['day_left'] === (1024 - 960) * MIB && budget()['warn']);
clean(); at('2026-03-31 12:00:00');
q('INSERT INTO usage VALUES(?,?,1)', ['P2026-03-01', 20480 * MIB - 80 * MIB + 1]);
ok('周期额度不足拒绝', code(fn() => start_speed(c(), '8.8.8.8')) === 429);
at('2026-04-01 00:00:00');
ok('新周期恢复', code(fn() => start_speed(c(), '8.8.8.8')) === 200);

clean(); $t = c();
start_speed($t, '8.8.8.8'); done();
ok('重复兑换拒绝', code(fn() => start_speed($t, '7.7.7.7')) === 403);

$k = ['a1' => random_bytes(32)]; $k2 = ['a1' => random_bytes(32)];
$mk = fn($aud, $ttl, $key) => sign(['iss' => LG_ORIGIN, 'aud' => $aud, 'act' => 'speed', 'jti' => bin2hex(random_bytes(16)), 'iat' => now(), 'exp' => now() + $ttl], $key);
ok('有效票', code(fn() => verify($mk('n-a', 30, $k), $k, LG_ORIGIN, 'n-a')) === 200);
ok('其他节点的票', code(fn() => verify($mk('n-b', 30, $k), $k, LG_ORIGIN, 'n-a')) === 403);
ok('错误密钥', code(fn() => verify($mk('n-a', 30, $k2), $k, LG_ORIGIN, 'n-a')) === 403);
ok('过长有效期', code(fn() => verify($mk('n-a', 3600, $k), $k, LG_ORIGIN, 'n-a')) === 403);
$old = $mk('n-a', 30, $k); $GLOBALS['LG_NOW'] += 40;
ok('过期票', code(fn() => verify($old, $k, LG_ORIGIN, 'n-a')) === 403);
$none = rtrim(strtr(base64_encode('{"alg":"none","kid":"a1"}'), '+/', '-_'), '=') . '.e30.';
ok('alg none', code(fn() => verify($none, $k, LG_ORIGIN, 'n-a')) === 403);

clean();
for ($i = 0; $i < 2; $i++) { start_check(c('check'), '8.8.8.8', 'loss'); }
ok('诊断并发 2', code(fn() => start_check(c('check'), '9.9.9.9', 'loss')) === 429);
q('DELETE FROM leases');
ok('诊断每分钟 2 次', code(fn() => start_check(c('check'), '8.8.8.8', 'loss')) === 429);

// 登录冷却
for ($i = 0; $i < 5; $i++) attempt(['x']);
ok('第 6 次登录冷却', code(fn() => attempt(['x'])) === 429);
$GLOBALS['LG_NOW'] += 901;
ok('冷却后恢复', code(fn() => attempt(['x'])) === 200);

// Komari 同步
$u = fn(int $i) => sprintf('%08d-0000-4000-8000-000000000000', $i);
$snap = fn(array $names) => komari_parse(json_encode(['status' => 'success', 'data' => array_map(fn($i, $n) => ['uuid' => $u($i), 'name' => $n, 'group' => 'G', 'region' => 'JP'], array_keys($names), $names)]));
$s = $snap([1 => '同名', 2 => '同名', 3 => '丙']);
$a = select_node($s[$u(1)]); $b = select_node($s[$u(2)]);
ok('重名不合并、默认不启用', $a !== $b && !val('SELECT SUM(enabled) FROM nodes'));
save_node($a, ['domain' => 'a.test.com', 'alias' => '别名']);
ok('域名冲突', code(fn() => save_node($b, ['domain' => 'a.test.com'])) === 409);
q('UPDATE nodes SET selected=0 WHERE id=?', [$a]);
ok('移除后释放域名', code(fn() => save_node($b, ['domain' => 'a.test.com'])) === 200 && val('SELECT domain FROM nodes WHERE id=?', [$a]) === null);
save_node($b, ['domain' => '']); q('UPDATE nodes SET selected=1 WHERE id=?', [$a]); save_node($a, ['domain' => 'a.test.com']);
q('UPDATE nodes SET enabled=1 WHERE id=?', [$a]);
ok('访客只见已启用', count(visible_nodes()) === 1);
$sync = fn(callable $f) => sync_selected('t', $f);
$sync(fn() => $snap([1 => '改名', 3 => '丙']));
$n = row('SELECT * FROM nodes WHERE id=?', [$a]);
ok('改名同步且不覆盖本地字段', $n['name'] === '改名' && $n['alias'] === '别名' && $n['domain'] === 'a.test.com' && $n['enabled'] === 1);
ok('未勾选不入库', !row('SELECT 1 FROM nodes WHERE uuid=?', [$u(3)]));
foreach (['[]', '{"status":"success","data":[]}', '{"status":"error"}', '{"status":"success","total":9,"data":[{"uuid":"' . $u(1) . '","name":"a"}]}', 'x'] as $bad) $sync(fn() => komari_parse($bad));
ok('异常返回不算缺失', val('SELECT missing FROM nodes WHERE id=?', [$a]) === 0);
$sync(fn() => $snap([3 => '丙']));
ok('缺失一次仍启用', val('SELECT enabled FROM nodes WHERE id=?', [$a]) === 1);
$sync(fn() => $snap([3 => '丙']));
$n = row('SELECT * FROM nodes WHERE id=?', [$a]);
ok('缺失两次暂停待复核', $n['enabled'] === 0 && $n['review'] === 1);
$sync(fn() => $snap([1 => '改名', 2 => 'x']));
ok('恢复后不自动启用', val('SELECT enabled FROM nodes WHERE id=?', [$a]) === 0);
// 部署任务
q("UPDATE nodes SET selected=1, domain='a.test.com' WHERE id=?", [$a]); q('UPDATE nodes SET domain=NULL WHERE id=?', [$b]);
ok('无域名不能部署', code(fn() => create_job($b, 'deploy', 1)) === 400);
$j = create_job($a, 'deploy', 5);
ok('同节点任务互斥', code(fn() => create_job($a, 'deploy', 1)) === 409);
$cl = claim_job();
ok('领取一次', $cl['id'] === $j && $cl['billing_day'] === 5 && $cl['domain'] === 'a.test.com' && claim_job() === null);
job_progress(['id' => $j, 'status' => 'success', 'log' => 'ok']);
ok('结束后不可再写', code(fn() => job_progress(['id' => $j, 'status' => 'running'])) === 404);
$j = create_job($a, 'uninstall', 1); $GLOBALS['LG_NOW'] += 61;
ok('工作台不响应则失败', claim_job() === null && val('SELECT status FROM jobs WHERE id=?', [$j]) === 'failed');
// 频控设置
clean(); remote_limits(['speed_gap' => 0, 'speed_hour' => 100, 'speed_day' => 100, 'day_runs' => 20, 'day_mib' => 1600]);
for ($i = 0; $i < 20; $i++) { $r = code(fn() => start_speed(c(), '8.8.8.8')); done(); }
ok('票据放宽节点限额', $r === 200 && code(fn() => start_speed(c(), '8.8.8.8')) === 429);
remote_limits(['day_runs' => 0, 'day_mib' => '9', 'down_bytes' => 1]);
ok('越界与未知限额忽略', limits()['day_runs'] === 12 && limits()['day_bytes'] === 1024 * MIB && limits()['down_bytes'] === 64 * MIB);
clean(); remote_limits(['speed_gap' => 3600, 'speed_hour' => 5]);
start_speed(c(), '8.8.8.8'); done(); $GLOBALS['LG_NOW'] += 3599;
ok('间隔恰为一小时仍生效', code(fn() => start_speed(c(), '8.8.8.8')) === 429);
remote_limits([]);
$def = site_limits();
ok('频控默认值与节点一致', $def['speed_gap'] === limits()['speed_gap'] && $def['speed_hour'] === limits()['speed_hour'] && $def['speed_day'] === limits()['speed_day']
    && $def['day_runs'] === limits()['day_runs'] && $def['day_mib'] * MIB === limits()['day_bytes'] && $def['period_mib'] * MIB === limits()['period_bytes']);
ok('频控越界拒绝', code(fn() => save_limits(['site_day' => 0] + $def)) === 400 && code(fn() => save_limits(['site_day' => '5'] + $def)) === 400 && code(fn() => save_limits([])) === 400);
clean(); q('UPDATE nodes SET selected=1, enabled=1 WHERE id=?', [$a]); write_keys($a, ['k1' => random_bytes(32)]);
$iss = fn() => code(fn() => issue_tickets(['action' => 'speed', 'nodes' => [$a]], '8.8.8.8'));
ok('主站默认间隔', $iss() === 200 && $iss() === 429);
$diff = save_limits(['site_gap' => 0, 'site_parallel' => 2, 'speed_day' => 9] + $def);
ok('保存后立即生效', $iss() === 200 && $iss() === 429 && str_contains($diff, 'site_gap 60→0'));
$tk = issue_tickets(['action' => 'probe', 'nodes' => [$a]], '8.8.8.8')[$a];
ok('票据携带节点限额', ((array)verify($tk, read_keys(key_file($a)), LG_ORIGIN, $a)['lim'])['speed_day'] === 9);
q('DELETE FROM results');
// 测速结果
$ins = fn(string $j) => q("INSERT INTO results(jti,ts,node,ip,status) VALUES(?,?,?,'8.8.8.8','started')", [$j, now(), $a]);
$good = ['jti' => str_repeat('a', 32), 'status' => 'ok', 'ping' => 180, 'down_bytes' => 1000, 'down_ms' => 10, 'up_bytes' => 1000, 'up_ms' => 10];
$ins($good['jti']);
ok('结果数值越界拒绝', code(fn() => save_result(['down_bytes' => 65 * MIB] + $good)) === 400 && code(fn() => save_result(['up_ms' => '10'] + $good)) === 400);
ok('结果只写一次', code(fn() => save_result($good)) === 200 && code(fn() => save_result($good)) === 404);
ok('未知测速票拒绝', code(fn() => save_result(['jti' => str_repeat('b', 32)] + $good)) === 404);
for ($i = 0; $i < 55; $i++) $ins(sprintf('%032d', $i));
$p1 = records('speed', '', 0); $p2 = records('speed', '', (int)$p1['next']);
ok('记录分页', count($p1['rows']) === 50 && count($p2['rows']) === 6 && $p2['next'] === null && $p2['rows'][5]['status'] === 'ok' && $p1['sum']['total'] === 56);
ok('按节点筛选', records('speed', 'n-none', 0)['rows'] === []);
$GLOBALS['LG_NOW'] += 301;
ok('超时未上报记为未完成', records('speed', '', 0)['rows'][0]['status'] === 'lost' && code(fn() => save_result(['jti' => sprintf('%032d', 1)] + $good)) === 404);
$GLOBALS['LG_NOW'] += 90 * 86400; purge();
ok('结果保留 90 天', records('speed', '', 0)['rows'] === []);
echo "\n通过 {$pass}，失败 {$fail}\n";
exit($fail ? 1 : 0);
