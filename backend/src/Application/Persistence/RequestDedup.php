<?php

declare(strict_types=1);

namespace MetPoker\Application\Persistence;

use MetPoker\Application\ApplicationError;

final class RequestDedup
{
    private const TTL_SECONDS = 86_400;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly string $requestKey,
    ) {
        if (strlen($requestKey) !== 32) {
            throw new \InvalidArgumentException('A separate request fingerprint key is required.');
        }
    }

    /**
     * The command factory may precompute expensive password work, before the immediate
     * transaction. Its result is called only after the authorization and replay
     * checks inside the transaction. Command effects must be confined to that store.
     *
     * @param callable():void $authorize
     * @param callable():callable $prepare
     * @return array{status:int,data:mixed,cookies?:list<string>}
     */
    public function run(
        string $principalId,
        string $requestId,
        string $method,
        string $resource,
        array $businessFields,
        bool $secretResponse,
        callable $authorize,
        callable $prepare,
    ): array {
        $fingerprint = hash_hmac('sha256', json_encode([
            $method,
            $resource,
            self::normalize($businessFields),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $this->requestKey);

        // A successful retry skips expensive work. The second lookup always runs
        // under the lock and viable authority before returning any cached result.
        if ($this->find($principalId, $requestId, $this->clock->now()) !== null) {
            $replay = $this->store->write(function () use ($principalId, $requestId, $fingerprint, $authorize): ?array {
                $authorize();
                return $this->replay($principalId, $requestId, $fingerprint, $this->clock->now());
            });
            if ($replay !== null) {
                return $replay;
            }
        }

        $command = $prepare();
        return $this->store->write(function () use (
            $principalId, $requestId, $fingerprint, $secretResponse, $authorize, $command,
        ): array {
            $authorize();
            $now = $this->clock->now();
            $replay = $this->replay($principalId, $requestId, $fingerprint, $now);
            if ($replay !== null) {
                return $replay;
            }
            $result = $command();
            $safeData = $secretResponse ? ['operation_status' => 'completed'] : $result['data'];
            $this->store->execute(
                'INSERT INTO request_dedup(principal_id,request_id,fingerprint,result_code,response_json,expires_at)
                 VALUES (?,?,?,?,?,?)
                 ON CONFLICT(principal_id,request_id) DO UPDATE SET fingerprint=excluded.fingerprint,
                 result_code=excluded.result_code,response_json=excluded.response_json,expires_at=excluded.expires_at',
                [$principalId, $requestId, $fingerprint, $result['status'],
                    json_encode($safeData, JSON_THROW_ON_ERROR), $now + self::TTL_SECONDS],
            );
            return $result;
        });
    }

    /** @return array{status:int,data:mixed}|null */
    private function replay(string $principalId, string $requestId, string $fingerprint, int $now): ?array
    {
        $row = $this->find($principalId, $requestId, $now);
        if ($row === null) {
            return null;
        }
        if (!hash_equals($row['fingerprint'], $fingerprint)) {
            throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
        }
        return [
            'status' => (int) $row['result_code'],
            'data' => json_decode($row['response_json'], false, 32, JSON_THROW_ON_ERROR),
        ];
    }

    private function find(string $principalId, string $requestId, int $now): ?array
    {
        return $this->store->one(
            'SELECT fingerprint,result_code,response_json FROM request_dedup
             WHERE principal_id=? AND request_id=? AND expires_at>?',
            [$principalId, $requestId, $now],
        );
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            return array_map(self::normalize(...), $value);
        }
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            return (object) array_map(self::normalize(...), $properties);
        }
        return $value;
    }
}
