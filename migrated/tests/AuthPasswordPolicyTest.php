<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Pins the password hashing policy in includes/password.php (Argon2id, 64 MiB / t=4 / p=1).
 *
 * No database or session is needed: password.php is loaded on its own, not via auth.php.
 * Test passwords are random throwaway values, never real credentials.
 */
final class AuthPasswordPolicyTest extends TestCase
{
    private const EXPECTED_PARAMS = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__) . '/includes/password.php';
    }

    public function testNewHashesUseArgon2idWithPinnedParameters(): void
    {
        $hash = auth_hash_password(bin2hex(random_bytes(8)));
        $info = password_get_info($hash);

        $this->assertStringStartsWith('$argon2id$v=19$m=65536,t=4,p=1$', $hash);
        $this->assertSame(PASSWORD_ARGON2ID, $info['algo']);
        $this->assertSame(self::EXPECTED_PARAMS, $info['options']);
    }

    public function testHashVerifiesOnlyTheOriginalPassword(): void
    {
        $plain = bin2hex(random_bytes(8));
        $hash  = auth_hash_password($plain);

        $this->assertTrue(password_verify($plain, $hash));
        $this->assertFalse(password_verify($plain . 'x', $hash));
    }

    public function testHashesAreSaltedPerCall(): void
    {
        $plain = bin2hex(random_bytes(8));

        $this->assertNotSame(auth_hash_password($plain), auth_hash_password($plain));
    }

    public function testCurrentPolicyHashDoesNotNeedRehash(): void
    {
        $this->assertFalse(auth_password_needs_rehash(auth_hash_password(bin2hex(random_bytes(8)))));
    }

    public function testLegacyBcryptHashIsFlaggedForUpgradeButStillVerifies(): void
    {
        // Same shape as the bcrypt cost-12 hashes in database/seed_php8_tables.sql.
        $plain  = bin2hex(random_bytes(8));
        $bcrypt = password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);

        $this->assertTrue(password_verify($plain, $bcrypt), 'Existing bcrypt users must still be able to log in');
        $this->assertTrue(auth_password_needs_rehash($bcrypt), 'bcrypt must be upgraded to Argon2id on login');
    }

    public function testWeakerArgon2idParametersAreFlaggedForUpgrade(): void
    {
        $weak = password_hash(bin2hex(random_bytes(8)), PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]);

        $this->assertTrue(auth_password_needs_rehash($weak));
    }

    public function testDummyHashMatchesPolicySoTimingIsEqualised(): void
    {
        $info = password_get_info(AUTH_DUMMY_HASH);

        $this->assertSame(PASSWORD_ARGON2ID, $info['algo']);
        $this->assertSame(self::EXPECTED_PARAMS, $info['options'], 'Regenerate AUTH_DUMMY_HASH when the policy changes');
        $this->assertFalse(auth_password_needs_rehash(AUTH_DUMMY_HASH));
    }
}
