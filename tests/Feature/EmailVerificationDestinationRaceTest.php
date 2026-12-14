<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Feature;

use Infocyph\DBLayer\Migration\MigrationRunner;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerAccountStore;
use Infocyph\Foundation\Auth\Adapter\Uid\UidAuthIdGenerator;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationManager;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationRequest;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationStatus;
use Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailVerificationTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Security\TokenVerificationResult;
use Infocyph\Foundation\Auth\Contract\Storage\AccountStoreInterface;
use Infocyph\Foundation\Auth\Contract\Storage\EmailVerificationStoreInterface;
use Infocyph\Foundation\Auth\Support\CollectingAuthNotifier;
use Infocyph\Foundation\Auth\Support\InMemoryAccountStore;
use Infocyph\Foundation\Auth\Support\InMemoryAuditEventStore;
use Infocyph\Foundation\Auth\Support\InMemoryEmailVerificationStore;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthSchema;
use Infocyph\Foundation\Database\DBLayerFactory;
use Infocyph\Foundation\Tests\Fixtures\AuthContentionFixture;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use RuntimeException;

it('rejects an address change and restoration before atomic verification acceptance', function (): void {
    $accounts = new InMemoryAccountStore();
    $accounts->save(new Account('owner', 'account-name', AccountStatus::PENDING_VERIFICATION, metadata: [
        'email' => 'original@example.test',
    ]));
    $requests = new InMemoryEmailVerificationStore();
    $now = time();
    $requests->save(new EmailVerificationRequest('request-1', 'owner', 'original@example.test', $now, $now + 3600, context: ['security_epoch' => 1]));
    $store = new class ($requests, $accounts) implements EmailVerificationStoreInterface {
        public function __construct(
            private InMemoryEmailVerificationStore $requests,
            private InMemoryAccountStore $accounts,
        ) {}

        #[\Override]
        public function consume(string $requestId): void
        {
            $this->requests->consume($requestId);
        }

        /**
         * @throws \Infocyph\Foundation\Auth\Exception\StorageException
         * @throws \Throwable
         */
        #[\Override]
        public function consumeAndApply(string $requestId, callable $apply): bool
        {
            return $this->requests->consumeAndApply($requestId, $apply);
        }

        /** @throws \Throwable */
        #[\Override]
        public function consumeAtEpoch(EmailVerificationRequest $request, int $epoch, int $verifiedAt, AccountStoreInterface $accounts): bool
        {
            // Deterministic change-away/change-back between token and durable acceptance.
            $this->accounts->updateMetadata('owner', ['email' => 'changed@example.test']);
            $this->accounts->updateMetadata('owner', ['email' => 'original@example.test']);

            return $this->requests->consumeAtEpoch($request, $epoch, $verifiedAt, $accounts);
        }

        #[\Override]
        public function find(string $requestId): ?EmailVerificationRequest
        {
            return $this->requests->find($requestId);
        }

        /** @throws \LogicException */
        #[\Override]
        public function save(EmailVerificationRequest $request): void
        {
            $this->requests->save($request);
        }
    };
    $tokens = new class implements EmailVerificationTokenServiceInterface {
        #[\Override]
        public function issue(string $accountId, string $email, array $context = []): string
        {
            return $accountId . ':' . $email . ':' . count($context);
        }

        #[\Override]
        public function verify(string $token): TokenVerificationResult
        {
            return new TokenVerificationResult(
                verified: $token === 'test-token',
                subjectId: 'owner',
                claims: ['request_id' => 'request-1', 'email' => 'original@example.test', 'security_epoch' => 1],
            );
        }
    };
    $notifier = new CollectingAuthNotifier();
    $audit = new InMemoryAuditEventStore();
    $manager = new EmailVerificationManager(
        $tokens,
        $store,
        $accounts,
        $accounts,
        $notifier,
        $audit,
        new UidAuthIdGenerator(new ConfigRepository()),
    );

    $result = $manager->verify('test-token');

    expect($result->status)->toBe(EmailVerificationStatus::INVALID)
        ->and($result->code)->toBe('email_destination_untrusted')
        ->and($requests->find('request-1')?->isConsumed())->toBeFalse()
        ->and($accounts->findById('owner')?->status())->toBe(AccountStatus::PENDING_VERIFICATION)
        ->and($accounts->findById('owner')?->securityEpoch())->toBe(3)
        ->and($accounts->findById('owner')?->metadata()['verified_at'] ?? null)->toBeNull()
        ->and($audit->events())->toBeEmpty()
        ->and($notifier->notifications())->toBeEmpty();
});

