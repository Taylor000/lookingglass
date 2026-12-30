<?php declare(strict_types=1);
// 运维 CLI。口令只从标准输入读取，不接受命令行参数。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/lib/core.php';
require __DIR__ . '/lib/node.php';
require __DIR__ . '/lib/controller.php';

function ask(string $label): string
{
    $tty = stream_isatty(STDIN);
    if ($tty) {
        fwrite(STDERR, $label . '：');
        shell_exec('stty -echo');
    }
    $v = rtrim((string)fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDERR, "\n");
    }
    return $v;
}

try {
    load_config();
    $cmd = $argv[1] ?? '';
    switch ($cmd) {
        case 'config-check':
            echo '配置有效，角色 ' . LG_ROLE . "\n";
            break;
        case 'init-auth':
            if (LG_ROLE !== 'controller' || val('SELECT COUNT(*) FROM users')) {
                throw new RuntimeException('仅主站首次可用，账号已存在时请用 reset-password');
            }
            [$name, $mail] = [$argv[2] ?? '', $argv[3] ?? ''];
            if (!preg_match('/^[A-Za-z0-9_.-]{2,64}$/D', $name) || !filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('用法：lg.php init-auth <管理员账号> <邮箱>');
            }
            $a = ask('管理员密码');
            $v = ask('访客口令');
            check_password($a);
            check_password($v);
            tx(function () use ($name, $mail, $a, $v) {
                q("INSERT INTO users(kind,username,email,hash) VALUES('admin',?,?,?)", [$name, $mail, password_hash($a, PASSWORD_DEFAULT)]);
                q("INSERT INTO users(kind,username,hash) VALUES('visitor','visitor',?)", [password_hash($v, PASSWORD_DEFAULT)]);
            });
            echo "账号已创建\n";
            break;
        case 'reset-password':
            $u = row('SELECT id FROM users WHERE username=?', [$argv[2] ?? '']) ?? throw new RuntimeException('账号不存在，访客口令请用 visitor');
            set_password($u['id'], ask('新密码'));
            q('DELETE FROM login_attempts');
            audit('cli:reset', 'ok', 'cli', $argv[2]);
            echo "已重置，相应会话已撤销\n";
            break;
        case 'sync':
            if (LG_ROLE !== 'controller' || ($argv[2] ?? '') !== '--selected') {
                throw new RuntimeException('用法：lg.php sync --selected（仅主站）');
            }
            purge();
            if (meta('sync_paused') === '1') {
                echo "同步已暂停\n";
                break;
            }
            $r = sync_selected('cron');
            echo $r['ok'] ? "已同步 {$r['count']} 台\n" : "同步失败：{$r['error']}\n";
            exit($r['ok'] ? 0 : 1);
        case 'health':
            foreach (array_filter(all_nodes(), fn($n) => $n['selected'] && $n['domain']) as $n) {
                echo $n['id'], ' ', $n['domain'], ' ', health_check($n['id'])['msg'], "\n";
            }
            break;
        case 'budget':
            echo json_encode(budget(), JSON_PRETTY_PRINT), "\n";
            break;
        default:
            throw new RuntimeException('命令：config-check init-auth reset-password sync health budget');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
