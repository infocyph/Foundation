<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeStore;
use Infocyph\Foundation\Auth\AuthServices;
use Infocyph\Foundation\Auth\Mfa\MfaFactor;
use Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface;
use Infocyph\Foundation\Auth\Mfa\MfaFactorType;
use Infocyph\Foundation\Auth\Support\InMemoryMfaFactorStore;
use Infocyph\Foundation\Foundation;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Webrick\Runtime\Http\RuntimeRequestContext;

it('preserves recovery-code tombstones and winner-only CAS across competing consumers', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $racing = new class($factors) implements MfaFactorCompareAndSwapStoreInterface {
        public ?Closure $beforeUpdate = null;

        public function __construct(private InMemoryMfaFactorStore $factors) {}

        #[\Override]
        public function compareAndSwap(?MfaFactor $expected, MfaFactor $updated): bool
        {
            if ($expected !== null && $this->beforeUpdate !== null) {
                $action = $this->beforeUpdate;
                $this->beforeUpdate = null;
                $action();
            }

            return $this->factors->compareAndSwap($expected, $updated);
        }

        #[\Override]
        public function findFactor(string $accountId, string $factorId): ?MfaFactor
        {
            return $this->factors->findFactor($accountId, $factorId);
        }

        /** @throws \LogicException */
        #[\Override]
        public function findForAccount(string $accountId): array
        {
            throw new LogicException('Recovery storage must not enumerate account factors: ' . $accountId);
        }

        #[\Override]
        public function remove(MfaFactor $expected): bool
        {
            return $this->factors->remove($expected);
        }

        /** @throws \LogicException */
        #[\Override]
        public function save(MfaFactor $factor): void
        {
            $this->factors->save($factor);
        }
    };

    $codes = new OtpRecoveryCodeStore($racing);
    $issuedAt = new DateTimeImmutable('@1700000000');
    $first = hash('sha256', 'recovery-first');
    $second = hash('sha256', 'recovery-second');
    $replacement = hash('sha256', 'replacement-generation');
    expect($codes->replace('account:alpha', [$first, $second], $issuedAt))->toMatchArray([
        'total' => 2, 'remaining' => 2,
    ]);
    expect($codes->replace('account:beta', [$first], $issuedAt))->toMatchArray([
        'total' => 1, 'remaining' => 1,
    ]);

    $racing->beforeUpdate = static function () use ($codes, $first, $issuedAt): void {
        expect($codes->consume('account:alpha', $first, $issuedAt))->toMatchArray([
            'consumed' => true, 'total' => 2, 'remaining' => 1,
        ]);
    };
    // The interleaved winner commits first. The stale loser must retry, see
    // the consumed digest and report failure without losing the other code.
    expect($codes->consume('account:alpha', $first, $issuedAt))->toMatchArray([
        'consumed' => false, 'total' => 2, 'remaining' => 1,
    ]);
    expect($codes->consume('account:alpha', $second, $issuedAt))->toMatchArray([
        'consumed' => true, 'total' => 2, 'remaining' => 0,
    ]);
    expect($codes->consume('account:alpha', $second, $issuedAt))->toMatchArray([
        'consumed' => false, 'total' => 2, 'remaining' => 0,
    ]);
    expect($codes->metadata('account:alpha'))->toMatchArray(['total' => 2, 'remaining' => 0])
        ->and($factors->findForAccount('alpha'))->toHaveCount(1)
        ->and($codes->metadata('account:beta'))->toMatchArray(['total' => 1, 'remaining' => 1]);

    $codes->replace('account:alpha', [$replacement], $issuedAt);
    expect($codes->consume('account:alpha', $first, $issuedAt)['consumed'])->toBeFalse()
        ->and($codes->consume('account:alpha', $second, $issuedAt)['consumed'])->toBeFalse()
        ->and($codes->consume('account:beta', $first, $issuedAt)['consumed'])->toBeTrue();

    $runtime = RuntimeContext::standalone();
    $request = RequestContext::create($runtime);
    try {
        $committed = CacheRunwire::share(
            $request,
            null,
            static function () use ($codes, $replacement, $issuedAt, $request): array {
                $result = $codes->consume('account:alpha', $replacement, $issuedAt);
                $request->cancel(CancellationReason::HOST_CANCELLED);

                return $result;
            },
            $runtime,
        );
        expect($committed)->toMatchArray(['consumed' => true, 'remaining' => 0]);
    } finally {
        $request->complete();
    }

    expect($codes->consume('account:alpha', $replacement, $issuedAt))->toMatchArray([
        'consumed' => false, 'total' => 1, 'remaining' => 0,
    ]);
    expect($codes->metadata('account:alpha'))->toMatchArray(['total' => 1, 'remaining' => 0])
        ->and(CacheRunwire::current())->toBeNull();
});

