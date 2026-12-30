<?php declare(strict_types=1);
// 首次建库。仅 CLI，已有库时退出且不覆盖。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$file = $argv[1] ?? '/data/lg.sqlite';
umask(0077);
$h = @fopen($file, 'x');
if (!$h) {
    fwrite(STDERR, "状态库已存在或目录不可写，未做任何修改\n");
    exit(1);
}
fclose($h);
$db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA journal_mode=WAL');
$db->exec(<<<'SQL'
BEGIN;
CREATE TABLE meta(k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE users(id INTEGER PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN('admin','visitor')),
  username TEXT NOT NULL UNIQUE, email TEXT NOT NULL DEFAULT '', hash TEXT NOT NULL);
CREATE TABLE sessions(id TEXT PRIMARY KEY, kind TEXT NOT NULL, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created INTEGER NOT NULL, seen INTEGER NOT NULL);
CREATE TABLE login_attempts(k TEXT PRIMARY KEY, fails INTEGER NOT NULL, until INTEGER NOT NULL DEFAULT 0, last INTEGER NOT NULL);
CREATE TABLE nodes(id TEXT PRIMARY KEY, source TEXT NOT NULL, uuid TEXT NOT NULL,
  name TEXT NOT NULL DEFAULT '', grp TEXT NOT NULL DEFAULT '', region TEXT NOT NULL DEFAULT '', online INTEGER, fetched INTEGER,
  alias TEXT NOT NULL DEFAULT '', line TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0, domain TEXT UNIQUE,
  selected INTEGER NOT NULL DEFAULT 1, enabled INTEGER NOT NULL DEFAULT 0, missing INTEGER NOT NULL DEFAULT 0, review INTEGER NOT NULL DEFAULT 0,
  health_at INTEGER, health_ok INTEGER NOT NULL DEFAULT 0, health_msg TEXT NOT NULL DEFAULT '', browser_at INTEGER,
  UNIQUE(source, uuid));
CREATE TABLE sync_runs(id INTEGER PRIMARY KEY, ts INTEGER NOT NULL, who TEXT NOT NULL, ok INTEGER NOT NULL, count INTEGER NOT NULL, error TEXT NOT NULL DEFAULT '');
CREATE TABLE tickets(jti TEXT PRIMARY KEY, action TEXT NOT NULL, node TEXT NOT NULL, src TEXT NOT NULL, ts INTEGER NOT NULL, exp INTEGER NOT NULL, uses INTEGER NOT NULL DEFAULT 0);
CREATE INDEX tickets_action ON tickets(action, ts);
CREATE TABLE leases(token TEXT PRIMARY KEY, kind TEXT NOT NULL, ip TEXT NOT NULL, src TEXT NOT NULL, phase TEXT NOT NULL, cancel INTEGER NOT NULL DEFAULT 0,
  created INTEGER NOT NULL, expires INTEGER NOT NULL, down_bytes INTEGER, down_ms INTEGER, up_bytes INTEGER, up_ms INTEGER);
CREATE TABLE usage(k TEXT PRIMARY KEY, bytes INTEGER NOT NULL, runs INTEGER NOT NULL);
CREATE TABLE events(kind TEXT NOT NULL, src TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX events_i ON events(kind, src, ts);
CREATE TABLE cache(k TEXT PRIMARY KEY, v TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE TABLE audit(id INTEGER PRIMARY KEY, ts INTEGER NOT NULL, who TEXT NOT NULL, action TEXT NOT NULL, status TEXT NOT NULL, detail TEXT NOT NULL, bytes INTEGER NOT NULL, ms INTEGER NOT NULL);
CREATE INDEX audit_ts ON audit(ts);
COMMIT;
SQL);
$st = $db->prepare('INSERT INTO meta(k,v) VALUES(?,?)');
$st->execute(['secret', bin2hex(random_bytes(32))]);
$st->execute(['initialized', (string)time()]);
echo "状态库已初始化\n";
