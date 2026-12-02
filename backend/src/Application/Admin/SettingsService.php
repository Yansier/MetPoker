<?php

declare(strict_types=1);

namespace MetPoker\Application\Admin;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Chip\ChipAmount;

final class SettingsService
{
    public function __construct(private readonly Store $store, private readonly Audit $audit, private readonly Clock $clock)
    {
    }

    public function all(): array
    {
        $values = [];
        foreach ($this->store->all('SELECT key,value_json,revision,updated_at FROM system_settings ORDER BY key') as $row) {
            $values[$row['key']] = [
                'value' => json_decode($row['value_json'], true, 8, JSON_THROW_ON_ERROR),
                'revision' => $row['revision'], 'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $row['updated_at']),
            ];
        }
        return $values;
    }

    public function update(array $data, string $actor, ?string $request = null): array
    {
        if ($data === []) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        foreach ($data as $key => $value) {
            $valid = match ($key) {
                'registration_open', 'guests_enabled' => is_bool($value),
                'initial_chips' => is_int($value) && $value >= 0 && $value <= ChipAmount::MAXIMUM,
                default => false,
            };
            if (!$valid) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
        }
        return $this->store->write(function () use ($data, $actor, $request): array {
            $before = [];
            foreach ($data as $key => $value) {
                $row = $this->store->one('SELECT value_json,revision FROM system_settings WHERE key=?', [$key])
                    ?? throw new \LogicException('Required setting is missing.');
                $before[$key] = json_decode($row['value_json'], true, 8, JSON_THROW_ON_ERROR);
                $changed = $this->store->execute(
                    'UPDATE system_settings SET value_json=?,revision=revision+1,updated_by=?,updated_at=? WHERE key=? AND revision=?',
                    [json_encode($value, JSON_THROW_ON_ERROR), $actor, $this->clock->now(), $key, $row['revision']],
                );
                if ($changed !== 1) {
                    throw new ApplicationError('VERSION_CONFLICT', 409);
                }
            }
            $this->audit->record('account', $actor, 'settings.updated', 'settings', null, ['before' => $before, 'after' => $data], $request);
            return $this->all();
        });
    }
}
