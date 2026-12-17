<?php

declare(strict_types=1);

namespace MetPoker\Http;

use MetPoker\Application\ApplicationError;

final readonly class Route
{
    private const ID = '([^/]+)';

    /** Paths are relative to /api/v1. A literal route is always checked before a parameterized path. */
    private const TABLE = [
        ['GET', '/auth/csrf', 'csrf', 'bootstrap'],
        ['POST', '/auth/login', 'login', 'preauth', 200, true, ['username' => 'login_name', 'password' => 'login_password']],
        ['POST', '/auth/logout', 'logout', 'account', 200, true],
        ['POST', '/auth/reset-session', 'reset_session', 'preauth', 200, true, ['reset_credential' => 'credential']],
        ['POST', '/auth/change-password', 'change_password', 'account', 200, true, ['new_password' => 'new_password'], ['current_password' => 'password']],
        ['POST', '/auth/reauthenticate', 'reauthenticate', 'player', 200, true, ['password' => 'password']],
        ['GET', '/auth/me', 'auth_me', 'account'],
        ['GET', '/auth/sessions', 'sessions', 'player'],
        ['DELETE', '/auth/sessions/' . self::ID, 'revoke_session', 'player'],
        ['POST', '/guest-sessions', 'create_guest', 'preauth', 201, true, ['display_name' => 'display_name']],
        ['GET', '/guest-sessions/me', 'guest_me', 'guest'],
        ['DELETE', '/guest-sessions/me', 'guest_logout', 'guest'],
        ['POST', '/registrations', 'register', 'preauth', 201, false, ['username' => 'username', 'display_name' => 'display_name', 'password' => 'new_password'], ['invitation_code' => 'credential']],
        ['GET', '/players/me', 'player_me', 'player'],
        ['PATCH', '/players/me', 'update_player_me', 'player', 200, false, ['display_name' => 'display_name']],
        ['GET', '/players/' . self::ID . '/public-profile', 'public_player', 'player'],
        ['GET', '/wallet/me/transactions', 'wallet_ledger', 'player'],
        ['GET', '/hands', 'hand_list', 'player'],
        ['GET', '/hands/' . self::ID, 'hand_detail', 'player'],
        ['GET', '/admin/overview', 'admin_overview', 'admin'],
        ['GET', '/admin/rooms/' . self::ID, 'admin_room', 'admin'],
        ['GET', '/admin/players/' . self::ID . '/wallet', 'admin_wallet', 'admin'],
        ['GET', '/admin/accounts', 'admin_accounts', 'admin'],
        ['POST', '/admin/accounts', 'create_account', 'admin', 201, true,
            ['username' => 'username', 'display_name' => 'display_name', 'role' => 'role']],
        ['PATCH', '/admin/accounts/' . self::ID . '/status', 'account_status', 'admin', 200, false,
            ['status' => 'status', 'reason' => 'reason']],
        ['POST', '/admin/accounts/' . self::ID . '/password-reset', 'account_reset', 'admin', 200, true, ['reason' => 'reason']],
        ['GET', '/admin/invitations', 'invitations', 'admin'],
        ['POST', '/admin/invitations', 'create_invitation', 'admin', 201, true],
        ['DELETE', '/admin/invitations/' . self::ID, 'revoke_invitation', 'admin'],
        ['GET', '/admin/bots', 'bots', 'admin'],
        ['POST', '/admin/bots', 'create_bot', 'admin', 201, false,
            ['display_name' => 'display_name', 'personality' => 'tag', 'difficulty' => 'tag'],
            ['avatar' => 'avatar', 'parameters' => 'parameters', 'enabled' => 'bool']],
        ['PATCH', '/admin/bots/' . self::ID, 'update_bot', 'admin', 200, false, ['expected_version' => 'version'],
            ['display_name' => 'display_name', 'personality' => 'tag', 'difficulty' => 'tag',
                'avatar' => 'avatar', 'parameters' => 'parameters', 'enabled' => 'bool']],
        ['POST', '/admin/wallet-adjustments', 'wallet_adjustment', 'admin', 201, false,
            ['player_id' => 'player_id', 'amount' => 'signed_chips', 'reason' => 'reason']],
        ['GET', '/admin/ledger-transactions', 'admin_ledger', 'admin'],
        ['GET', '/admin/player-stats', 'admin_statistics', 'admin'],
        ['GET', '/admin/settings', 'settings', 'admin'],
        ['PATCH', '/admin/settings', 'update_settings', 'admin', 200, false, [],
            ['registration_open' => 'bool', 'guests_enabled' => 'bool', 'initial_chips' => 'chips']],
        ['GET', '/admin/audit-logs', 'audit_logs', 'admin'],
    ];

    /** @param array<string, string> $required @param array<string, string> $optional */
    private function __construct(
        public string $name,
        public string $scope,
        public ?string $resource,
        public int $successStatus,
        public bool $secretResponse,
        private array $required,
        private array $optional,
    ) {
    }

    public static function match(string $method, string $path): self
    {
        if (!str_starts_with($path, '/api/v1/')) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        $relative = substr($path, strlen('/api/v1'));
        foreach (self::TABLE as $row) {
            if ($row[0] === $method && preg_match('~^' . $row[1] . '$~D', $relative, $parts) === 1) {
                return new self(
                    $row[2],
                    $row[3],
                    isset($parts[1]) ? Input::pathId($parts[1]) : null,
                    $row[4] ?? 200,
                    $row[5] ?? false,
                    $row[6] ?? [],
                    $row[7] ?? [],
                );
            }
        }
        throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    /** @return array<string, mixed> */
    public function body(array $input): array
    {
        Input::fields($input, array_keys($this->required), array_keys($this->optional));
        $normalized = [];
        foreach ([...$this->required, ...$this->optional] as $field => $type) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            $normalized[$field] = match ($type) {
                'username' => strtolower(Input::text($value, 64)),
                'login_name' => strtolower(Input::loginString($value, 64)),
                'login_password' => Input::loginString($value, 1024),
                'display_name' => trim(Input::text($value, 128), ' '),
                'avatar', 'player_id' => Input::text($value, 128),
                'tag', 'role', 'status' => Input::text($value, 32),
                'reason' => trim(Input::text($value, 800), ' '),
                'credential' => Input::text($value, 256),
                'password' => Input::password($value),
                'new_password' => Input::password($value, isNew: true),
                'version' => Input::integer($value, 1, 1_000_000_000),
                'bool' => Input::bool($value),
                'chips' => Input::integer($value, 0, 1_000_000_000_000),
                'signed_chips' => Input::integer($value, -1_000_000_000_000, 1_000_000_000_000),
                'parameters' => Input::parameters($value),
            };
        }
        return $normalized;
    }

    /** @return array<string, mixed> */
    public function query(string $encoded): array
    {
        $query = Input::query($encoded);
        $names = match ($this->name) {
            'admin_accounts', 'invitations', 'hand_list' => ['limit', 'cursor'],
            'sessions', 'wallet_ledger', 'bots', 'audit_logs' => ['limit', 'offset'],
            'admin_ledger' => ['limit', 'offset', 'player_id', 'type', 'from', 'to'],
            'admin_statistics' => ['limit', 'offset', 'player_id'],
            default => [],
        };
        Input::fields($query, [], $names);
        foreach ($names as $name) {
            switch ($name) {
                case 'limit':
                    $query[$name] = Input::queryInteger($query, $name, 1, 100, 25);
                    break;
                case 'offset':
                    $query[$name] = Input::queryInteger($query, $name, 0, 100_000, 0);
                    break;
                case 'from':
                case 'to':
                    $query[$name] = Input::queryUtc($query[$name] ?? null);
                    break;
                default:
                    $query[$name] ??= null;
            }
        }
        if (($query['from'] ?? null) !== null && ($query['to'] ?? null) !== null && $query['from'] > $query['to']) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $query;
    }
}
