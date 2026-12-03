<?php

declare(strict_types=1);

/**
 * MedCare CRM - resilience primitives for remote dependencies (PHP 8.3).
 *
 * The database is hosted remotely (see docker-compose.yml). When it is slow or down, every request
 * used to block on a fresh connect attempt, piling up Apache workers and hammering a server that is
 * already struggling. This file provides:
 *
 *   CircuitBreaker   closed -> open -> half-open state machine, shared by all PHP workers through a
 *                    small flock()-protected JSON file (mod_php is shared-nothing between requests).
 *   RetryPolicy      bounded retries with capped exponential backoff and full jitter.
 *   CircuitOpenException  thrown instead of calling the dependency while the circuit is open.
 *
 * Usage (see config/db.php::db_connect()):
 *
 *     $pdo = CircuitBreaker::fromEnvironment('db')->call(
 *         fn () => RetryPolicy::fromEnvironment()->run($connect, 'db_is_transient_error')
 *     );
 *
 * Retries are for idempotent operations only (opening a connection). Never wrap a write - in
 * particular the payments insert + invoices update (docs/architecture.md boundary 3) - in RetryPolicy.
 *
 * Compliance (CLAUDE.md rule 2): state files and log lines hold only the breaker name, state,
 * counters and timestamps - never SQL, driver messages, hosts, credentials or patient data.
 *
 * Configuration (environment, passed to Apache via PassEnv in docker/Dockerfile.php83):
 *   CB_STATE_DIR          directory for state files     (default: <sys temp>/medcare-circuit)
 *   CB_FAILURE_THRESHOLD  consecutive failures to open  (default: 5)
 *   CB_OPEN_SECONDS       how long to stay open         (default: 30)
 *   DB_CONNECT_ATTEMPTS   connect attempts per request  (default: 2)
 *   DB_RETRY_BASE_MS      first backoff ceiling, in ms  (default: 200)
 */

final class CircuitOpenException extends RuntimeException
{
    public function __construct(
        public readonly string $breakerName,
        public readonly int $retryAfterSeconds,
    ) {
        // Extends RuntimeException so callers that already catch db_connect() failures keep working.
        parent::__construct(sprintf(
            'Service "%s" is temporarily unavailable (circuit open, retry in %ds).',
            $breakerName,
            $retryAfterSeconds,
        ));
    }
}

final class CircuitBreaker
{
    public const STATE_CLOSED    = 'closed';
    public const STATE_OPEN      = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    private const DEFAULT_FAILURE_THRESHOLD = 5;
    private const DEFAULT_OPEN_SECONDS      = 30;

    /** @var array<string, true> names whose storage failure was already logged in this process */
    private static array $storageWarned = [];

    private readonly Closure $clock;
    private readonly Closure $logger;
    private bool $storageDisabled = false;

    /**
     * @param (Closure(): int)|null    $clock  Returns the current Unix time; injectable for tests.
     * @param (Closure(string): void)|null $logger Receives PII-free log lines; defaults to error_log().
     */
    public function __construct(
        private readonly string $name,
        private readonly string $stateDir,
        private readonly int $failureThreshold = self::DEFAULT_FAILURE_THRESHOLD,
        private readonly int $openSeconds = self::DEFAULT_OPEN_SECONDS,
        ?Closure $clock = null,
        ?Closure $logger = null,
    ) {
        if (preg_match('/^[a-z0-9_-]{1,64}$/i', $name) !== 1) {
            throw new InvalidArgumentException('Circuit breaker name must match [a-z0-9_-]{1,64}.');
        }
        if ($failureThreshold < 1 || $openSeconds < 1) {
            throw new InvalidArgumentException('Failure threshold and open period must be at least 1.');
        }
        $this->clock  = $clock ?? static fn (): int => time();
        $this->logger = $logger ?? static function (string $line): void {
            error_log($line);
        };
    }

    public static function fromEnvironment(string $name): self
    {
        $dir = getenv('CB_STATE_DIR');

        return new self(
            $name,
            is_string($dir) && trim($dir) !== '' ? trim($dir) : sys_get_temp_dir() . '/medcare-circuit',
            env_positive_int('CB_FAILURE_THRESHOLD', self::DEFAULT_FAILURE_THRESHOLD),
            env_positive_int('CB_OPEN_SECONDS', self::DEFAULT_OPEN_SECONDS),
        );
    }

    /**
     * Runs $operation through the breaker.
     *
     * Any Throwable from $operation counts as a failure and is rethrown unchanged.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws CircuitOpenException when the circuit is open (the operation is not called)
     */
    public function call(callable $operation): mixed
    {
        $this->acquire();

        try {
            $result = $operation();
        } catch (Throwable $e) {
            $this->recordFailure();
            throw $e;
        }

        $this->recordSuccess();
        return $result;
    }