it('preserves single-use recovery-code semantics through the selected Foundation MFA service', function (): void {
    $app = Foundation::web([
        'auth' => [
            'drivers' => ['mfa' => 'otp', 'storage' => 'memory'],
            'otp' => ['replay' => ['store' => 'recovery-state']],
        ],
        'cache' => [
            'default' => 'recovery-state',
            'stores' => [
                'recovery-state' => [
                    'driver' => 'memory',
                    'namespace' => 'foundation-recovery-' . bin2hex(random_bytes(8)),
                    'fail_open' => false,
                    'security' => ['integrity_key' => 'foundation-recovery-test-key'],
                ],
            ],
        ],
    ])->boot();

    $app->container()->withinScope(RuntimeRequestContext::REQUEST_SCOPE, static function () use ($app): void {
        $mfa = $app->make(AuthServices::class)->mfa();
        $app->make(\Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface::class)->save(new \Infocyph\Foundation\Auth\Account\Account('recovery-owner', 'recovery@example.test'));
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $enrolled = $mfa->enrollFactor(
            'recovery-owner',
            MfaFactorType::HOTP,
            'Primary token',
            ['otp' => ['secret' => $secret, 'counter' => 0, 'digits' => 6]],
            enabled: true,
            recoveryCodeCount: 2,
        );
        expect($enrolled->successful())->toBeTrue()
            ->and($enrolled->recoveryCodes)->toHaveCount(2);

        if (!isset($enrolled->recoveryCodes[0], $enrolled->recoveryCodes[1])) {
            throw new RuntimeException('Expected two recovery codes from enrollment.');
        }
        [$first, $second] = $enrolled->recoveryCodes;
        expect($mfa->verifyRecoveryCode('recovery-owner', $first)->successful())->toBeTrue()
            ->and($mfa->verifyRecoveryCode('recovery-owner', $first)->successful())->toBeFalse()
            ->and($mfa->verifyRecoveryCode('another-account', $second)->successful())->toBeFalse()
            ->and($mfa->verifyRecoveryCode('recovery-owner', $second)->successful())->toBeTrue()
            ->and($mfa->verifyRecoveryCode('recovery-owner', $second)->successful())->toBeFalse();

        $regenerated = $mfa->enrollFactor(
            'recovery-owner',
            MfaFactorType::HOTP,
            'Replacement token',
            ['otp' => ['secret' => $secret, 'counter' => 0, 'digits' => 6]],
            enabled: true,
            recoveryCodeCount: 1,
        );
        expect($regenerated->recoveryCodes)->toHaveCount(1)
            ->and($mfa->verifyRecoveryCode('recovery-owner', $first)->successful())->toBeFalse()
            ->and($mfa->verifyRecoveryCode('recovery-owner', $regenerated->recoveryCodes[0])->successful())->toBeTrue();
    });
});

it('distinguishes malformed persisted OTP digests from a legitimately exhausted generation', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $codes = new OtpRecoveryCodeStore($factors);
    $issued = new DateTimeImmutable('@1700000000');
    $digest = hash('sha256', 'recovery-code');
    $codes->replace('account:owner', [$digest], $issued);
    $factor = $factors->findForAccount('owner')[0];
    expect($factors->compareAndSwap($factor, $factor->withMetadata([
        'otp_recovery' => ['hashes' => null, 'total' => 1, 'issued_at' => $issued->getTimestamp()],
    ])))->toBeTrue();

    expect(fn() => $codes->metadata('account:owner'))->toThrow(RuntimeException::class, 'digests are malformed')
        ->and(fn() => $codes->consume('account:owner', $digest, $issued))->toThrow(RuntimeException::class, 'digests are malformed');

    $codes->replace('account:owner', [$digest], $issued);
    expect($codes->consume('account:owner', $digest, $issued)['consumed'])->toBeTrue()
        ->and($codes->metadata('account:owner'))->toMatchArray(['total' => 1, 'remaining' => 0]);
});

