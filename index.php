<?php declare(strict_types=1);
// 唯一 HTTP 入口。基于 Hybula Looking Glass (MPL-2.0) 改造。
require __DIR__ . '/lib/core.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try {
    load_config();
    $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
    if ($path === '/healthz') {
        http_response_code(204);
        exit;
    }
    if (LG_ROLE === 'node') {
        require __DIR__ . '/lib/node.php';
        node_route($path);
    } else {
        require __DIR__ . '/lib/controller.php';
        controller_route($path);
    }
} catch (Throwable $e) {
    $known = $e instanceof HttpError;
    if (!$known) {
        error_log(get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    }
    if (headers_sent()) {
        exit;
    }
    if ($known && $e->retry > 0) {
        header('Retry-After: ' . $e->retry);
    }
    json_out(['error' => $known ? $e->getMessage() : '服务暂时不可用', 'retry' => $known ? $e->retry : 0], $known ? $e->status : 503);
}
