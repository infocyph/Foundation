<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\CacheLayer\Cache\AuthenticationStateCacheInterface;
use Infocyph\Epicrypt\Generate\KeyMaterial\KeyDeriver;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\MfaSecretProtector;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpChallengeFactorService;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpMfaVerifier;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpProvisioningService;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeService;
use Infocyph\Foundation\Auth\Adapter\Otp\OtpRecoveryCodeStore;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthMfaDriver;
use Infocyph\Foundation\Auth\Mfa\MfaFactorCompareAndSwapStoreInterface;
use Infocyph\Foundation\Auth\Mfa\MfaFactorStoreInterface;
use Infocyph\Foundation\Auth\Mfa\MfaVerifierInterface;
use Infocyph\Foundation\Auth\Mfa\RecoveryCodeServiceInterface;
use Infocyph\Foundation\Auth\Support\InMemoryRecoveryCodeService;
use Infocyph\Foundation\Auth\Support\SimpleMfaVerifier;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\OTP\Contracts\RecoveryCodeStoreInterface;
use Infocyph\OTP\RecoveryCodes;
use Infocyph\OTP\TOTP;

final readonly class AuthMfaRegistrar extends AbstractAuthRegistrar
{
    /**
     * @api InterMix generated runtime factory entrypoint.
     *
     * @throws \LogicException
     */
    public static function challengeFactors(
        CacheManager $cache,
        ?string $storeName,
    ): OtpChallengeFactorService {
        $store = $cache->store($storeName);
        if (!$store instanceof AuthenticationStateCacheInterface) {
            throw new \LogicException(
                'OTP authentication state requires a CacheLayer AuthenticationStateCacheInterface store.',
            );
        }

        return new OtpChallengeFactorService($store);
    }

    /**
     * @api InterMix generated runtime factory entrypoint.
     *
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     */
    public static function recoveryCodes(
        RecoveryCodeStoreInterface $store,
        ConfigRepository $config,
    ): RecoveryCodes {
        return new RecoveryCodes(
            $store,
            new AuthMfaKeyResolver($config)->recoveryHmacKey(),
        );
    }

    /**
     * @api InterMix generated runtime factory entrypoint.
     *
     * @throws \LogicException
     */
    public static function recoveryCodeStore(MfaFactorStoreInterface $factors): RecoveryCodeStoreInterface
    {
        if (!$factors instanceof MfaFactorCompareAndSwapStoreInterface) {
            throw new \LogicException(
                'OTP recovery codes require an MFA factor store with atomic compare-and-swap support.',
            );
        }

        return new OtpRecoveryCodeStore($factors);
    }

    /**
     * @api InterMix generated runtime factory entrypoint.
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function recoveryService(
        RecoveryCodeStoreInterface $store,
        ConfigRepository $config,
        int $count,
        int $length,
    ): OtpRecoveryCodeService {
        if (!$store instanceof OtpRecoveryCodeStore) {
            throw new \LogicException('Foundation recovery codes require the native MFA factor storage owner.');
        }

        return new OtpRecoveryCodeService($store, new AuthMfaKeyResolver($config)->recoveryHmacKey(), $count, $length);
    }

    /**
     * @api InterMix generated runtime factory entrypoint.
     *
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public static function secretProtector(ConfigRepository $config): MfaSecretProtector
    {
        $keys = new AuthMfaKeyResolver($config);

        return new MfaSecretProtector(
            $keys->mfaSecretKeyRing(),
            $keys->allowLegacyPlaintext(),
        );
    }

    /**
     * @api InterMix generated runtime factory entrypoint.
     *
     * @throws \LogicException
     */
    public static function verifier(
        MfaFactorStoreInterface $factors,
        OtpChallengeFactorService $challengeFactors,
        int $window,
        int $ocraReplayTtl,
    ): OtpMfaVerifier {
        if (!$factors instanceof MfaFactorCompareAndSwapStoreInterface) {
            throw new \LogicException(
                'OTP MFA requires an MFA factor store with atomic compare-and-swap support.',
            );
        }

        return new OtpMfaVerifier(
            factors: $factors,
            challengeFactors: $challengeFactors,
            window: $window,
            ocraReplayTtl: $ocraReplayTtl,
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
        if ($drivers->mfa() === AuthMfaDriver::OTP) {
            $this->requirePackage(TOTP::class, 'infocyph/otp', 'security.mfa');
            $this->requirePackage(KeyDeriver::class, 'infocyph/epicrypt', 'security.crypto');
            $this->registerOtpSupport();
            $this->registerOtpDriver();

            return;
        }

        $this->recipe(MfaVerifierInterface::class, SimpleMfaVerifier::class, [
            $this->stringConfig('auth.mfa_default_code', '000000'),
        ]);
        $this->recipe(RecoveryCodeServiceInterface::class, InMemoryRecoveryCodeService::class);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    public function registerOtpSupport(): void
    {
        $this->recipe(OtpProvisioningService::class, OtpProvisioningService::class, [
            $this->stringConfig('auth.otp.issuer', 'Foundation'),
            $this->stringConfig('auth.otp.totp.algorithm', 'sha1'),
            $this->intConfig('auth.otp.totp.digits', 6),
            $this->intConfig('auth.otp.totp.period', 30),
            $this->intConfig('auth.otp.totp.secret_bytes', 20),
            $this->intConfig('auth.otp.hotp.look_ahead', 5),
        ]);

        $this->staticRecipe(
            RecoveryCodeStoreInterface::class,
            self::class,
            'recoveryCodeStore',
            [$this->ref(MfaFactorStoreInterface::class)],
        );
        $this->staticRecipe(
            RecoveryCodes::class,
            self::class,
            'recoveryCodes',
            [
                $this->ref(RecoveryCodeStoreInterface::class),
                $this->ref(ConfigRepository::class),
            ],
        );

        $configured = $this->config->get('auth.otp.replay.store');
        $storeName = is_string($configured) && trim($configured) !== '' ? trim($configured) : null;
        $this->staticRecipe(
            OtpChallengeFactorService::class,
            self::class,
            'challengeFactors',
            [
                $this->ref(CacheManager::class),
                $storeName,
            ],
        );

        $this->staticRecipe(
            OtpMfaVerifier::class,
            self::class,
            'verifier',
            [
                $this->ref(MfaFactorStoreInterface::class),
                $this->ref(OtpChallengeFactorService::class),
                $this->intConfig('auth.otp.totp.window', 1),
                $this->intConfig('auth.otp.replay.ttl', 90),
            ],
        );

        $this->staticRecipe(
            OtpRecoveryCodeService::class,
            self::class,
            'recoveryService',
            [
                $this->ref(RecoveryCodeStoreInterface::class),
                $this->ref(ConfigRepository::class),
                $this->intConfig('auth.otp.recovery_codes.count', 10),
                $this->intConfig('auth.otp.recovery_codes.length', 12),
            ],
        );
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    private function registerOtpDriver(): void
    {
        $this->alias(MfaVerifierInterface::class, OtpMfaVerifier::class);
        $this->alias(RecoveryCodeServiceInterface::class, OtpRecoveryCodeService::class);
    }
}
