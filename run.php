<?php
declare(strict_types=1);
require __DIR__.'/exchange.php';

try {
    $path = $argv[1] ?? '';
    $cmd = $argv[2] ?? '';
    if (!$path || !$cmd) {
        throw new InvalidArgumentException('Usage: php run.php DATABASE seed|status|request|approve|withdraw|expire [arguments]');
    }
    $db = registrar($path);
    $result = match ($cmd) {
        'seed' => seed($db),
        'status' => inspectExchange($db),
        'request' => ['request' => requestSwap($db,$argv[3] ?? '',$argv[4] ?? '',(int)($argv[5] ?? 3600))],
        'approve','withdraw','expire' => ['status' => transition($db,(int)($argv[3] ?? 0),$cmd,$argv[4] ?? null)],
        default => throw new InvalidArgumentException("Unknown command $cmd"),
    };
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,$error->getMessage().PHP_EOL);
    exit(1);
}