    /**
     * Effective state right now (an expired open period reports as half-open).
     */
    public function state(): string
    {
        $s = $this->read();
        if ($s['state'] === self::STATE_OPEN && $this->now() - $s['opened_at'] >= $this->openSeconds) {
            return self::STATE_HALF_OPEN;
        }
        return $s['state'];
    }

    public function recordSuccess(): void
    {
        // Fast path: a healthy circuit is not rewritten on every request.
        $s = $this->read();
        if ($s['state'] === self::STATE_CLOSED && $s['failures'] === 0) {
            return;
        }

        $this->mutate(function (array $s): array {
            if ($s['state'] !== self::STATE_CLOSED) {
                $this->logTransition($s['state'], self::STATE_CLOSED, 'probe succeeded');
            }
            return self::freshState();
        });
    }

    /**
     * Records a failure observed outside call(), e.g. a connection lost mid-request.
     */
    public function recordFailure(): void
    {
        $this->mutate(function (array $s): array {
            $now = $this->now();

            if ($s['state'] === self::STATE_HALF_OPEN) {
                $this->logTransition(self::STATE_HALF_OPEN, self::STATE_OPEN, 'probe failed');
                return ['state' => self::STATE_OPEN, 'failures' => $s['failures'] + 1, 'opened_at' => $now, 'probe_at' => 0];
            }

            $s['failures']++;
            if ($s['state'] === self::STATE_CLOSED && $s['failures'] >= $this->failureThreshold) {
                $this->logTransition(self::STATE_CLOSED, self::STATE_OPEN, "{$s['failures']} consecutive failures");
                $s['state']     = self::STATE_OPEN;
                $s['opened_at'] = $now;
            }
            return $s;
        });
    }

    /**
     * Forces the circuit closed (operator action, or a fresh container start).
     */
    public function reset(): void
    {
        $this->mutate(static fn (array $s): array => self::freshState());
    }

    // -----------------------------------------------------------------------------------------
    // State machine
    // -----------------------------------------------------------------------------------------

    /**
     * Lets the caller through, or throws CircuitOpenException.
     *
     * When the open period has expired exactly one caller becomes the half-open probe; the others
     * are rejected until the probe reports back. A probe whose worker died without reporting is
     * replaced after another open period.
     */
    private function acquire(): void
    {
        if ($this->read()['state'] === self::STATE_CLOSED) {
            return;
        }

        $retryAfter = 0;
        $this->mutate(function (array $s) use (&$retryAfter): array {
            $now = $this->now();

            if ($s['state'] === self::STATE_OPEN) {
                $elapsed = $now - $s['opened_at'];
                if ($elapsed < $this->openSeconds) {
                    $retryAfter = $this->openSeconds - $elapsed;
                    return $s;
                }
                $this->logTransition(self::STATE_OPEN, self::STATE_HALF_OPEN, 'open period elapsed');
                return ['state' => self::STATE_HALF_OPEN, 'probe_at' => $now] + $s;
            }

            if ($s['state'] === self::STATE_HALF_OPEN) {
                $elapsed = $now - $s['probe_at'];
                if ($elapsed < $this->openSeconds) {
                    $retryAfter = $this->openSeconds - $elapsed;
                    return $s;
                }
                return ['probe_at' => $now] + $s; // stale probe: this caller takes over
            }

            return $s; // closed again (another worker recovered it)
        });

        if ($retryAfter > 0) {
            throw new CircuitOpenException($this->name, $retryAfter);
        }
    }