it('preserves exact immutable MFA identities during in-memory compare-and-swap', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $factor = new MfaFactor('factor-1', 'owner', 'totp', 'first', false, 100);
    $foreign = new MfaFactor($factor->id, 'other', $factor->type, $factor->label, false, 100);
    $changedType = new MfaFactor($factor->id, 'owner', 'hotp', $factor->label, true, 100, revision: 1);
    $changedCreatedAt = new MfaFactor($factor->id, 'owner', $factor->type, $factor->label, true, 101, revision: 1);

    expect($factors->compareAndSwap(null, $factor))->toBeTrue()
        ->and($factors->compareAndSwap($factor, $foreign->activated()))->toBeFalse()
        ->and($factors->compareAndSwap($foreign, $foreign->activated()))->toBeFalse()
        ->and($factors->compareAndSwap($factor, $changedType))->toBeFalse()
        ->and($factors->compareAndSwap($factor, $changedCreatedAt))->toBeFalse()
        ->and($factors->findFactor('owner', $factor->id))->toBe($factor)
        ->and($factors->findFactor('OWNER', $factor->id))->toBeNull()
        ->and($factors->compareAndSwap($factor, $factor->activated()))->toBeTrue();
    expect(fn() => $factors->save($factor))->toThrow(\LogicException::class)
        ->and($factors->findFactor('owner', $factor->id)?->revision)->toBe(1)
        ->and($factors->remove($factor))->toBeFalse()
        ->and($factors->remove($foreign->activated()))->toBeFalse()
        ->and($factors->remove($factor->activated()))->toBeTrue()
        ->and($factors->remove($factor->activated()))->toBeFalse()
        ->and($factors->findFactor('owner', $factor->id))->toBeNull()
        ->and($factors->compareAndSwap(null, $factor))->toBeFalse()
        ->and(fn() => $factors->save($factor))->toThrow(LogicException::class);
});

it('rejects invalid recovery timestamps and reserved factor identity without mutation', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $codes = new OtpRecoveryCodeStore($factors);
    $issued = new DateTimeImmutable('@1700000000');
    $invalid = new DateTimeImmutable('@-1');
    $digest = hash('sha256', 'recovery-code');
    $codes->replace('account:owner', [$digest], $issued);
    $id = 'otp-recovery-' . hash('sha256', 'owner');
    $original = $factors->findFactor('owner', $id);
    expect(fn() => $codes->replace('account:owner', [$digest], $invalid))->toThrow(RuntimeException::class, 'issuance timestamp')
        ->and(fn() => $codes->consume('account:owner', $digest, $invalid))->toThrow(RuntimeException::class, 'use timestamp')
        ->and($factors->findFactor('owner', $id))->toBe($original);

    $wrong = new MfaFactor($id, 'owner', MfaFactorType::TOTP->value, 'wrong', false, 100);
    $factors = new InMemoryMfaFactorStore();
    $factors->save($wrong);
    $codes = new OtpRecoveryCodeStore($factors);
    expect(fn() => $codes->metadata('account:owner'))->toThrow(RuntimeException::class, 'factor identity')
        ->and(fn() => $codes->replace('account:owner', [$digest], $issued))->toThrow(RuntimeException::class, 'factor identity')
        ->and(fn() => $codes->consume('account:owner', $digest, $issued))->toThrow(RuntimeException::class, 'factor identity')
        ->and($factors->findFactor('owner', $id))->toBe($wrong);
});

it('rejects oversized recovery generations without replacing valid recovery state', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $codes = new OtpRecoveryCodeStore($factors);
    $issued = new DateTimeImmutable('@1700000000');
    $digest = hash('sha256', 'valid-recovery');
    $codes->replace('account:owner', [$digest], $issued);
    $oversized = array_map(static fn(int $index): string => hash('sha256', (string) $index), range(1, 101));
    expect(fn() => $codes->replace('account:owner', $oversized, $issued))->toThrow(RuntimeException::class, 'supported code count')
        ->and($codes->metadata('account:owner'))->toMatchArray(['total' => 1, 'remaining' => 1])
        ->and($codes->consume('account:owner', $digest, $issued)['consumed'])->toBeTrue();
});

