<?php

declare(strict_types=1);

namespace MetPoker\Application\Admin;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Store;
use MetPoker\Application\Realtime\RoomConfig;
use MetPoker\Domain\Poker\Chip\ChipAmount;

/** Explicit administrative summaries, independent of the live hand and its private state. */
final class AdminReadService
{
    public function __construct(private readonly Store $store)
    {
    }

    public function overview(): array
    {
        $row = $this->store->one("SELECT
            (SELECT COUNT(*) FROM accounts) AS accounts,
            (SELECT COUNT(*) FROM accounts WHERE status='active') AS active_accounts,
            (SELECT COUNT(*) FROM accounts WHERE status='disabled') AS disabled_accounts,
            (SELECT COUNT(*) FROM bot_profiles) AS bots,
            (SELECT COUNT(*) FROM bot_profiles WHERE enabled=1) AS enabled_bots,
            (SELECT COUNT(*) FROM rooms WHERE type='normal' AND status NOT IN ('closed','quarantined')) AS normal_rooms,
            (SELECT COUNT(*) FROM rooms WHERE type='practice' AND status NOT IN ('closed','quarantined')) AS practice_rooms,
            (SELECT COALESCE(SUM(balance),0) FROM wallets) AS wallet_balance,
            (SELECT COALESCE(SUM(balance),0) FROM table_escrows) AS escrow_balance")
            ?? throw new \LogicException('Expected an administrative aggregate.');
        return [...$row, 'total_assets' => ChipAmount::add($row['wallet_balance'], $row['escrow_balance'])];
    }

    public function room(string $id): array
    {
        $row = $this->store->one(
            "SELECT r.id AS room_id,r.code,r.type,r.status,r.version AS state_version,r.config_json,r.closing_requested,
                r.password_hash IS NOT NULL AS has_password,
                COALESCE(p.id,g.id) AS owner_player_id,COALESCE(p.display_name,g.display_name) AS owner_name,
                (SELECT COUNT(*) FROM room_seats s WHERE s.room_id=r.id AND s.status IN ('occupied','pending_leave')) AS occupied_seats,
                CASE WHEN r.type='normal' THEN (SELECT COALESCE(SUM(balance),0) FROM table_escrows WHERE room_id=r.id) END AS escrow_balance
             FROM rooms r LEFT JOIN players p ON p.account_id=r.owner_account_id
             LEFT JOIN guest_players g ON g.guest_session_id=r.owner_guest_session_id
             WHERE r.id=?",
            [$id],
        ) ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        $capacity = RoomConfig::stored($row['config_json'])['max_seats'];
        $closing = (bool) $row['closing_requested'];
        unset($row['config_json'], $row['closing_requested']);
        return [...$row, 'max_seats' => $capacity, 'closing' => $closing, 'has_password' => (bool) $row['has_password']];
    }
}
