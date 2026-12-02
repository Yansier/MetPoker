<?php

declare(strict_types=1);

namespace MetPoker\Application\Admin;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Profile\BotStrategyParameters;
use MetPoker\Domain\Bot\Profile\BotTemplateCatalog;

final class BotAdminService
{
    private const PARAMETER_KEYS = [
        'entry_threshold', 'call_threshold', 'aggression', 'raise_tendency', 'fold_pressure',
        'value_bet', 'bluff', 'semi_bluff', 'pot_fraction',
    ];

    public function __construct(
        private readonly Store $store,
        private readonly FundsService $funds,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Ids $ids,
    ) {
    }

    public function list(int $limit = 25, int $offset = 0): array
    {
        return array_map(
            $this->projection(...),
            $this->store->all(self::query() . ' ORDER BY p.id LIMIT ? OFFSET ?', [max(1, min(100, $limit)), max(0, $offset)]),
        );
    }

    public function create(array $data, string $actor, ?string $request = null): array
    {
        $this->fields($data, ['display_name', 'avatar', 'personality', 'difficulty', 'parameters', 'enabled']);
        $profile = $this->evaluateProfile($data);
        $name = $this->display($data['display_name'] ?? null, 32);
        $avatar = $this->display($data['avatar'] ?? 'Bot', 16);
        $enabled = $this->flag($data['enabled'] ?? true);
        return $this->store->write(function () use ($profile, $name, $avatar, $enabled, $actor, $request): array {
            return $this->insert($profile, $name, $avatar, $enabled, null, 'account', $actor, $request);
        });
    }

    public function update(string $id, array $data, string $actor, ?string $request = null): array
    {
        $this->fields($data, ['display_name', 'avatar', 'personality', 'difficulty', 'parameters', 'enabled', 'expected_version']);
        $expected = $data['expected_version'] ?? null;
        if (!is_int($expected) || $expected < 1 || count($data) < 2) {
            throw new ApplicationError('VALIDATION_ERROR');
        }

        return $this->store->write(function () use ($id, $data, $actor, $request, $expected): array {
            $row = $this->find($id);
            $head = $row['pending_version'] ?? $row['version'];
            if ($head !== $expected || $head >= 1_000_000_000) {
                throw new ApplicationError('VERSION_CONFLICT', 409, ['current_version' => $head]);
            }
            $base = $this->decode($row['pending_profile_json'] ?? $row['profile_json']);
            $merged = $data + $base;
            if (isset($data['personality']) && $data['personality'] !== $base['personality'] && !array_key_exists('parameters', $data)) {
                unset($merged['parameters']);
            }
            $profile = $this->evaluateProfile($merged);
            $enabled = $this->flag($data['enabled'] ?? (bool) ($row['pending_enabled'] ?? $row['enabled']));
            $now = $this->clock->now();
            $activeHand = $this->hasStartedHand($id);
            if ($activeHand) {
                $this->store->execute(
                    'UPDATE bot_profiles SET pending_version=?,pending_profile_json=?,pending_enabled=?,updated_at=? WHERE player_id=?',
                    [$head + 1, $this->encode($profile), (int) $enabled, $now, $id],
                );
            } else {
                $this->store->execute(
                    'UPDATE bot_profiles SET version=?,profile_json=?,enabled=?,pending_version=NULL,pending_profile_json=NULL,pending_enabled=NULL,updated_at=? WHERE player_id=?',
                    [$head + 1, $this->encode($profile), (int) $enabled, $now, $id],
                );
            }
            $name = array_key_exists('display_name', $data) ? $this->display($data['display_name'], 32) : $row['display_name'];
            $avatar = array_key_exists('avatar', $data) ? $this->display($data['avatar'], 16) : $row['avatar'];
            $this->store->execute('UPDATE players SET display_name=?,avatar=?,enabled=?,updated_at=? WHERE id=?', [
                $name, $avatar, $activeHand ? $row['enabled'] : (int) $enabled, $now, $id,
            ]);
            $this->audit->record('account', $actor, 'bot.updated', 'player', $id, [
                'previous_version' => $head, 'version' => $head + 1, 'pending' => $activeHand,
            ], $request);
            return $this->projection($this->find($id));
        });
    }

    /** @return array{player_id:string,version:int,enabled:bool,profile:array} */
    public function snapshot(string $playerId): array
    {
        $row = $this->find($playerId);
        return [
            'player_id' => $playerId, 'version' => $row['version'], 'enabled' => (bool) $row['enabled'],
            'profile' => $this->decode($row['profile_json']),
        ];
    }

    /** Trusted hand boundary only. */
    public function activatePending(string $id): array
    {
        return $this->store->write(function () use ($id): array {
            $row = $this->find($id);
            if ($row['pending_version'] === null) {
                return $this->snapshot($id);
            }
            if ($this->hasStartedHand($id)) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            $this->store->execute(
                'UPDATE bot_profiles SET version=pending_version,profile_json=pending_profile_json,enabled=pending_enabled,
                  pending_version=NULL,pending_profile_json=NULL,pending_enabled=NULL,updated_at=? WHERE player_id=?',
                [$this->clock->now(), $id],
            );
            $this->store->execute('UPDATE players SET enabled=?,updated_at=? WHERE id=?', [
                $row['pending_enabled'], $this->clock->now(), $id,
            ]);
            $this->audit->record('system', null, 'bot.configuration_activated', 'player', $id, ['version' => $row['pending_version']]);
            return $this->snapshot($id);
        });
    }

