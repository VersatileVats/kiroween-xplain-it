<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/auth_service.php';

/** Pure password-strength rules for sign-up (no database). */
final class AuthServiceTest extends TestCase
{
    /** @return array<string, array{0:string}> */
    public static function badPasswords(): array
    {
        return [
            'too short' => ['abc1234'],
            'too long' => [str_repeat('a1', 37)],
            'repeated letters, no digit' => ['aaaaaaaa'],
            'digits only' => ['12345678'],
            'common' => ['password1'],
            'common mixed case' => ['PassWord123'],
            'common iloveyou' => ['iloveyou1'],
            'equals username' => ['Bob12345'],
            'equals email local part' => ['Carol2024'],
        ];
    }

    #[DataProvider('badPasswords')]
    public function testRejectsWeakPasswords(string $password): void
    {
        try {
            auth_validate_password($password, 'bob12345', 'Carol2024@example.com');
            $this->fail('expected ApiError');
        } catch (ApiError $e) {
            $this->assertSame(400, $e->getHttpStatus());
        }
    }

    /** @return array<string, array{0:string}> */
    public static function goodPasswords(): array
    {
        return [
            'minimum' => ['abcdefg1'],
            'maximum' => [str_repeat('a', 71) . '1'],
            'with space' => ['correct horse1'],
            'no special or uppercase needed' => ['lowercase9'],
        ];
    }

    #[DataProvider('goodPasswords')]
    public function testAcceptsReasonablePasswords(string $password): void
    {
        $this->assertSame($password, auth_validate_password($password, 'bob', 'bob@example.com'));
    }

    public function testCommonListEntriesAllSatisfyLetterDigitRule(): void
    {
        foreach (AUTH_COMMON_PASSWORDS as $p) {
            $this->assertSame($p, strtolower($p));
            $this->assertGreaterThanOrEqual(8, strlen($p), $p);
            $this->assertSame(1, preg_match('/[a-z]/', $p), $p);
            $this->assertSame(1, preg_match('/[0-9]/', $p), $p);
        }
    }
}
