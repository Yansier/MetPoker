<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;

final class IdentityInput
{
    public static function username(string $input): string
    {
        $username = strtolower($input);
        if (preg_match('/\A[a-z0-9_]{3,32}\z/D', $username) !== 1) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => 'username']);
        }
        return $username;
    }

    public static function nickname(string $input): string
    {
        return self::text($input, 'display_name', 32);
    }

    public static function reason(string $input): string
    {
        return self::text($input, 'reason', 200);
    }

    private static function text(string $input, string $field, int $limit): string
    {
        $value = trim($input, ' ');
        if ($value === '' || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value) !== 0
            || mb_strlen($value, 'UTF-8') > $limit) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => $field]);
        }
        return $value;
    }
}
