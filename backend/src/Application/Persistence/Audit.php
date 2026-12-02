<?php

declare(strict_types=1);

namespace MetPoker\Application\Persistence;

final class Audit
{
    public function __construct(private readonly Store $store, private readonly Clock $clock, private readonly Ids $ids)
    {
    }

    /**
     * Only accepts application-projected summaries. Secrets and raw request fields do not belong here.
     * @param array<string, mixed> $summary
     */
    public function record(
        string $actorKind,
        ?string $accountId,
        string $action,
        string $targetType,
        ?string $targetId,
        array $summary = [],
        ?string $requestId = null,
    ): void {
        $this->store->execute(
            'INSERT INTO admin_audit_logs (id,actor_kind,actor_account_id,action,target_type,target_id,summary_json,request_id,created_at)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [
                $this->ids->newId('audit'), $actorKind, $accountId, $action, $targetType, $targetId,
                json_encode((object) $summary, JSON_THROW_ON_ERROR), $requestId, $this->clock->now(),
            ],
        );
    }

    public function list(int $limit = 25, int $offset = 0): array
    {
        $rows = $this->store->all(
            'SELECT id,actor_kind,actor_account_id,action,target_type,target_id,summary_json,request_id,created_at
             FROM admin_audit_logs ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?',
            [max(1, min($limit, 100)), max(0, $offset)],
        );
        return array_map(static function (array $row): array {
            $summary = json_decode($row['summary_json'], false, 32, JSON_THROW_ON_ERROR);
            unset($row['summary_json']);
            return [...$row, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $row['created_at']), 'summary' => $summary];
        }, $rows);
    }
}
