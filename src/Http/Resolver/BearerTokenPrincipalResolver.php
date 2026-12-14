<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Resolver;

use Infocyph\Foundation\Auth\Authentication\TokenAuth\AccessTokenClaims;
use Infocyph\Foundation\Auth\Contract\Security\AccessTokenServiceInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Webrick\Request\Request;
use Psr\Container\ContainerInterface;

final class BearerTokenPrincipalResolver extends AbstractPrincipalResolver
{
    private readonly string $header;

    private readonly string $prefix;

    public function __construct(ConfigRepository $config, ContainerInterface $container)
    {
        parent::__construct($config, $container);
        $this->header = $this->stringConfig('auth.http.bearer_header', 'Authorization');
        $this->prefix = $this->stringConfig('auth.http.bearer_prefix', 'Bearer ');
    }

    #[\Override]
    public function name(): string
    {
        return 'bearer';
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    #[\Override]
    public function resolve(Request $request): ?PrincipalInterface
    {
        $token = $this->credentialFromPrefix($request, $this->header, $this->prefix);
        if ($token === null) {
            return null;
        }

        $verified = $this->service(AccessTokenServiceInterface::class)->verify($token);
        if (!$verified->verified) {
            return null;
        }

        $account = AccessTokenClaims::resolveVerifiedAccount($verified, $this->service(AccountProviderInterface::class));
        if ($account === null) {
            return null;
        }

        return $this->principalForAccount($account, [
            'auth_via' => 'bearer',
            'claims' => $verified->claims,
            'token_id' => $verified->tokenId,
        ]);
    }
}
