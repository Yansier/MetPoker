<?php

declare(strict_types=1);

namespace MetPoker\Http;

use MetPoker\Application\ApplicationError;

final readonly class RoomRoute
{
    private const ROOM = '/api/v1/rooms/([^/]+)';
    private const VERSION = ['expected_version' => 'version'];
    private const CONFIG = [
        'password' => 'room_password', 'max_seats' => 'seats', 'small_blind' => 'chips', 'big_blind' => 'chips',
        'min_buy_in' => 'chips', 'default_buy_in' => 'chips', 'max_buy_in' => 'chips', 'action_seconds' => 'duration',
        'action_observation_ms' => 'observation', 'settlement_display_ms' => 'display',
        'allow_spectators' => 'bool', 'auto_next_hand' => 'bool', 'pause_next_hand' => 'bool',
        'disconnect_seconds' => 'duration', 'empty_seconds' => 'duration', 'spectator_seconds' => 'duration',
    ];

    private function __construct(public string $type, public ?string $id, public int $status, public bool $admin,
        private array $required, private array $optional, private array $pathFields)
    {
    }

    public static function match(string $method, string $path): ?self
    {
        $table = [
            ['POST', '/api/v1/rooms', 'room.create', 201, ['type' => 'tag'], self::CONFIG],
            ['GET', self::ROOM, 'room.summary', 200],
            ['GET', self::ROOM . '/hands/([^/]+)/presentation', 'room.hand.presentation', 200, [], [], 'hand_id'],
            ['PATCH', self::ROOM, 'room.config', 200, [], self::CONFIG + self::VERSION],
            ['POST', self::ROOM . '/join', 'room.join', 200, [], ['password' => 'room_password', 'spectator' => 'bool']],
            ['POST', self::ROOM . '/seats/([0-9]{1,2})/requests', 'room.seat', 200, [], ['amount' => 'chips', 'replace_bot' => 'bool'] + self::VERSION, 'seat_no'],
            ['GET', self::ROOM . '/seat-requests/([^/]+)', 'room.seat.receipt', 200, [], [], 'admission_request_id'],
            ['DELETE', self::ROOM . '/seats/([0-9]{1,2})', 'room.leave', 200, [], self::VERSION, 'seat_no'],
            ['POST', self::ROOM . '/bots', 'room.bot.add', 200, ['player_id' => 'id', 'seat_no' => 'seat'], ['amount' => 'chips'] + self::VERSION],
            ['GET', self::ROOM . '/bots', 'room.bot.directory', 200],
            ['DELETE', self::ROOM . '/bots/([^/]+)', 'room.bot.remove', 200, [], self::VERSION, 'player_id'],
            ['POST', self::ROOM . '/buy-ins', 'room.buy_in', 200, ['amount' => 'chips'],
                ['seat_no' => 'seat', 'kind' => 'tag', 'expected_room_version' => 'version', 'expected_seat_generation' => 'generation'] + self::VERSION],
            ['POST', self::ROOM . '/pause', 'room.pause', 200, [], ['reason' => 'reason'] + self::VERSION],
            ['POST', self::ROOM . '/resume', 'room.resume', 200, [], self::VERSION],
            ['POST', self::ROOM . '/ready', 'room.ready', 200, ['ready' => 'bool'], self::VERSION],
            ['POST', self::ROOM . '/close', 'room.close', 200, [], self::VERSION],
            ['POST', self::ROOM . '/ws-tickets', 'room.ws_ticket', 201],
            ['GET', '/api/v1/admin/rooms', 'room.admin.list', 200, [], [], null, true],
            ['POST', '/api/v1/admin/rooms/([^/]+)/close', 'room.close', 200, [], ['reason' => 'reason'] + self::VERSION, null, true],
        ];
        foreach ($table as $entry) {
            if ($entry[0] !== $method || preg_match('~^' . $entry[1] . '$~D', $path, $matches) !== 1) {
                continue;
            }
            $field = $entry[6] ?? null;
            $pathFields = match ($field) {
                'seat_no' => ['seat_no' => self::value('seat', (int) $matches[2])],
                'player_id' => ['player_id' => Input::pathId($matches[2])],
                'admission_request_id' => ['request_id' => Input::pathId($matches[2])],
                'hand_id' => ['hand_id' => Input::pathId($matches[2])],
                default => [],
            };
            return new self($entry[2], isset($matches[1]) ? Input::pathId($matches[1]) : null,
                $entry[3], $entry[7] ?? false, $entry[4] ?? [], $entry[5] ?? [], $pathFields);
        }
        return null;
    }

    public function fields(array $body): array
    {
        $payload = self::normalize($body, $this->required, $this->optional) + $this->pathFields;
        if (isset($payload['expected_room_version'])) {
            if (isset($payload['expected_version']) && $payload['expected_version'] !== $payload['expected_room_version']) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            $payload['expected_version'] = $payload['expected_room_version'];
            unset($payload['expected_room_version']);
        }
        return $payload;
    }

    public static function normalize(array $input, array $required, array $optional): array
    {
        Input::fields($input, array_keys($required), array_keys($optional));
        $values = [];
        foreach ($input as $name => $value) {
            $values[$name] = self::value($required[$name] ?? $optional[$name], $value);
        }
        return $values;
    }

    private static function value(string $type, mixed $value): mixed
    {
        return match ($type) {
            'id' => Input::text($value, 128),
            'tag' => Input::text($value, 24),
            'reason' => Input::text($value, 200),
            'room_password' => $value === null ? null : Input::loginString($value, 72),
            'seat' => Input::integer($value, 1, 9),
            'seats' => Input::integer($value, 2, 9),
            'chips' => Input::integer($value, 1, 1_000_000_000_000),
            'target' => Input::integer($value, 0, 1_000_000_000_000),
            'version' => Input::integer($value, 1, 1_000_000_000),
            'generation' => Input::integer($value, 1, 1_000_000_000_000),
            'duration' => Input::integer($value, 1, 86_400),
            'observation' => Input::integer($value, 0, 2_000),
            'display' => Input::integer($value, 0, 8_000),
            'bool' => Input::bool($value),
        };
    }
}
