<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Resolver;

use Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthAccessTokenValidator;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthVerifiedAccessToken;
use Infocyph\Foundation\Auth\Principal\Principal;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Webrick\Request\Request;
use Psr\Container\ContainerInterface;

final class OAuthBearerTokenPrincipalResolver extends AbstractPrincipalResolver
{
    /** @var list<string> */
    private readonly array $audiences;

    private readonly string $header;

    private readonly string $prefix;

    public function __construct(ConfigRepository $config, ContainerInterface $container)
    {
        parent::__construct($config, $container);
        $this->header = $this->stringConfig('auth.http.bearer_header', 'Authorization');
        $this->prefix = $this->stringConfig('auth.http.bearer_prefix', 'Bearer ');
        $this->audiences = ValueNormalizer::stringList($config->get('auth.oauth.resource_audiences', []));
    }

    #[\Override]
    public function name(): string
    {
        return 'oauth_bearer';
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
     * @throws \JsonException
     * @throws \Infocyph\Epicrypt\Exception\Token\UnsupportedAlgorithmException
     */
    #[\Override]
    public function resolve(Request $request): ?PrincipalInterface
    {
        if ($this->audiences === []) {
            return null;
        }

        $token = $this->bearerToken($request);
        if ($token === null) {
            return null;
        }

        $verified = $this->verifyForAnyAudience($token);
        if (!$verified instanceof OAuthVerifiedAccessToken) {
            return null;
        }

        $metadata = [
            'auth_via' => 'oauth_bearer',
            'oauth_token_id' => $verified->claims->tokenId,
            'oauth_client_id' => $verified->claims->clientId,
            'oauth_authorization_id' => $verified->claims->authorizationId,
            'oauth_scopes' => $verified->claims->scopes,
            'oauth_audiences' => $verified->claims->audiences,
            'oauth_expires_at' => $verified->claims->expiresAt,
        ];

        if ($verified->servicePrincipal()) {
            return new Principal(
                id: $verified->client->clientId,
                type: PrincipalType::SERVICE,
                metadata: $metadata,
            );
        }

        return $verified->account === null
            ? null
            : $this->principalForAccount($verified->account, $metadata);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function bearerToken(Request $request): ?string
    {
        $header = $request->header($this->header);
        if (!is_string($header) || $header === '') {
            return null;
        }
        if ($this->prefix !== '' && strncasecmp($header, $this->prefix, strlen($this->prefix)) === 0) {
            $token = trim(substr($header, strlen($this->prefix)));

            return $token !== '' && strlen($token) <= 8192 ? $token : null;
        }

        return null;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
     * @throws \JsonException
     * @throws \Infocyph\Epicrypt\Exception\Token\UnsupportedAlgorithmException
     */
    private function verifyForAnyAudience(#[\SensitiveParameter] string $token): ?OAuthVerifiedAccessToken
    {
        foreach ($this->audiences as $audience) {
            try {
                return $this->service(OAuthAccessTokenValidator::class)->verify($token, $audience);
            } catch (OAuthTokenException) {
                continue;
            }
        }

        return null;
    }
}
