<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/config/CircuitBreaker.php';

/**
 * Unit tests for config/CircuitBreaker.php (CircuitBreaker + RetryPolicy).
 *
 * No database: the clock and the sleeper are injected, and state lives in a private temp dir
 * that is removed after each test.
 */
final class CircuitBreakerTest extends TestCase
{
    private string $dir;
    private int $now = 1_000_000;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/medcare-cb-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    private function breaker(int $threshold = 3, int $openSeconds = 30, ?string $dir = null): CircuitBreaker
    {
        return new CircuitBreaker(
            'db',
            $dir ?? $this->dir,
            $threshold,
            $openSeconds,
            fn (): int => $this->now,
            function (string $line): void {
                $this->log[] = $line;
            },
        );
    }

    private static function boom(): never
    {
        throw new RuntimeException('boom');
    }

    private function tripOpen(CircuitBreaker $cb, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            try {
                $cb->call(static fn () => self::boom());
            } catch (RuntimeException) {
            }
        }
    }

    public function testStartsClosedAndPassesResultThrough(): void
    {
        $cb = $this->breaker();
        self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());
        self::assertSame(42, $cb->call(static fn (): int => 42));
    }

    public function testOpensAfterThresholdConsecutiveFailures(): void
    {
        $cb = $this->breaker(threshold: 3);
        $this->tripOpen($cb, 2);
        self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());

        $this->tripOpen($cb, 1);
        self::assertSame(CircuitBreaker::STATE_OPEN, $cb->state());
        self::assertSame(['[CIRCUIT] db: closed -> open (3 consecutive failures)'], $this->log);
    }

    public function testSuccessResetsTheFailureCount(): void
    {
        $cb = $this->breaker(threshold: 3);
        $this->tripOpen($cb, 2);
        $cb->call(static fn (): bool => true);
        $this->tripOpen($cb, 2);
        self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());
    }

    public function testOpenCircuitRejectsWithoutCallingTheOperation(): void
    {
        $cb = $this->breaker(threshold: 1, openSeconds: 30);
        $this->tripOpen($cb, 1);

        $called = false;
        try {
            $cb->call(function () use (&$called): void {
                $called = true;
            });
            self::fail('Expected CircuitOpenException');
        } catch (CircuitOpenException $e) {
            self::assertSame(30, $e->retryAfterSeconds);
        }
        self::assertFalse($called);
    }

    public function testCircuitOpenExceptionIsARuntimeExceptionForLegacyCallers(): void
    {
        self::assertTrue(is_subclass_of(CircuitOpenException::class, RuntimeException::class));
    }

    public function testHalfOpenProbeSuccessClosesTheCircuit(): void
    {
        $cb = $this->breaker(threshold: 1, openSeconds: 30);
        $this->tripOpen($cb, 1);

        $this->now += 30;
        self::assertSame(CircuitBreaker::STATE_HALF_OPEN, $cb->state());
        self::assertSame('ok', $cb->call(static fn (): string => 'ok'));
        self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());
    }

    public function testHalfOpenProbeFailureReopensForAFullWindow(): void
    {
        $cb = $this->breaker(threshold: 1, openSeconds: 30);
        $this->tripOpen($cb, 1);

        $this->now += 30;
        $this->tripOpen($cb, 1);
        self::assertSame(CircuitBreaker::STATE_OPEN, $cb->state());

        $this->now += 29;
        $this->expectException(CircuitOpenException::class);
        $cb->call(static fn (): bool => true);
    }

    public function testOnlyOneProbeIsAllowedWhileHalfOpen(): void
    {
        $cb    = $this->breaker(threshold: 1, openSeconds: 30);
        $other = $this->breaker(threshold: 1, openSeconds: 30); // another worker, same state file
        $this->tripOpen($cb, 1);
        $this->now += 30;

        $rejected = false;
        $cb->call(function () use ($other, &$rejected): void {
            try {
                $other->call(static fn (): bool => true);
            } catch (CircuitOpenException) {
                $rejected = true;
            }
        });

        self::assertTrue($rejected, 'A second caller must be rejected while the probe is in flight.');
        self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());
    }

    public function testStateIsSharedAcrossInstances(): void
    {
        $this->tripOpen($this->breaker(threshold: 2), 2);
        self::assertSame(CircuitBreaker::STATE_OPEN, $this->breaker(threshold: 2)->state());
    }

    public function testRecordFailureCanTripTheCircuitDirectly(): void
    {
        $cb = $this->breaker(threshold: 2);
        $cb->recordFailure();
        $cb->recordFailure();
        self::assertSame(CircuitBreaker::STATE_OPEN, $cb->state());

        $cb->reset();
        self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());
    }

    public function testUnusableStateDirFailsOpen(): void
    {
        // A regular file where the directory should be: mkdir() cannot succeed.
        $blocker = $this->dir . '-file';
        file_put_contents($blocker, '');
        try {
            $cb = $this->breaker(threshold: 1, dir: $blocker . '/sub');
            $this->tripOpen($cb, 3);
            self::assertSame(CircuitBreaker::STATE_CLOSED, $cb->state());
            self::assertSame(7, $cb->call(static fn (): int => 7));
            self::assertCount(1, $this->log, 'The storage warning is logged once, not per call.');
            self::assertStringContainsString('failing open', $this->log[0]);
        } finally {
            unlink($blocker);
        }
    }

    public function testRejectsInvalidConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CircuitBreaker('db', $this->dir, 0, 30);
    }

    public function testRejectsUnsafeNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CircuitBreaker('../etc/passwd', $this->dir, 3, 30);
    }

    // -----------------------------------------------------------------------------------------
    // RetryPolicy
    // -----------------------------------------------------------------------------------------

    public function testRetriesRetryableFailuresWithBackoff(): void
    {
        $sleeps   = [];
        $attempts = 0;
        $policy   = new RetryPolicy(3, 100, 1000, static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        });

        $result = $policy->run(static function () use (&$attempts): string {
            if (++$attempts < 3) {
                throw new RuntimeException('transient');
            }
            return 'connected';
        }, static fn (Throwable $e): bool => true);

        self::assertSame('connected', $result);
        self::assertSame(3, $attempts);
        self::assertCount(2, $sleeps);
        // Full jitter: each delay is within [0, base * 2^n] and capped.
        self::assertLessThanOrEqual(100, $sleeps[0]);
        self::assertLessThanOrEqual(200, $sleeps[1]);
    }

    public function testDoesNotRetryNonRetryableFailures(): void
    {
        $attempts = 0;
        $policy   = new RetryPolicy(5, 1, 1, static function (int $ms): void {
        });

        try {
            $policy->run(static function () use (&$attempts): never {
                $attempts++;
                throw new LogicException('permanent');
            }, static fn (Throwable $e): bool => !$e instanceof LogicException);
            self::fail('Expected LogicException');
        } catch (LogicException) {
        }
        self::assertSame(1, $attempts);
    }

    public function testRethrowsLastFailureWhenAttemptsAreExhausted(): void
    {
        $attempts = 0;
        $policy   = new RetryPolicy(2, 1, 1, static function (int $ms): void {
        });

        $this->expectExceptionMessage('attempt 2');
        $policy->run(static function () use (&$attempts): never {
            $attempts++;
            throw new RuntimeException("attempt {$attempts}");
        }, static fn (Throwable $e): bool => true);
    }
}