    /**
     * @return array{state: string, failures: int, opened_at: int, probe_at: int}
     */
    private static function freshState(): array
    {
        return ['state' => self::STATE_CLOSED, 'failures' => 0, 'opened_at' => 0, 'probe_at' => 0];
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function logTransition(string $from, string $to, string $reason): void
    {
        ($this->logger)(sprintf('[CIRCUIT] %s: %s -> %s (%s)', $this->name, $from, $to, $reason));
    }

    // -----------------------------------------------------------------------------------------
    // Storage: one JSON file per breaker, guarded by flock(). Any storage problem fails OPEN
    // (the breaker behaves as permanently closed) so the breaker can never itself cause an outage.
    // -----------------------------------------------------------------------------------------

    /**
     * @return array{state: string, failures: int, opened_at: int, probe_at: int}
     */
    private function read(): array
    {
        $state = self::freshState();
        $this->withFile(LOCK_SH, function ($fh) use (&$state): void {
            $state = $this->decode($fh);
        });
        return $state;
    }

    /**
     * @param callable(array{state: string, failures: int, opened_at: int, probe_at: int}): array{state: string, failures: int, opened_at: int, probe_at: int} $change
     */
    private function mutate(callable $change): void
    {
        $this->withFile(LOCK_EX, function ($fh) use ($change): void {
            $before = $this->decode($fh);
            $after  = $change($before);
            if ($after === $before) {
                return;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($after));
            fflush($fh);
        });
    }

    /**
     * @param resource $fh
     * @return array{state: string, failures: int, opened_at: int, probe_at: int}
     */
    private function decode($fh): array
    {
        rewind($fh);
        $data = json_decode((string) stream_get_contents($fh), true);
        $fresh = self::freshState();

        if (!is_array($data) || !in_array($data['state'] ?? null, [self::STATE_CLOSED, self::STATE_OPEN, self::STATE_HALF_OPEN], true)) {
            return $fresh; // empty or corrupt file: start closed
        }

        return [
            'state'     => $data['state'],
            'failures'  => max(0, (int) ($data['failures'] ?? 0)),
            'opened_at' => (int) ($data['opened_at'] ?? 0),
            'probe_at'  => (int) ($data['probe_at'] ?? 0),
        ];
    }

    /**
     * @param callable(resource): void $work
     */
    private function withFile(int $lock, callable $work): void
    {
        if ($this->storageDisabled) {
            return;
        }

        $path = $this->stateDir . '/' . $this->name . '.json';

        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0770, true) && !is_dir($this->stateDir)) {
            $this->disableStorage();
            return;
        }

        $fh = @fopen($path, 'c+');
        if ($fh === false) {
            $this->disableStorage();
            return;
        }

        try {
            if (!flock($fh, $lock)) {
                $this->disableStorage();
                return;
            }
            $work($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function disableStorage(): void
    {
        $this->storageDisabled = true;
        if (!isset(self::$storageWarned[$this->name])) {
            self::$storageWarned[$this->name] = true;
            // The directory path is configuration, not PII; it is what an operator needs to fix this.
            ($this->logger)(sprintf('[CIRCUIT] %s: state dir %s is not writable; breaker disabled (failing open)', $this->name, $this->stateDir));
        }
    }
}

final class RetryPolicy
{
    private const DEFAULT_ATTEMPTS = 2;
    private const DEFAULT_BASE_MS  = 200;
    private const DEFAULT_MAX_MS   = 2000;

    private readonly Closure $sleeper;

    /**
     * @param (Closure(int): void)|null $sleeper Sleeps for the given milliseconds; injectable for tests.
     */
    public function __construct(
        private readonly int $maxAttempts = self::DEFAULT_ATTEMPTS,
        private readonly int $baseDelayMs = self::DEFAULT_BASE_MS,
        private readonly int $maxDelayMs = self::DEFAULT_MAX_MS,
        ?Closure $sleeper = null,
    ) {
        if ($maxAttempts < 1 || $baseDelayMs < 0 || $maxDelayMs < $baseDelayMs) {
            throw new InvalidArgumentException('Invalid retry policy.');
        }
        $this->sleeper = $sleeper ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    public static function fromEnvironment(): self
    {
        $base = env_positive_int('DB_RETRY_BASE_MS', self::DEFAULT_BASE_MS);

        return new self(
            env_positive_int('DB_CONNECT_ATTEMPTS', self::DEFAULT_ATTEMPTS),
            $base,
            max($base, self::DEFAULT_MAX_MS),
        );
    }

    /**
     * Runs $operation, retrying while $isRetryable($e) is true and attempts remain.
     * The last failure is rethrown unchanged.
     *
     * @template T
     * @param callable(): T $operation
     * @param callable(Throwable): bool $isRetryable
     * @return T
     */
    public function run(callable $operation, callable $isRetryable): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();
            } catch (Throwable $e) {
                if ($attempt >= $this->maxAttempts || !$isRetryable($e)) {
                    throw $e;
                }
                ($this->sleeper)($this->delayMs($attempt));
            }
        }
    }

    /**
     * Full jitter: uniform in [0, min(max, base * 2^(attempt-1))], so workers that failed together
     * do not retry together.
     */
    private function delayMs(int $attempt): int
    {
        $ceiling = (int) min($this->maxDelayMs, $this->baseDelayMs * (2 ** min($attempt - 1, 20)));
        return $ceiling > 0 ? random_int(0, $ceiling) : 0;
    }
}

/**
 * Reads a positive integer from the environment, falling back to $default when unset or invalid.
 */
function env_positive_int(string $key, int $default): int
{
    $value = getenv($key);
    if (!is_string($value) || preg_match('/^\s*\d+\s*$/', $value) !== 1 || (int) $value < 1) {
        return $default;
    }
    return (int) $value;
}
