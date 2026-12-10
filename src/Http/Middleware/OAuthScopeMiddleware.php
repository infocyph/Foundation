<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Middleware;

use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

/**
 * Public OAuth scope authorization middleware.
 *
 * @api
 */
final readonly class OAuthScopeMiddleware
{
    /**
     * @param list<string> $requiredScopes
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private CurrentPrincipalContext $principals,
        private array $requiredScopes,
    ) {
        if ($this->requiredScopes === []) {
            throw new \InvalidArgumentException('OAuth scope middleware requires at least one scope.');
        }
        foreach ($this->requiredScopes as $scope) {
            if (preg_match('/\A[\x21\x23-\x5B\x5D-\x7E]+\z/D', $scope) !== 1) {
                throw new \InvalidArgumentException('OAuth scope middleware received an invalid scope.');
            }
        }
    }

    /**
     * @param callable(Request): Response $next
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     */
    public function __invoke(Request $request, callable $next): Response
    {
        $principal = $this->principals->get();
        $metadata = $principal?->metadata() ?? [];
        if (($metadata['auth_via'] ?? null) !== 'oauth_bearer') {
            return $this->unauthorized('An OAuth bearer token is required.');
        }

        if (!is_array($metadata['oauth_scopes'] ?? null)) {
            return $this->insufficientScope();
        }

        $granted = $metadata['oauth_scopes'];
        foreach ($this->requiredScopes as $required) {
            if (!in_array($required, $granted, true)) {
                return $this->insufficientScope();
            }
        }

        return $next($request);
    }

    /**
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function insufficientScope(): Response
    {
        return Response::json(
            ['error' => 'insufficient_scope', 'error_description' => 'The bearer token lacks a required scope.'],
            403,
            [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
                'WWW-Authenticate' => sprintf(
                    'Bearer error="insufficient_scope", scope="%s"',
                    implode(' ', $this->requiredScopes),
                ),
            ],
        );
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function unauthorized(string $description): Response
    {
        return Response::json(
            ['error' => 'invalid_token', 'error_description' => $description],
            401,
            [
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
                'WWW-Authenticate' => 'Bearer error="invalid_token"',
            ],
        );
    }
}
