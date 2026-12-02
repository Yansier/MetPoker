<?php

declare(strict_types=1);

use MetPoker\Infrastructure\Realtime\ServerRuntime;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || getenv('METPOKER_ENV') !== 'testing' || getenv('METPOKER_TEST_LOOPBACK') !== '1') {
    exit(2);
}
$mode = getenv('METPOKER_TEST_FAULT_WINDOW');
$marker = getenv('METPOKER_TEST_FAULT_MARKER');
if (!in_array($mode, ['before_start', 'after_start', 'after_settlement', 'after_return'], true)
    || $marker === false || basename($marker) !== 'fault-marker.json' || !is_dir(dirname($marker))) {
    exit(2);
}

$hold = static function (string $room, array $data = []) use ($mode, $marker): never {
    $value = json_encode(['phase' => $mode, 'pid' => getmypid(), 'room_id' => $room, ...$data], JSON_THROW_ON_ERROR);
    if (file_put_contents($marker, $value, LOCK_EX) !== strlen($value)) {
        exit(3);
    }
    // The controlling PHPUnit process kills this process while it holds the exact window.
    $deadline = hrtime(true) + 20_000_000_000;
    while (hrtime(true) < $deadline) {
        usleep(20_000);
    }
    exit(4);
};

ServerRuntime::run(
    static function (string $step, string $kind, ?string $room, array $receipt) use ($mode, $hold): void {
        if ($room === null) {
            return;
        }
        $matches = match ($mode) {
            'before_start' => $step === 'before_write' && $kind === 'hand.start',
            'after_start' => $step === 'after_commit' && $kind === 'hand.start',
            'after_settlement' => $step === 'after_commit' && $kind === 'game.action' && ($receipt['settled'] ?? false),
            default => false,
        };
        if ($matches) {
            $hold($room, ['hand_id' => $receipt['hand_id'] ?? null, 'version' => $receipt['state_version'] ?? null]);
        }
    },
    $mode === 'after_return' ? static function (string $room, string $player) use ($hold): void {
        $hold($room, ['player_id' => $player]);
    } : null,
);
