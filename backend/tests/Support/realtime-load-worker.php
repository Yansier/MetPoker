<?php

declare(strict_types=1);

use MetPoker\Infrastructure\Realtime\ServerRuntime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$path = getenv('METPOKER_LOAD_METRICS');
if (PHP_SAPI !== 'cli' || !is_string($path) || basename($path) !== 'metrics.jsonl') {
    exit(2);
}

$samples = [];
$commits = [];
$authority = [];
$sockets = [];
$flush = static function () use (&$samples, &$commits, &$authority, &$sockets, $path): void {
    if ($samples === [] && $commits === []) {
        return;
    }
    file_put_contents($path, json_encode([
        'time' => intdiv(hrtime(true), 1_000_000), 'lag_ms' => $samples, 'authority' => $authority,
        'sockets' => $sockets, 'action_commits' => $commits, 'memory_bytes' => memory_get_peak_usage(true),
    ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    $samples = [];
    $commits = [];
};
register_shutdown_function($flush);
ServerRuntime::run(observer: static function (string $step, string $kind) use (&$commits): void {
    if ($step === 'after_commit' && $kind === 'game.action') {
        $commits[] = intdiv(hrtime(true), 1_000_000);
    }
}, pulse: static function (int $lag, array $authorityMetrics, array $socketMetrics) use (&$samples, &$authority, &$sockets, $flush): void {
    $samples[] = $lag;
    $authority = $authorityMetrics;
    $sockets = $socketMetrics;
    if (count($samples) >= 40) {
        $flush();
    }
}, testFailure: static function (Throwable $error): void {
    fwrite(STDERR, 'LOAD_TEST_FAILURE ' . $error::class . ' ' . basename($error->getFile()) . ':' . $error->getLine()
        . ($error instanceof \MetPoker\Application\ApplicationError ? ' ' . $error->errorCode : '')
        . ($error instanceof \PDOException || $error instanceof \MetPoker\Domain\Poker\Exception\InvariantViolation
            ? ' ' . $error->getMessage() : '') . PHP_EOL);
});
