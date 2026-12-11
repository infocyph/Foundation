<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Resolver;

use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Webrick\Request\Request;
use Psr\Container\ContainerInterface;

abstract class AbstractPrincipalResolver implements PrincipalResolverInterface
{
    public function __construct(
        protected readonly ConfigRepository $config,
        protected readonly ContainerInterface $container,
    ) {}

    /** @throws \InvalidArgumentException */
    protected function credentialFromHeaderOrCookie(Request $request, string $header, string $cookie): ?string
    {
        $value = $request->header($header);
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return ValueNormalizer::nullableString($request->cookie($cookie));
    }

    /** @throws \InvalidArgumentException */
    protected function credentialFromPrefix(Request $request, string $header, string $prefix, ?int $maximumLength = null): ?string
    {
        $value = $request->header($header);
        if (!is_string($value) || $value === '' || $prefix === '') {
            return null;
        }

        $prefixLength = strlen($prefix);
        if (strncasecmp($value, $prefix, $prefixLength) !== 0) {
            return null;
        }

        $token = trim(substr($value, $prefixLength));

        return $token !== '' && ($maximumLength === null || strlen($token) <= $maximumLength) ? $token : null;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    protected function principalForAccount(AccountInterface $account, array $metadata = []): ?PrincipalInterface
    {
        $status = $account->status();
        if ($status === AccountStatus::DISABLED
            || $status === AccountStatus::LOCKED
            || $status === AccountStatus::SUSPENDED
        ) {
            return null;
        }

        $accountId = $account->id();

        return new Principal(
            id: $accountId,
            type: PrincipalType::ACCOUNT,
            accountId: $accountId,
            metadata: ['security_epoch' => $account->securityEpoch()] + $metadata,
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function service(string $id): object
    {
        $service = $this->container->get($id);
        if (!$service instanceof $id) {
            throw new \LogicException(sprintf('Invalid principal resolver service: %s.', $id));
        }

        return $service;
    }

    protected function stringConfig(string $key, string $default): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value) ? $value : $default;
    }
}
