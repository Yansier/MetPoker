<?php

declare(strict_types=1);

namespace MetPoker\Http;

use MetPoker\Application\ApplicationError;

final class Input
{
    public static function fields(array $input, array $required, array $optional = []): void
    {
        if (array_diff($required, array_keys($input)) !== [] || array_diff(array_keys($input), [...$required, ...$optional]) !== []) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }

    public static function text(mixed $value, int $maximum = 256): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $maximum
            || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $value;
    }

    public static function password(#[\SensitiveParameter] mixed $value, bool $isNew = false): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 1_024 || str_contains($value, "\0")) {
            throw new ApplicationError($isNew ? 'INVALID_PASSWORD' : 'VALIDATION_ERROR');
        }
        return $value;
    }

    public static function loginString(mixed $value, int $maximum): string
    {
        if (!is_string($value) || strlen($value) > $maximum) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $value;
    }

    public static function integer(mixed $value, int $minimum, int $maximum): int
    {
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $value;
    }

    public static function bool(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $value;
    }

    public static function object(mixed $value): array
    {
        if (!$value instanceof \stdClass) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return (array) $value;
    }

    /** Numeric policy parameters are distinct from integer monetary amounts. */
    public static function parameters(mixed $value): array
    {
        $parameters = self::object($value);
        foreach ($parameters as $name => $number) {
            if ((!is_int($number) && !is_float($number)) || !is_finite((float) $number)) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            $parameters[$name] = (float) $number;
        }
        return $parameters;
    }

    public static function pathId(string $encoded): string
    {
        if (preg_match('/%(?![0-9a-f]{2})/i', $encoded) === 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $decoded = self::text(rawurldecode($encoded), 128);
        if ($decoded === '.' || $decoded === '..' || str_contains($decoded, '/') || str_contains($decoded, '\\')) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $decoded;
    }

    /** @return array<string, string> */
    public static function query(string $query): array
    {
        if ($query === '') {
            return [];
        }
        $params = [];
        foreach (explode('&', $query) as $part) {
            if (!str_contains($part, '=') || preg_match('/%(?![0-9a-f]{2})/i', $part) === 1) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            [$name, $encoded] = explode('=', $part, 2);
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) !== 1 || array_key_exists($name, $params)) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            $params[$name] = self::text(urldecode($encoded), 256);
        }
        return $params;
    }

    public static function queryInteger(array $query, string $name, int $minimum, int $maximum, int $default): int
    {
        if (!isset($query[$name])) {
            return $default;
        }
        if (preg_match('/^(?:0|[1-9][0-9]{0,8})$/D', $query[$name]) !== 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return self::integer((int) $query[$name], $minimum, $maximum);
    }

    public static function queryUtc(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $date->getTimestamp();
    }
}
