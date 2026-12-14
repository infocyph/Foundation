<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Fixtures;

use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeConsumeStatus;
use Infocyph\Epicrypt\Auth\OAuth\AuthorizationCodeRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenGrant;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRecord as NativeRefreshTokenRecord;
use Infocyph\Epicrypt\Auth\OAuth\RefreshTokenRotationStatus;
use Infocyph\Epicrypt\Auth\Personal\PersonalAccessTokenRecord;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEmailVerificationStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEpicryptPersonalAccessTokenStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerLockoutStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerMfaFactorStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPasskeyCredentialStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPermissionStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerPasswordResetStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRefreshTokenStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRememberTokenStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerRoleStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerSessionStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptAuthorizationCodeStore;
use Infocyph\Foundation\Auth\Adapter\DBLayer\OAuth\DBLayerEpicryptRefreshTokenStore;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeStore;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Authentication\PasswordReset\PasswordResetRequest;
use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord;
use Infocyph\Foundation\Auth\Authentication\Session\AuthSession;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Contract\Storage\LockoutReason;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredential;
use Infocyph\Foundation\Auth\Support\SystemClock;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DatabaseConnectionResolver;
use Infocyph\Foundation\Database\DBLayerFactory;
use RuntimeException;

/** Independent connections and bounded process barriers for persisted auth races. */
final readonly class AuthContentionFixture
{
    public const int LOCKOUT_RACE_DEADLINE = 2_000_000_000;

    public DBLayerFactory $factory;

    public AuthTables $tables;

    /**
     * @param array<string, mixed> $connection
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public function __construct(array $connection)
    {
        $this->factory = new DBLayerFactory(new DatabaseConnectionResolver(new ConfigRepository([
            'database' => ['default' => 'race', 'connections' => ['race' => $connection]],
        ])), RuntimeStateContainer::execution());
        $this->factory->connection()->setQueryTimeoutMs(5000);
        $this->tables = new AuthTables();
    }

    /** @throws \Infocyph\Epicrypt\Exception\ConfigurationException */
    public static function oauthEpochCode(): AuthorizationCodeRecord
    {
        return new AuthorizationCodeRecord(str_repeat('K', 32), 'oauth-code-epoch', 1_700_000_100, hash('sha256', 'epoch-race-code'));
    }

    /** @throws \Infocyph\Epicrypt\Exception\ConfigurationException */
    public static function oauthEpochRefresh(bool $replacement = false): NativeRefreshTokenRecord
    {
        $grant = new RefreshTokenGrant('oauth-refresh-epoch', 'oauth-refresh-epoch', 'client', ['https://api.example.test'], ['profile.read'], 1_700_000_100);

        return new NativeRefreshTokenRecord(str_repeat($replacement ? 'L' : 'J', 32), str_repeat('Z', 43), $grant, $replacement ? 1_700_000_003 : 1_700_000_000, 1_700_000_099);
    }

    /** @throws \Infocyph\Epicrypt\Exception\ConfigurationException */
    public static function patEpochRecord(): PersonalAccessTokenRecord
    {
        return new PersonalAccessTokenRecord(str_repeat('D', 32), 'pat-race-owner', 'epoch-race', ['reports.read'], 104);
    }

    /** @return ($kind is 'refresh' ? RefreshTokenRecord : RememberTokenRecord) */
    public static function token(string $kind, string $id, int $now, string $family = 'family'): RefreshTokenRecord|RememberTokenRecord
    {
        return $kind === 'refresh'
            ? new RefreshTokenRecord(hash('sha256', $id), null, null, $id, 'owner', $family, $now, $now + 300)
            : new RememberTokenRecord('device', $id, hash('sha256', $id), $id, 'owner', $family, $now, $now + 300, securityEpoch: 1);
    }

    /**
     * @throws \RuntimeException
     */
    public static function waitFor(string $path): void
    {
        $until = microtime(true) + 15.0;
        do {
            clearstatcache(true, $path);
            if (is_file($path)) {
                return;
            }
            usleep(1000);
        } while (microtime(true) < $until);

        throw new RuntimeException('Auth contention barrier timed out: ' . basename($path));
    }

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    public function compete(string $kind, string $directory, string $worker, int $now): bool
    {
        if ($kind === 'assignments') {
            $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
            $clock = new SystemClock();
            $roles = new DBLayerRoleStore($services, $this->tables, $clock);
            $permissions = new DBLayerPermissionStore($services, $this->tables, $clock);
            touch($directory . '/ready-' . $worker);
            self::waitFor($directory . '/start');
            $roles->assignRole('race-owner', 'reader');
            $permissions->assignPermissionToAccount('race-owner', 'read');
            $permissions->assignPermissionToRole('reader', 'admin');

            return true;
        }

        if (in_array($kind, ['oauth-code-epoch', 'oauth-refresh-epoch'], true)) {
            return $this->competeOAuthEpoch($kind, $directory, $worker);
        }

        if (in_array($kind, ['reset-epoch', 'email-epoch', 'verification-reset-epoch'], true)) {
            return $this->competeRequestEpoch($kind, $directory, $worker, $now);
        }

        if (in_array($kind, ['login-lock-race', 'login-lock-first', 'login-first-lock'], true)) {
            return $this->competeLoginLock($kind, $directory, $worker, $now);
        }

        if (in_array($kind, ['lockout-budget-race', 'lockout-unlock-race'], true)) {
            return $this->competeLockoutBudget($kind, $directory, $worker);
        }

        if (in_array($kind, ['lockout-duration-race', 'lockout-indefinite-race'], true)) {
            return $this->competeLockoutDuration($kind, $directory, $worker);
        }

        if (in_array($kind, ['login-reset-race', 'rotation-reset-race'], true)) {
            return $this->competeSessionEpoch($kind, $directory, $worker, $now);
        }

        if (in_array($kind, ['mfa-enroll-claim', 'mfa-enroll-epoch'], true)) {
            return $this->competeMfaEnrollment($kind, $directory, $worker);
        }

        if ($kind === 'pat-epoch') {
            return $this->competePatEpoch($directory, $worker);
        }

        if (in_array($kind, ['refresh-family', 'remember-family'], true)) {
            return $this->competeFamily($kind, $directory, $worker, $now);
        }

        $current = match ($kind) {
            'reset' => $this->store('reset')->find('source'),
            'email' => $this->store('email')->find('source'),
            'refresh' => $this->store('refresh')->find('source'),
            'remember' => $this->store('remember')->find('source'),
            'session' => $this->store('session')->find('source'),
            'passkey' => $this->store('passkey')->findByCredentialId('credential'),
            default => throw new RuntimeException('Unknown auth contention subject.'),
        };
        if ($current === null) {
            throw new RuntimeException('Missing auth contention source record.');
        }
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');

        return $this->apply($kind, $current, $worker, $now);
    }

    /**
     * @return ($kind is 'reset' ? DBLayerPasswordResetStore : ($kind is 'email' ? DBLayerEmailVerificationStore : ($kind is 'refresh' ? DBLayerRefreshTokenStore : ($kind is 'remember' ? DBLayerRememberTokenStore : ($kind is 'session' ? DBLayerSessionStore : DBLayerPasskeyCredentialStore)))))
     */
    public function store(string $kind): DBLayerPasswordResetStore|DBLayerEmailVerificationStore|DBLayerRefreshTokenStore|DBLayerRememberTokenStore|DBLayerSessionStore|DBLayerPasskeyCredentialStore
    {
        $clock = new SystemClock();

        return match ($kind) {
            'reset' => new DBLayerPasswordResetStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $this->factory]), $this->tables, $clock),
            'email' => new DBLayerEmailVerificationStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $this->factory]), $this->tables, $clock),
            'refresh' => new DBLayerRefreshTokenStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $this->factory]), $this->tables, $clock),
            'remember' => new DBLayerRememberTokenStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $this->factory]), $this->tables, $clock),
            'session' => new DBLayerSessionStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $this->factory]), $this->tables),
            'passkey' => new DBLayerPasskeyCredentialStore(new \Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer([\Infocyph\Foundation\Database\DBLayerFactory::class => $this->factory]), $this->tables, $clock),
            default => throw new RuntimeException('Unknown auth contention subject.'),
        };
    }

    /** @throws \RuntimeException */
    private function apply(
        string $kind,
        PasswordResetRequest|EmailVerificationRequest|RefreshTokenRecord|RememberTokenRecord|AuthSession|PasskeyCredential $current,
        string $worker,
        int $now,
    ): bool {
        return match ($kind) {
            'reset' => $this->store('reset')->consumeAndApply('source', fn() => $this->changePassword($worker)),
            'email' => $this->store('email')->consumeAndApply('source', fn() => $this->changePassword($worker)),
            'refresh' => $current instanceof RefreshTokenRecord
                ? $this->store('refresh')->rotateIfActive($current, self::token('refresh', $worker, $now))
                : throw new RuntimeException('Unexpected refresh source record.'),
            'remember' => $current instanceof RememberTokenRecord
                ? $this->store('remember')->rotateIfActive($current, self::token('remember', $worker, $now))
                : throw new RuntimeException('Unexpected remember source record.'),
            'session' => $current instanceof AuthSession
                ? $this->store('session')->rotate($current, new AuthSession($worker, 'owner', null, $now, $now, $now + 300, securityEpoch: $current->securityEpoch), $now, new DBLayerAccountStore(new RuntimeStateContainer([DBLayerFactory::class => $this->factory]), $this->tables))
                : throw new RuntimeException('Unexpected session source record.'),
            'passkey' => $current instanceof PasskeyCredential
                ? $this->store('passkey')->compareAndSwap($current, $current->revokedAt($now))
                : throw new RuntimeException('Unexpected passkey source record.'),
            default => throw new RuntimeException('Unknown auth contention subject.'),
        };
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\QueryException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\SecurityException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    private function changePassword(string $worker): void
    {
        $this->factory->connection()->table($this->tables->accounts())
            ->where('id', '=', 'owner')->update(['password_hash' => $worker]);
    }

    /** @throws \Throwable */
    private function competeFamily(string $kind, string $directory, string $worker, int $now): bool
    {
        $store = $kind === 'refresh-family' ? $this->store('refresh') : $this->store('remember');
        $current = $store->find('family-source');
        if ($current === null) {
            throw new RuntimeException('Missing family contention source record.');
        }
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        if ($worker === 'second') {
            $store->revokeFamily('revocation-race');

            return true;
        }

        return match (true) {
            $current instanceof RefreshTokenRecord => $this->store('refresh')->rotateIfActive($current, self::token('refresh', 'family-first', $now, 'revocation-race')),
            $current instanceof RememberTokenRecord => $this->store('remember')->rotateIfActive($current, self::token('remember', 'family-first', $now, 'revocation-race')),
        };
    }

    /** @throws \Throwable */
    private function competeLoginLock(string $kind, string $directory, string $worker, int $now): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $accounts = new DBLayerAccountStore($services, $this->tables);
        $locks = new DBLayerLockoutStore($services, $this->tables, new SystemClock());
        $sessions = $this->store('session');
        $expected = $accounts->findById($kind);
        if ($expected === null) {
            throw new RuntimeException('Missing login contention account.');
        }
        // Both processes have observed the original account before admission.
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        if ($worker === 'second') {
            if ($kind === 'login-first-lock') {
                self::waitFor($directory . '/done-first');
            }
            $locks->lock($kind, LockoutReason::TOO_MANY_LOGIN_ATTEMPTS);
            touch($directory . '/done-second');

            return true;
        }
        if ($kind === 'login-lock-first') {
            self::waitFor($directory . '/done-second');
        }
        $session = new AuthSession($kind, $kind, null, $now, $now, $now + 300, securityEpoch: $expected->securityEpoch());
        $accepted = $accounts->commitLogin($expected, $session, $sessions, $locks, 'rehash');
        touch($directory . '/done-first');

        return $accepted;
    }

    /** @throws \Throwable */
    private function competeLockoutBudget(string $kind, string $directory, string $worker): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $locks = new DBLayerLockoutStore($services, $this->tables, new SystemClock());
        $policy = new \Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig(maxLoginFailures: $kind === 'lockout-budget-race' ? 2 : 1);
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        if ($kind === 'lockout-unlock-race' && $worker === 'second') {
            $locks->unlock($kind);

            return true;
        }

        return $locks->recordFailure($kind, LockoutReason::TOO_MANY_LOGIN_ATTEMPTS, $policy)->successful();
    }

    /** @throws \Throwable */
    private function competeLockoutDuration(string $kind, string $directory, string $worker): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $locks = new DBLayerLockoutStore($services, $this->tables, new SystemClock());
        $deadline = match (true) {
            $worker === 'second' => self::LOCKOUT_RACE_DEADLINE - 100,
            $kind === 'lockout-indefinite-race' => null,
            default => self::LOCKOUT_RACE_DEADLINE,
        };
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        $locks->lock($kind, $worker === 'first' ? LockoutReason::ADMINISTRATIVE : LockoutReason::TOO_MANY_LOGIN_ATTEMPTS, $deadline);

        return true;
    }

    /** @throws \Throwable */
    private function competeSessionEpoch(string $kind, string $directory, string $worker, int $now): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $accounts = new DBLayerAccountStore($services, $this->tables);
        $sessions = $this->store('session');
        $expected = $accounts->findById($kind);
        if ($expected === null) {
            throw new RuntimeException('Missing session epoch contention account.');
        }

        $current = $sessions->find($kind . '-source');
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');

        if ($worker === 'second') {
            $accounts->updatePasswordHash($kind, 'reset');

            return true;
        }

        $replacement = new AuthSession($kind . '-replacement', $kind, null, $now, $now, $now + 300, securityEpoch: $expected->securityEpoch());
        if ($kind === 'login-reset-race') {
            $locks = new DBLayerLockoutStore($services, $this->tables, new SystemClock());

            return $accounts->commitLogin($expected, $replacement, $sessions, $locks, 'rehash');
        }

        if ($current === null) {
            throw new RuntimeException('Missing session rotation source.');
        }

        return $sessions->rotate($current, $replacement, $now, $accounts);
    }

    /** @throws \Throwable */
    private function competeMfaEnrollment(string $kind, string $directory, string $worker): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $accounts = new DBLayerAccountStore($services, $this->tables);
        $factors = new DBLayerMfaFactorStore($services, $this->tables);
        $recovery = new OtpRecoveryCodeService(new OtpRecoveryCodeStore($factors), str_repeat('k', 32));
        $expected = $accounts->findById($kind);
        if ($expected === null) {
            throw new RuntimeException('Missing MFA enrollment contention account.');
        }

        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        if ($kind === 'mfa-enroll-epoch' && $worker === 'second') {
            $accounts->updatePasswordHash($kind, 'reset');

            return true;
        }

        $factor = new MfaFactor($kind . '-primary', $kind, 'totp', $worker, false, 100);
        $result = $factors->enrollForAccount($factor, $expected->securityEpoch(), $accounts, $recovery, 2);
        if ($kind !== 'mfa-enroll-claim') {
            return $result->successful();
        }

        touch($directory . '/done-' . $worker);
        if (!$result->successful()) {
            return false;
        }

        self::waitFor($directory . '/done-' . ($worker === 'first' ? 'second' : 'first'));
        if (!isset($result->recoveryCodes[0]) || !$recovery->verify($kind, $result->recoveryCodes[0], $expected->securityEpoch())->verified) {
            throw new RuntimeException('Winning enrollment recovery generation did not survive the competing claim.');
        }

        return true;
    }

    /** @throws \Throwable */
    private function competeOAuthEpoch(string $kind, string $directory, string $worker): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        if ($worker === 'second') {
            new DBLayerAccountStore($services, $this->tables)->updatePasswordHash($kind, 'reset');

            return true;
        }

        if ($kind === 'oauth-code-epoch') {
            $status = new DBLayerEpicryptAuthorizationCodeStore($services, $this->tables)->consume(self::oauthEpochCode(), 1_700_000_003);

            return match ($status) {
                AuthorizationCodeConsumeStatus::CONSUMED => true,
                AuthorizationCodeConsumeStatus::INVALID => false,
                default => throw new RuntimeException('Unexpected OAuth code contention result.'),
            };
        }
        $status = new DBLayerEpicryptRefreshTokenStore($services, $this->tables)->rotate(self::oauthEpochRefresh(), self::oauthEpochRefresh(true), 'client', null, 1_700_000_003);

        return match ($status) {
            RefreshTokenRotationStatus::ROTATED => true,
            RefreshTokenRotationStatus::REVOKED => false,
            default => throw new RuntimeException('Unexpected OAuth refresh contention result.'),
        };
    }

    /** @throws \Throwable */
    private function competePatEpoch(string $directory, string $worker): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $accounts = new DBLayerAccountStore($services, $this->tables);
        $store = new DBLayerEpicryptPersonalAccessTokenStore($services, $this->tables);
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');
        if ($worker === 'first') {
            return $store->bindAccountEpoch(self::patEpochRecord(), 1, $accounts);
        }

        $accounts->updatePasswordHash('pat-race-owner', 'reset');

        return true;
    }

    /** @throws \Throwable */
    private function competeRequestEpoch(string $kind, string $directory, string $worker, int $now): bool
    {
        $services = new RuntimeStateContainer([DBLayerFactory::class => $this->factory]);
        $accounts = new DBLayerAccountStore($services, $this->tables);
        $store = $kind === 'reset-epoch' || ($kind === 'verification-reset-epoch' && $worker === 'second')
            ? $this->store('reset') : $this->store('email');
        $request = $store->find($kind . '-' . $worker);
        if ($request === null) {
            throw new RuntimeException('Missing epoch-bound authentication request.');
        }
        touch($directory . '/ready-' . $worker);
        self::waitFor($directory . '/start');

        return match (true) {
            $store instanceof DBLayerPasswordResetStore && $request instanceof PasswordResetRequest => $store->consumeAtEpoch($request, 1, 'reset-' . $worker, $accounts),
            $store instanceof DBLayerEmailVerificationStore && $request instanceof EmailVerificationRequest => $store->consumeAtEpoch($request, 1, $now, $accounts),
            default => throw new RuntimeException('Unexpected epoch-bound authentication request.'),
        };
    }
}
