<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Domain\Poker\Chip\ChipAmount;

/** The persisted room configuration has no authentication credentials. */
final class RoomConfig
{
    public const IMMEDIATE = ['allow_spectators'];
    public const BOUNDARY = ['auto_next_hand', 'pause_next_hand', 'action_observation_ms', 'settlement_display_ms'];

    private const DEFAULTS = [
        'max_seats' => 6,
        'small_blind' => 50,
        'big_blind' => 100,
        'min_buy_in' => 2_000,
        'default_buy_in' => 10_000,
        'max_buy_in' => 10_000,
        'action_seconds' => 30,
        'action_observation_ms' => 1_000,
        'settlement_display_ms' => 4_000,
        'allow_spectators' => true,
        'auto_next_hand' => true,
        'pause_next_hand' => false,
        'disconnect_seconds' => 120,
        'empty_seconds' => 1_800,
        'spectator_seconds' => 900,
    ];

    public static function stored(string $json): array
    {
        $fields = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        return array_replace(self::DEFAULTS, array_intersect_key($fields, self::DEFAULTS));
    }

    public static function keys(): array
    {
        return array_keys(self::DEFAULTS);
    }

    public static function merge(array $current, array $changes): array
    {
        $options = $changes + $current + self::DEFAULTS;
        $big = self::integer($options['big_blind'], 2, intdiv(ChipAmount::MAXIMUM, 100));
        if (array_key_exists('big_blind', $changes) && $big !== ($current['big_blind'] ?? self::DEFAULTS['big_blind'])) {
            $options['small_blind'] = $changes['small_blind'] ?? intdiv($big, 2);
            $options['min_buy_in'] = $changes['min_buy_in'] ?? 20 * $big;
            $options['default_buy_in'] = $changes['default_buy_in'] ?? 100 * $big;
            $options['max_buy_in'] = $changes['max_buy_in'] ?? 100 * $big;
        }

        $minimum = self::integer($options['min_buy_in'], 20 * $big, 100 * $big);
        $maximum = self::integer($options['max_buy_in'], $minimum, 100 * $big);
        self::integer($options['default_buy_in'], $minimum, $maximum);
        self::integer($options['small_blind'], 1, $big - 1);
        self::integer($options['max_seats'], 2, 9);
        self::integer($options['action_seconds'], 1, 300);
        self::integer($options['action_observation_ms'], 0, 2_000);
        self::integer($options['settlement_display_ms'], 0, 8_000);
        self::integer($options['disconnect_seconds'], 1, 3_600);
        self::integer($options['empty_seconds'], 1, 86_400);
        self::integer($options['spectator_seconds'], 1, 86_400);
        foreach (['allow_spectators', 'auto_next_hand', 'pause_next_hand'] as $field) {
            if (!is_bool($options[$field])) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
        }
        return array_replace(self::DEFAULTS, array_intersect_key($options, self::DEFAULTS));
    }

    public static function integer(mixed $value, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $value;
    }

    public static function encode(array $options): string
    {
        return json_encode((object) $options, JSON_THROW_ON_ERROR);
    }
}
