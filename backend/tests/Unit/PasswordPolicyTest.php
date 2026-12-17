<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Security;
use MetPoker\Application\Identity\SecretSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    #[DataProvider('newPasswords')]
    public function testNewPasswordUsesCodePointsAndUtf8Bytes(string $password, bool $allowed): void
    {
        $security = new Security(random_bytes(32), $this->createStub(SecretSource::class));
        if (!$allowed) {
            $this->expectException(ApplicationError::class);
            $this->expectExceptionMessage('INVALID_PASSWORD');
        }
        $hash = $security->passwordHash($password);
        self::assertTrue($security->passwordMatches($password, $hash));
    }

    public static function newPasswords(): iterable
    {
        yield 'five ASCII' => ['abcde', false];
        yield 'six ASCII' => ['abcdef', true];
        yield 'five supplementary code points despite 20 bytes' => [str_repeat('🂡', 5), false];
        yield 'six supplementary code points' => [str_repeat('🂡', 6), true];
        yield '72 UTF-8 bytes' => [str_repeat('界', 24), true];
        yield '73 UTF-8 bytes' => [str_repeat('界', 24) . 'a', false];
        yield 'embedded NUL' => ["abcdef\0", false];
        yield 'invalid UTF-8' => ["abcdef\xFF", false];
    }
}
