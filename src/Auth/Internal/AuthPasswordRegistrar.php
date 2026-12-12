<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\Epicrypt\Password\PasswordHasher as EpicryptPasswordEngine;
use Infocyph\Foundation\Auth\Adapter\Epicrypt\EpicryptPasswordHasher;
use Infocyph\Foundation\Auth\Contract\Security\PasswordHasherInterface;
use Infocyph\Foundation\Auth\Contract\Security\PasswordVerifierInterface;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthPasswordDriver;
use Infocyph\Foundation\Auth\Support\NativePasswordHasher;

final readonly class AuthPasswordRegistrar extends AbstractAuthRegistrar
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    public function register(AuthDriverResolver $drivers): void
    {
        if ($drivers->passwords() === AuthPasswordDriver::SECURITY) {
            $this->requirePackage(EpicryptPasswordEngine::class, 'infocyph/epicrypt', 'security.crypto');
            $this->recipe(EpicryptPasswordHasher::class, EpicryptPasswordHasher::class, [
                $this->ref(EpicryptPasswordEngine::class),
            ]);
            $this->alias(PasswordHasherInterface::class, EpicryptPasswordHasher::class);
            $this->alias(PasswordVerifierInterface::class, EpicryptPasswordHasher::class);

            return;
        }

        $this->recipe(NativePasswordHasher::class, NativePasswordHasher::class);
        $this->alias(PasswordHasherInterface::class, NativePasswordHasher::class);
        $this->alias(PasswordVerifierInterface::class, NativePasswordHasher::class);
    }
}
