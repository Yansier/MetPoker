<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Store;

/** Small shared queries and projections used by the identity use cases. */
final class IdentityRows
{
    public const IDLE = 86_400;
    public const RECENT = 900;
    public const TOUCH_INTERVAL = 60;
    public const ACCOUNT_SELECT = 'SELECT a.id AS account_id,a.username,a.password_hash,a.role,a.status,a.must_change_password,'
        . 'a.auth_generation,a.created_at,a.updated_at,p.id AS player_id,p.display_name,p.avatar '
        . "FROM accounts a JOIN players p ON p.account_id = a.id AND p.kind = 'human'";

    public static function liveSession(Store $store, string $by, string $value, int $now): ?array
    {
        $column = match ($by) {
            'id' => 's.id',
            'token' => 's.token_hash',
            default => throw new \LogicException('Unsupported session lookup.'),
        };
        return $store->one(
            "SELECT s.id AS session_id,s.kind,s.csrf_hash,s.issued_at,s.last_seen_at,s.expires_at,s.reauthenticated_at,
                s.reset_authorization_id,a.id AS account_id,a.username,a.password_hash,a.role,a.status,
                a.must_change_password,a.auth_generation,p.id AS player_id,p.display_name,p.avatar
             FROM sessions s
             JOIN accounts a ON a.id = s.account_id AND a.auth_generation = s.auth_generation
             JOIN players p ON p.account_id = a.id AND p.kind = 'human'
             LEFT JOIN reset_authorizations ra ON ra.id = s.reset_authorization_id
             WHERE {$column} = ? AND s.revoked_at IS NULL AND s.expires_at > ? AND s.last_seen_at > ?
                AND a.status = 'active'
                AND ((s.kind = 'P' AND a.must_change_password = 0)
                    OR (s.kind = 'U' AND a.must_change_password = 1 AND ra.revoked_at IS NULL
                        AND ra.consumed_at IS NULL AND ra.expires_at > ?))",
            [$value, $now, $now - self::IDLE, $now],
        );
    }

    public static function requireSession(Store $store, Principal $principal, int $now, bool $allowRestricted = false): array
    {
        if ($principal->kind !== 'authenticated' && $principal->kind !== 'restricted') {
            throw new ApplicationError('AUTH_REQUIRED', 401);
        }
        $row = self::liveSession($store, 'id', $principal->sessionId, $now);
        if ($row === null || $row['account_id'] !== $principal->accountId
            || self::sessionKind($row) !== $principal->kind) {
            throw new ApplicationError('AUTH_REQUIRED', 401);
        }
        if (!$allowRestricted && $row['kind'] === 'U') {
            throw new ApplicationError('PASSWORD_CHANGE_REQUIRED', 403);
        }
        return $row;
    }

    public static function requireAdmin(Store $store, Principal $principal, int $now): string
    {
        $row = self::requireSession($store, $principal, $now);
        if ($row['role'] !== 'admin') {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if ($row['reauthenticated_at'] === null || $row['reauthenticated_at'] <= $now - self::RECENT) {
            throw new ApplicationError('REAUTHENTICATION_REQUIRED', 403);
        }
        return $row['account_id'];
    }

    public static function revokeAccountSessions(Store $store, string $accountId, int $now): void
    {
        $store->execute('UPDATE sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL', [$now, $accountId]);
        $store->execute('UPDATE reset_authorizations SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL', [$now, $accountId]);
        $store->execute('UPDATE reset_credentials SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL', [$now, $accountId]);
    }

    public static function account(array $row, bool $restricted = false): array
    {
        $result = [
            'account_id' => $row['account_id'],
            'username' => $row['username'],
            'must_change_password' => (bool) $row['must_change_password'],
        ];
        if ($restricted) {
            return $result;
        }
        return [...$result, 'role' => $row['role'], 'status' => $row['status'], 'player_id' => $row['player_id']];
    }

    public static function sessionKind(array $row): string
    {
        return $row['kind'] === 'U' ? 'restricted' : 'authenticated';
    }

    public static function setting(Store $store, string $key, mixed $default): mixed
    {
        $row = $store->one('SELECT value_json FROM system_settings WHERE key = ?', [$key]);
        return $row === null ? $default : json_decode($row['value_json'], true, 512, JSON_THROW_ON_ERROR);
    }
}
