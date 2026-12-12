<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\CacheLayer\Cache\AuthenticationStateCacheInterface;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpPasskeyService;
use Infocyph\Foundation\Auth\Adapter\WebAuthn\WebAuthnConfigResolver;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthPasskeyDriver;
use Infocyph\Foundation\Auth\Passkey\PasskeyCredentialStoreInterface;
use Infocyph\Foundation\Auth\Passkey\PasskeyServiceInterface;
use Infocyph\Foundation\Auth\Support\DisabledPasskeyService;
use Infocyph\Foundation\Auth\Support\InMemoryPasskeyService;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\OTP\Passkey;
use Webauthn\PublicKeyCredential;

final readonly class AuthPasskeyRegistrar extends AbstractAuthRegistrar
{
    /**
     * @api InterMix generated runtime factory entrypoint.
     *
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public static function passkey(
        WebAuthnConfigResolver $config,
        CacheManager $cache,
        ?string $storeName,
    ): Passkey {
        $resolved = $config->resolve();
        $store = $cache->store($storeName);

        if (!$store instanceof AuthenticationStateCacheInterface) {
            throw new \LogicException(
                'OTP Passkey ceremony state requires a CacheLayer AuthenticationStateCacheInterface store.',
            );
        }

        return new Passkey(
            cache: $store,
            rpId: (string) $resolved->rpId,
            allowedOrigins: [(string) $resolved->origin],
            ttlSeconds: $resolved->challengeTtl,
            allowSubdomains: $resolved->allowSubdomains,
        );
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public function register(AuthDriverResolver $drivers): void
    {
        $driver = $drivers->passkey();

        if ($driver === AuthPasskeyDriver::DISABLED) {
            $this->recipe(PasskeyServiceInterface::class, DisabledPasskeyService::class);

            return;
        }

        if ($driver === AuthPasskeyDriver::WEBAUTHN) {
            $this->requirePackage(Passkey::class, 'infocyph/otp', 'security.passkey');
            $this->requirePackage(PublicKeyCredential::class, 'web-auth/webauthn-lib', 'security.passkey');
            $this->recipe(WebAuthnConfigResolver::class, WebAuthnConfigResolver::class, [
                $this->ref(ConfigRepository::class),
            ]);

            $configured = $this->config->get('auth.passkey.state.store');
            $storeName = is_string($configured) && trim($configured) !== '' ? trim($configured) : null;

            $this->staticRecipe(
                Passkey::class,
                self::class,
                'passkey',
                [
                    $this->ref(WebAuthnConfigResolver::class),
                    $this->ref(CacheManager::class),
                    $storeName,
                ],
            );
            $this->recipe(
                PasskeyServiceInterface::class,
                OtpPasskeyService::class,
                [
                    $this->ref(Passkey::class),
                    $this->ref(PasskeyCredentialStoreInterface::class),
                    $this->ref(AccountProviderInterface::class),
                    $this->ref(AuthIdGeneratorInterface::class),
                    $this->ref(ClockInterface::class),
                ],
            );

            return;
        }

        $this->recipe(PasskeyServiceInterface::class, InMemoryPasskeyService::class, [
            $this->ref(PasskeyCredentialStoreInterface::class),
            $this->ref(ClockInterface::class),
            $this->ref(AccountProviderInterface::class),
            $this->intConfig('auth.passkey_challenge_ttl', 300),
        ]);
    }
}