it('binds native recovery codes to an account epoch without creating extra factor identities', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $service = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService(
        new OtpRecoveryCodeStore($factors),
        str_repeat('k', 32),
    );
    expect($service->usesFactorStore($factors))->toBeTrue()
        ->and($service->usesFactorStore(new InMemoryMfaFactorStore()))->toBeFalse();
    $old = $service->generate('owner:one', 1, 1)[0];
    expect($service->verify('owner:one', $old, 2)->verified)->toBeFalse()
        ->and($service->verify('owner:one', $old, 0)->verified)->toBeFalse()
        ->and($service->verify('owner:one', $old, 1)->verified)->toBeTrue();
    $fresh = $service->generate('owner:one', 1, 2)[0];
    expect(fn() => $service->generate('owner:one', 1, 1))->toThrow(RuntimeException::class, 'older account epoch')
        ->and(fn() => $service->generate('owner:one', 1, 0))->toThrow(RuntimeException::class, 'older account epoch')
        ->and($factors->findForAccount('owner:one'))->toHaveCount(1)
        ->and($service->verify('owner:one', $fresh, 1)->verified)->toBeFalse()
        ->and($service->verify('owner:one', $fresh, 2)->verified)->toBeTrue();
});

it('rolls back an unpublished in-memory primary factor if recovery generation fails', function (): void {
    $factors = new InMemoryMfaFactorStore();
    $accounts = new \Infocyph\Foundation\Auth\Support\InMemoryAccountStore();
    $accounts->save(new \Infocyph\Foundation\Auth\Account\Account('memory-enroll-owner', 'memory-enroll@example.test'));
    $store = new OtpRecoveryCodeStore($factors);
    $recovery = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService($store, str_repeat('k', 32));
    $invalid = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService($store, str_repeat('k', 32), codeLength: 5);
    $old = $recovery->generate('memory-enroll-owner', 1, 1)[0];
    $factor = new MfaFactor('memory-primary', 'memory-enroll-owner', 'totp', 'Primary', false, 100);

    expect(fn() => $factors->enrollForAccount($factor, 1, $accounts, $invalid, 1))->toThrow(InvalidArgumentException::class)
        ->and($factors->findFactor('memory-enroll-owner', $factor->id))->toBeNull()
        ->and($factors->findForAccount('memory-enroll-owner'))->toHaveCount(1)
        ->and($recovery->verify('memory-enroll-owner', $old, 1)->verified)->toBeTrue();

    $other = new \Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService(new OtpRecoveryCodeStore(new InMemoryMfaFactorStore()), str_repeat('k', 32));
    expect(fn() => $factors->enrollForAccount($factor, 1, $accounts, $other, 1))->toThrow(LogicException::class)
        ->and($factors->enrollForAccount($factor, 2, $accounts, $recovery, 1)->successful())->toBeFalse()
        ->and($factors->enrollForAccount($factor, 1, $accounts, $recovery, 1)->successful())->toBeTrue()
        ->and($factors->findForAccount('memory-enroll-owner'))->toHaveCount(2);
});

it('rejects exhausted and non-successor MFA revisions without arithmetic overflow', function (): void {
    $store = new InMemoryMfaFactorStore();
    $factor = new MfaFactor('exhausted', 'owner', 'totp', 'Primary', false, 100, revision: PHP_INT_MAX);
    $candidate = new MfaFactor('exhausted', 'owner', 'totp', 'Primary', true, 100, revision: PHP_INT_MAX);
    $store->save($factor);
    expect($candidate->matchesRevision($factor))->toBeTrue()
        ->and($candidate->isSuccessorOf($factor))->toBeFalse()
        ->and($store->compareAndSwap($factor, $candidate))->toBeFalse()
        ->and($store->findFactor('owner', 'exhausted'))->toBe($factor)
        ->and(fn() => $factor->activated())->toThrow(OverflowException::class);
});
