<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\Epicrypt\DataProtection\StringProtector;
use Infocyph\Foundation\Auth\Adapter\DBLayer\{
    DBLayerAccountStore,
    DBLayerAuditEventStore,
    DBLayerDeviceStore,
    DBLayerEmailVerificationStore,
    DBLayerGrantStore,
    DBLayerLockoutStore,
    DBLayerMfaFactorStore,
    DBLayerPasskeyCredentialStore,
    DBLayerPasswordResetStore,
    DBLayerPermissionStore,
    DBLayerRefreshTokenStore,
    DBLayerRememberTokenStore,
    DBLayerRoleStore,
    DBLayerSessionStore
};
use Infocyph\Foundation\Auth\Adapter\Epicrypt\MfaSecretProtector;
use Infocyph\Foundation\Auth\Audit\AuthEvent;
use Infocyph\Foundation\Auth\Authorization\Grant\GrantStoreInterface;
use Infocyph\Foundation\Auth\Authorization\Permission\{PermissionAssignmentStoreInterface, PermissionStoreInterface};
use Infocyph\Foundation\Auth\Authorization\Role\{RoleAssignmentStoreInterface, RoleStoreInterface};
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\{
    AccountProviderInterface,
    AccountStoreInterface,
    AuditEventStoreInterface,
    EmailVerificationStoreInterface,
    LockoutStoreInterface,
    PasswordResetStoreInterface,
    RefreshTokenStoreInterface,
    RememberTokenStoreInterface,
    SessionStoreInterface
};
use Infocyph\Foundation\Auth\Device\DeviceStoreInterface;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthMfaDriver;
use Infocyph\Foundation\Auth\Driver\AuthStorageDriver;
use Infocyph\Foundation\Auth\Mfa\{MfaEnrollmentStoreInterface, MfaFactorCompareAndSwapStoreInterface, MfaFactorStoreInterface};
use Infocyph\Foundation\Auth\Passkey\{
    PasskeyCredentialCompareAndSwapStoreInterface,
    PasskeyCredentialStoreInterface
};
use Infocyph\Foundation\Auth\Support\{
    ForwardingAuditEventStore,
    InMemoryAccountStore,
    InMemoryAuditEventStore,
    InMemoryDeviceStore,
    InMemoryEmailVerificationStore,
    InMemoryGrantStore,
    InMemoryLockoutStore,
    InMemoryMfaFactorStore,
    InMemoryPasskeyCredentialStore,
    InMemoryPasswordResetStore,
    InMemoryPermissionStore,
    InMemoryRefreshTokenStore,
    InMemoryRememberTokenStore,
    InMemoryRoleStore,
    InMemorySessionStore
};
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class AuthStoreRegistrar extends AbstractAuthRegistrar
{
    private const string AUDIT_STORAGE = 'foundation.auth.audit.storage';

    public static function forwardingAuditStore(
        AuditEventStoreInterface $storage,
        EventDispatcherInterface $dispatcher,
    ): AuditEventStoreInterface {
        return new ForwardingAuditEventStore(
            $storage,
            static function (AuthEvent $event) use ($dispatcher): void {
                $dispatcher->dispatch($event);
            },
        );
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    public function register(AuthDriverResolver $drivers): void
    {
        if ($drivers->storage() === AuthStorageDriver::DATABASE) {
            $this->requirePackage(Connection::class, 'infocyph/dblayer', 'data.database');
            $this->registerDBLayerStores($drivers->mfa() === AuthMfaDriver::OTP);

            return;
        }
        $this->registerMemoryStores();
    }

    private function authConnection(): ?string
    {
        $default = $this->config->get('database.default');

        return is_string($default) && $default !== '' ? $default : null;
    }

    /**
     * @param class-string $storeClass
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function bindClockedDbStore(string $id, string $storeClass, ?string $connection): void
    {
        $this->recipe($id, $storeClass, [
            $this->ref(ContainerInterface::class),
            $this->ref(AuthTables::class),
            $this->ref(ClockInterface::class),
            $connection,
        ]);
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    private function bindMfaDbStore(?string $connection, bool $protectSecrets): void
    {
        $arguments = [
            $this->ref(ContainerInterface::class),
            $this->ref(AuthTables::class),
            $connection,
        ];

        if ($protectSecrets) {
            $this->requirePackage(StringProtector::class, 'infocyph/epicrypt', 'security.crypto');
            $this->staticRecipe(
                MfaSecretProtector::class,
                AuthMfaRegistrar::class,
                'secretProtector',
                [$this->ref(ConfigRepository::class)],
            );
            $arguments[] = $this->ref(MfaSecretProtector::class);
        }

        $this->recipe(
            MfaEnrollmentStoreInterface::class,
            DBLayerMfaFactorStore::class,
            $arguments,
        );
    }

    /**
     * @param class-string $storeClass
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function bindPlainDbStore(string $id, string $storeClass, ?string $connection): void
    {
        $this->recipe($id, $storeClass, [
            $this->ref(ContainerInterface::class),
            $this->ref(AuthTables::class),
            $connection,
        ]);
    }

    /** @return array<string, class-string> */
    private function clockedDbStores(): array
    {
        return [
            PasswordResetStoreInterface::class => DBLayerPasswordResetStore::class,
            EmailVerificationStoreInterface::class => DBLayerEmailVerificationStore::class,
            RememberTokenStoreInterface::class => DBLayerRememberTokenStore::class,
            RefreshTokenStoreInterface::class => DBLayerRefreshTokenStore::class,
            PasskeyCredentialCompareAndSwapStoreInterface::class => DBLayerPasskeyCredentialStore::class,
            RoleStoreInterface::class => DBLayerRoleStore::class,
            PermissionStoreInterface::class => DBLayerPermissionStore::class,
            GrantStoreInterface::class => DBLayerGrantStore::class,
            DeviceStoreInterface::class => DBLayerDeviceStore::class,
            LockoutStoreInterface::class => DBLayerLockoutStore::class,
        ];
    }

    /** @return array<string, class-string> */
    private function clockedMemoryStores(): array
    {
        return [
            GrantStoreInterface::class => InMemoryGrantStore::class,
            LockoutStoreInterface::class => InMemoryLockoutStore::class,
        ];
    }

    /** @return array<string, class-string> */
    private function plainDbStores(): array
    {
        return [
            AccountStoreInterface::class => DBLayerAccountStore::class,
            SessionStoreInterface::class => DBLayerSessionStore::class,
            self::AUDIT_STORAGE => DBLayerAuditEventStore::class,
        ];
    }

    /** @return array<string, class-string> */
    private function plainMemoryStores(): array
    {
        return [
            AccountStoreInterface::class => InMemoryAccountStore::class,
            SessionStoreInterface::class => InMemorySessionStore::class,
            PasswordResetStoreInterface::class => InMemoryPasswordResetStore::class,
            EmailVerificationStoreInterface::class => InMemoryEmailVerificationStore::class,
            RememberTokenStoreInterface::class => InMemoryRememberTokenStore::class,
            RefreshTokenStoreInterface::class => InMemoryRefreshTokenStore::class,
            MfaEnrollmentStoreInterface::class => InMemoryMfaFactorStore::class,
            PasskeyCredentialCompareAndSwapStoreInterface::class => InMemoryPasskeyCredentialStore::class,
            RoleStoreInterface::class => InMemoryRoleStore::class,
            PermissionStoreInterface::class => InMemoryPermissionStore::class,
            DeviceStoreInterface::class => InMemoryDeviceStore::class,
            self::AUDIT_STORAGE => InMemoryAuditEventStore::class,
        ];
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerDBLayerStores(bool $protectMfaSecrets): void
    {
        $connection = $this->authConnection();

        foreach ($this->plainDbStores() as $id => $storeClass) {
            $this->bindPlainDbStore($id, $storeClass, $connection);
        }
        $this->bindMfaDbStore($connection, $protectMfaSecrets);
        foreach ($this->clockedDbStores() as $id => $storeClass) {
            $this->bindClockedDbStore($id, $storeClass, $connection);
        }

        $this->registerStoreAliases();
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerMemoryStores(): void
    {
        foreach ($this->plainMemoryStores() as $id => $storeClass) {
            $this->recipe($id, $storeClass);
        }
        foreach ($this->clockedMemoryStores() as $id => $storeClass) {
            $this->recipe($id, $storeClass, [$this->ref(ClockInterface::class)]);
        }

        $this->registerStoreAliases();
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerStoreAliases(): void
    {
        if ($this->boolConfig('messaging.forward_auth_events', false)) {
            $this->staticRecipe(
                AuditEventStoreInterface::class,
                self::class,
                'forwardingAuditStore',
                [
                    $this->ref(self::AUDIT_STORAGE),
                    $this->ref(EventDispatcherInterface::class),
                ],
            );
        } else {
            $this->alias(AuditEventStoreInterface::class, self::AUDIT_STORAGE);
        }

        $this->alias(AccountProviderInterface::class, AccountStoreInterface::class);
        $this->alias(MfaFactorCompareAndSwapStoreInterface::class, MfaEnrollmentStoreInterface::class);
        $this->alias(MfaFactorStoreInterface::class, MfaEnrollmentStoreInterface::class);
        $this->alias(PasskeyCredentialStoreInterface::class, PasskeyCredentialCompareAndSwapStoreInterface::class);
        $this->alias(RoleAssignmentStoreInterface::class, RoleStoreInterface::class);
        $this->alias(PermissionAssignmentStoreInterface::class, PermissionStoreInterface::class);
    }
}
