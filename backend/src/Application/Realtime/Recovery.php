<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Funds\HandSettlementService;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Exception\InvariantViolation;

final readonly class Recovery
{
    public function __construct(
        private Store $store,
        private HandSettlementService $settlement,
        private FundsService $funds,
        private Clock $clock,
        private Audit $audit,
        private ?\Closure $returned = null,
    ) {
    }

    /** Must run with the authority lock held, before the service starts accepting clients. */
    public function run(): array
    {
        $report = ['closed' => 0, 'voided' => 0, 'returned' => 0, 'quarantined' => []];
        foreach ($this->store->all("SELECT id,type,status FROM rooms WHERE status NOT IN('closed','quarantined') ORDER BY id") as $room) {
            $roomId = $room['id'];
            try {
                if ($room['type'] === 'normal') {
                    foreach ($this->store->all("SELECT id FROM hands WHERE room_id=? AND status='STARTED' ORDER BY id", [$roomId]) as $hand) {
                        $result = $this->settlement->voidHand($roomId, $hand['id'], $this->clock->now());
                        $report['voided'] += (int) ($result['status'] === 'VOIDED');
                    }
                    $this->store->write(fn () => $this->store->execute(
                        "UPDATE rooms SET status='between_hands',version=version+1 WHERE id=? AND status='active'", [$roomId],
                    ));
                    $rows = $this->store->all(
                        "SELECT player_id FROM room_seats WHERE room_id=? AND status IN('occupied','pending_leave') ORDER BY seat_no",
                        [$roomId],
                    );
                    foreach ($rows as $seat) {
                        $this->funds->returnEscrow($roomId, $seat['player_id'], 'realtime/recovery', $this->clock->now());
                        ++$report['returned'];
                        ($this->returned ?? static function (): void {})($roomId, $seat['player_id']);
                    }
                    if ($this->store->one('SELECT 1 FROM table_escrows WHERE room_id=? AND balance<>0 LIMIT 1', [$roomId]) !== null) {
                        throw new InvariantViolation('Recovery found escrow without a refundable seat.');
                    }
                }
                $this->close($roomId, $room['type']);
                ++$report['closed'];
            } catch (InvariantViolation $error) {
                $this->quarantine($roomId);
                $report['quarantined'][] = $roomId;
            } catch (ApplicationError $error) {
                if (!in_array($error->errorCode, ['ROOM_STATE_CONFLICT', 'RESOURCE_NOT_FOUND'], true)) {
                    throw $error;
                }
                $this->quarantine($roomId);
                $report['quarantined'][] = $roomId;
            }
        }
        return $report;
    }

    private function close(string $roomId, string $type): void
    {
        $this->store->write(function () use ($roomId, $type): void {
            $now = $this->clock->now();
            if ($type === 'practice') {
                $this->store->execute('DELETE FROM practice_stacks WHERE room_id=?', [$roomId]);
            }
            $this->store->execute("UPDATE room_seats SET status='vacated',ready=0,updated_at=? WHERE room_id=? AND status<>'vacated'", [$now, $roomId]);
            $this->store->execute('DELETE FROM ws_tickets WHERE room_id=?', [$roomId]);
            $this->store->execute("UPDATE rooms SET status='closed',closing_requested=0,closed_at=?,version=version+1 WHERE id=?", [$now, $roomId]);
            $version = $this->store->one('SELECT version FROM rooms WHERE id=?', [$roomId])['version'];
            RoomService::discardPending($this->store, $roomId, $version);
            $this->store->execute('UPDATE request_dedup SET expires_at=? WHERE room_id=? AND expires_at>?', [$now + 86_400, $roomId, $now + 86_400]);
            $this->audit->record('system', null, 'room.recovered', 'room', $roomId);
        });
    }

    private function quarantine(string $roomId): void
    {
        $this->store->write(function () use ($roomId): void {
            $this->store->execute("UPDATE rooms SET status='quarantined',version=version+1 WHERE id=?", [$roomId]);
            $this->audit->record('system', null, 'room.quarantined', 'room', $roomId, ['reason' => 'recovery_invariant']);
        });
    }
}
