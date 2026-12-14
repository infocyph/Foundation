<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Resolver;

use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Contract\Storage\SessionStoreInterface;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Webrick\Request\Request;
use Psr\Container\ContainerInterface;

final class SessionPrincipalResolver extends AbstractPrincipalResolver
{
    private readonly string $cookie;

    private readonly string $header;

    public function __construct(ConfigRepository $config, ContainerInterface $container)
    {
        parent::__construct($config, $container);
        $this->header = $this->stringConfig('auth.http.session_header', 'X-Session-Id');
        $this->cookie = $this->stringConfig('auth.http.session_cookie', 'foundation_session');
    }

    #[\Override]
    public function name(): string
    {
        return 'session';
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    #[\Override]
    public function resolve(Request $request): ?PrincipalInterface
    {
        $sessionId = $this->credentialFromHeaderOrCookie($request, $this->header, $this->cookie);
        if ($sessionId === null) {
            return null;
        }

        $session = $this->service(SessionStoreInterface::class)->accept(
            $sessionId,
            $this->service(ClockInterface::class)->now(),
            $this->service(AccountProviderInterface::class),
        );
        if ($session === null) {
            return null;
        }

        return new Principal(
            id: $session->accountId,
            type: PrincipalType::ACCOUNT,
            accountId: $session->accountId,
            metadata: [
                'auth_via' => 'session',
                'device_id' => $session->deviceId,
                'session_id' => $session->id,
                'auth_time' => $session->recentAuthAt,
                'security_epoch' => $session->securityEpoch,
            ],
        );
    }
}