it('conditionally marks a real DBLayer account verified only for its current email', function (): void {
    $database = sys_get_temp_dir() . '/foundation-email-cas-' . bin2hex(random_bytes(8)) . '.sqlite';
    $fixture = new AuthContentionFixture(['driver' => 'sqlite', 'database' => $database]);
    $connection = $fixture->factory->connection();

    try {
        new MigrationRunner(
            $connection,
            [new AuthSchema($fixture->tables)],
            table: 'foundation_email_cas_test_migrations',
        )->run();

        $store = new DBLayerAccountStore(new RuntimeStateContainer([
            DBLayerFactory::class => $fixture->factory,
        ]), $fixture->tables);
        $store->save(new Account('owner', 'username', AccountStatus::PENDING_VERIFICATION, metadata: [
            'email' => 'original@example.test',
            'theme' => 'dark',
        ]));
        $verifiedAt = time();

        expect($store->markVerifiedForEmail('missing', 'original@example.test', $verifiedAt))->toBeFalse()
            ->and($store->markVerifiedForEmail('owner', 'attacker@example.test', $verifiedAt))->toBeFalse()
            ->and($store->findById('owner')?->status())->toBe(AccountStatus::PENDING_VERIFICATION);

        $store->save(new Account('email-owner', 'email-owner@example.test', AccountStatus::PENDING_VERIFICATION));
        $connection->table($fixture->tables->accounts())->where('id', '=', 'email-owner')->update(['metadata' => null]);
        expect($store->markVerifiedForEmail('email-owner', 'EMAIL-OWNER@example.test', $verifiedAt))->toBeTrue()
            ->and($store->findById('email-owner')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($store->findById('email-owner')?->metadata()['verified_at'] ?? null)->toBe($verifiedAt);

        $store->updateMetadata('owner', ['email' => 'current@example.test', 'theme' => 'dark']);

        expect($store->markVerifiedForEmail('owner', 'original@example.test', $verifiedAt))->toBeFalse()
            ->and($store->markVerifiedForEmail('owner', 'CURRENT@example.test', $verifiedAt))->toBeTrue()
            ->and($store->findById('owner')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($store->findById('owner')?->metadata()['verified_at'] ?? null)->toBe($verifiedAt)
            ->and($store->findById('owner')?->metadata()['theme'] ?? null)->toBe('dark');
        $store->updateMetadata('owner', ['email' => 'current@example.test', 'verified_at' => $verifiedAt + 1, 'verified_email' => 'wrong@example.test']);
        expect($store->findById('owner')?->metadata()['verified_at'] ?? null)->toBe($verifiedAt)
            ->and($store->findById('owner')?->metadata()['verified_email'] ?? null)->toBe('current@example.test');
        $store->updateMetadata('owner', ['email' => 'changed@example.test', 'verified_at' => $verifiedAt, 'verified_email' => 'changed@example.test']);
        expect($store->findById('owner')?->metadata())->toBe(['email' => 'changed@example.test']);
    } finally {
        $connection->disconnect();
        foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});

it('preserves failed DBLayer verification requests and unwraps only successful rollback denials', function (): void {
    $database = sys_get_temp_dir() . '/foundation-email-rollback-' . bin2hex(random_bytes(8)) . '.sqlite';
    $fixture = new AuthContentionFixture(['driver' => 'sqlite', 'database' => $database]);
    $connection = $fixture->factory->connection();

    try {
        new MigrationRunner(
            $connection,
            [new AuthSchema($fixture->tables)],
            table: 'foundation_email_rollback_test_migrations',
        )->run();

        $requests = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEmailVerificationStore(
            new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]),
            $fixture->tables,
            new \Infocyph\Foundation\Auth\Support\SystemClock(),
        );
        $now = time();
        $requests->save(new EmailVerificationRequest('race-request', 'owner', 'owner@example.test', $now, $now + 3600));
        $denial = new \Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailDestinationChanged(
            'Verification destination changed before account mutation.',
        );

        expect(fn() => $requests->consumeAndApply('race-request', static function () use ($denial): void {
            throw $denial;
        }))->toThrow(\Infocyph\Foundation\Auth\Authentication\EmailVerification\EmailDestinationChanged::class)
            ->and($requests->find('race-request')?->isConsumed())->toBeFalse();

        expect(fn() => $requests->consumeAndApply('race-request', static function (): void {
            throw new RuntimeException('unrelated failure');
        }))->toThrow(\Infocyph\DBLayer\Exceptions\TransactionException::class)
            ->and($requests->find('race-request')?->isConsumed())->toBeFalse();
    } finally {
        $connection->disconnect();
        foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});

it('rejects old email verification epochs and consumes only a fresh matching native request', function (): void {
    $database = sys_get_temp_dir() . '/foundation-email-epoch-' . bin2hex(random_bytes(8)) . '.sqlite';
    $fixture = new AuthContentionFixture(['driver' => 'sqlite', 'database' => $database]);
    $connection = $fixture->factory->connection();

    try {
        new MigrationRunner(
            $connection,
            [new AuthSchema($fixture->tables)],
            table: 'foundation_email_epoch_test_migrations',
        )->run();
        $services = new RuntimeStateContainer([DBLayerFactory::class => $fixture->factory]);
        $accounts = new DBLayerAccountStore($services, $fixture->tables);
        $requests = new \Infocyph\Foundation\Auth\Adapter\DBLayer\DBLayerEmailVerificationStore(
            $services,
            $fixture->tables,
            new \Infocyph\Foundation\Auth\Support\SystemClock(),
        );
        $accounts->save(new Account('epoch-owner', 'username', AccountStatus::PENDING_VERIFICATION, metadata: ['email' => 'owner@example.test']));
        $now = time();
        $old = new EmailVerificationRequest('old-epoch', 'epoch-owner', 'owner@example.test', $now, $now + 300, context: ['security_epoch' => 1]);
        $requests->save($old);
        $accounts->updateMetadata('epoch-owner', ['email' => 'other@example.test']);
        $accounts->updateMetadata('epoch-owner', ['email' => 'owner@example.test']);
        expect($requests->consumeAtEpoch($old, 1, $now, $accounts))->toBeFalse()
            ->and($requests->find($old->id)?->isConsumed())->toBeFalse();
        $fresh = new EmailVerificationRequest('fresh-epoch', 'epoch-owner', 'owner@example.test', $now, $now + 300, context: ['security_epoch' => 3]);
        $requests->save($fresh);
        expect($requests->consumeAtEpoch($fresh, 3, $now, $accounts))->toBeTrue()
            ->and($requests->find($fresh->id)?->isConsumed())->toBeTrue()
            ->and($accounts->findById('epoch-owner')?->status())->toBe(AccountStatus::ACTIVE)
            ->and($accounts->findById('epoch-owner')?->securityEpoch())->toBe(4);
    } finally {
        $connection->disconnect();
        foreach ([$database, $database . '-wal', $database . '-shm'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
});
