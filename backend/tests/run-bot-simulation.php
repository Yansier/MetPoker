<?php

declare(strict_types=1);

use MetPoker\Tests\BotSimulation\BotSimulation;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

$options = ['hands' => 1_000, 'seed' => 20_261_201];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help') {
        fwrite(STDOUT, "Usage: composer bots:simulate -- [--hands=1000] [--seed=20261201]\n");
        exit(0);
    }
    if (preg_match('/^--(hands|seed)=([0-9]{1,10})$/D', $argument, $parts) !== 1) {
        fwrite(STDERR, "Expected --hands=<positive integer> or --seed=<nonnegative integer>.\n");
        exit(2);
    }
    $options[$parts[1]] = (int) $parts[2];
}

try {
    $started = hrtime(true);
    $simulation = new BotSimulation();
    $hands = $simulation->play($options['hands'], $options['seed']);
    $matched = $simulation->comparePersonalities($options['seed']);
    $benchmarks = $simulation->benchmark($options['seed']);
    $coverage = $hands['outcomes'];
    $missing = [];
    if ($options['hands'] >= 1_000) {
        foreach (['short_stack_hands', 'mixed_personality_hands', 'ordinary_showdown_hands', 'uncontested_hands',
            'all_in_hands', 'auto_runout_hands', 'multi_side_pot_hands', 'tied_pot_hands'] as $key) {
            if ($coverage[$key] === 0) {
                $missing[] = $key;
            }
        }
        foreach ($hands['by_combination'] as $profile => $stats) {
            if ($stats['decisions'] === 0) {
                $missing[] = $profile;
            }
        }
    }
    $failedObservations = array_keys(array_filter($matched['observations'], static fn (bool $pass): bool => !$pass));
    $platform = [
        'os' => PHP_OS_FAMILY,
        'architecture' => php_uname('m'),
        'php' => PHP_VERSION,
        'processor' => getenv('PROCESSOR_IDENTIFIER') ?: null,
    ];
    $report = [
        'runtime' => $platform,
        'total_seconds' => (hrtime(true) - $started) / 1_000_000_000,
        'hands' => $hands,
        'matched_personalities' => $matched,
        'benchmarks' => $benchmarks,
        'missing_coverage' => $missing,
        'failed_personality_observations' => $failedObservations,
    ];
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    exit($missing === [] && $failedObservations === [] ? 0 : 1);
} catch (Throwable $error) {
    // Use the seed and in-memory synthetic hand number for replay. Avoid emitting exception
    // details from a strategy implementation, as they may include the private decision input.
    $detail = $error instanceof LogicException
        && preg_match('/^[a-z_]+ in (simulation|matched|heads_up|six_player|nine_player)[a-z0-9_-]* \(count \d+\)\.$/D', $error->getMessage()) === 1
        ? ' ' . $error->getMessage()
        : '';
    fwrite(STDERR, sprintf("Bot simulation failed (%s, seed %d).%s\n", $error::class, $options['seed'], $detail));
    exit(1);
}