    /** Physical templates are keyed by slot and applied once. A later invocation cannot alter an existing template. */
    public function initializeTemplates(array $privateMapping): array
    {
        $mapping = [];
        foreach ($privateMapping as $slot => $personality) {
            $value = is_string($personality) ? BotPersonality::tryFrom($personality) : null;
            $mapping[$slot] = $value ?? throw new ApplicationError('VALIDATION_ERROR');
        }
        try {
            $profiles = BotTemplateCatalog::profiles($mapping);
        } catch (\InvalidArgumentException) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $this->store->write(function () use ($profiles): array {
            $templates = BotTemplateCatalog::displayTemplates();
            $created = 0;
            foreach ($profiles as $slot => $profile) {
                if ($this->store->one('SELECT player_id FROM bot_profiles WHERE template_slot=?', [$slot]) !== null) {
                    continue;
                }
                $template = $templates[$slot];
                $this->insert($profile, $template['name'], $template['avatar'], true, $slot, 'cli', null, null);
                ++$created;
            }
            return ['created' => $created, 'existing' => count($profiles) - $created];
        });
    }

    private function insert(
        BotProfile $profile, string $name, string $avatar, bool $enabled, ?string $slot, string $actorKind, ?string $actor, ?string $request,
    ): array {
        $id = $this->ids->newId('bot');
        $now = $this->clock->now();
        $this->store->execute(
            "INSERT INTO players (id,kind,account_id,display_name,avatar,enabled,created_at,updated_at)
             VALUES (?,'bot',NULL,?,?,?,?,?)",
            [$id, $name, $avatar, (int) $enabled, $now, $now],
        );
        $this->store->execute(
            'INSERT INTO bot_profiles (player_id,version,profile_json,enabled,template_slot,updated_at) VALUES (?,1,?,?,?,?)',
            [$id, $this->encode($profile), (int) $enabled, $slot, $now],
        );
        $setting = $this->store->one("SELECT value_json FROM system_settings WHERE key='initial_chips'")
            ?? throw new \LogicException('Initial grant configuration missing.');
        $this->funds->initialGrant($id, json_decode($setting['value_json'], true, 8, JSON_THROW_ON_ERROR), $now, $actorKind, $actor);
        $this->audit->record($actorKind, $actor, 'bot.created', 'player', $id, [], $request);
        return $this->projection($this->find($id));
    }

    private function evaluateProfile(array $data): BotProfile
    {
        $personality = is_string($data['personality'] ?? null) ? BotPersonality::tryFrom($data['personality']) : null;
        $difficulty = is_string($data['difficulty'] ?? null) ? BotDifficulty::tryFrom($data['difficulty']) : null;
        if ($personality === null || $difficulty === null) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        if (!array_key_exists('parameters', $data)) {
            return BotProfile::defaults($personality, $difficulty);
        }
        $parameters = $data['parameters'];
        if (!is_array($parameters) || array_diff(array_keys($parameters), self::PARAMETER_KEYS) !== []
            || count($parameters) !== count(self::PARAMETER_KEYS)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $values = [];
        foreach (self::PARAMETER_KEYS as $key) {
            if (!is_int($parameters[$key]) && !is_float($parameters[$key])) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            $values[] = (float) $parameters[$key];
        }
        try {
            return new BotProfile($personality, $difficulty, new BotStrategyParameters(...$values));
        } catch (\InvalidArgumentException) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }

    private function encode(BotProfile $profile): string
    {
        return json_encode([
            'personality' => $profile->personality->value, 'difficulty' => $profile->difficulty->value,
            'parameters' => array_combine(self::PARAMETER_KEYS, array_values(get_object_vars($profile->parameters))),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function decode(string $json): array
    {
        return json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    }

    private function hasStartedHand(string $id): bool
    {
        return $this->store->one(
            "SELECT 1 FROM room_seats s JOIN rooms r ON r.id=s.room_id
             WHERE s.player_id=? AND s.status IN ('occupied','pending_leave')
               AND ((r.type='practice' AND r.status='active') OR EXISTS (
                   SELECT 1 FROM hands h WHERE h.room_id=r.id AND h.status='STARTED'
               )) LIMIT 1",
            [$id],
        ) !== null;
    }

    private static function query(): string
    {
        return 'SELECT p.id,p.display_name,p.avatar,b.version,b.profile_json,b.enabled,b.pending_version,b.pending_profile_json,
                       b.pending_enabled,b.updated_at FROM bot_profiles b JOIN players p ON p.id=b.player_id';
    }

    private function find(string $id): array
    {
        return $this->store->one(self::query() . ' WHERE p.id=?', [$id])
            ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    private function projection(array $row): array
    {
        return [
            'player_id' => $row['id'], 'display_name' => $row['display_name'], 'avatar' => $row['avatar'],
            'version' => $row['version'], 'enabled' => (bool) $row['enabled'], 'profile' => $this->decode($row['profile_json']),
            'pending' => $row['pending_version'] === null ? null : [
                'version' => $row['pending_version'], 'profile' => $this->decode($row['pending_profile_json']),
                'enabled' => (bool) $row['pending_enabled'],
            ],
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $row['updated_at']),
        ];
    }

    private function fields(array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }

    private function display(mixed $text, int $limit): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\p{C}]/u', $text) !== 0
            || trim($text) === '' || mb_strlen($text) > $limit) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return trim($text);
    }

    private function flag(mixed $enabled): bool
    {
        return is_bool($enabled) ? $enabled : throw new ApplicationError('VALIDATION_ERROR');
    }
}
