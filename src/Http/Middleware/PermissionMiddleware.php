<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Middleware;

use Infocyph\Foundation\Auth\Authorization\Gate\Ability;
use Infocyph\Foundation\Auth\Authorization\Gate\AuthorizerInterface;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Http\Response\AuthExceptionMapper;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

/**
 * Public permission authorization middleware.
 *
 * @api
 */
final readonly class PermissionMiddleware
{
    /**
     * @param list<string> $abilities
     */
    public function __construct(
        private CurrentPrincipalContext $principals,
        private AuthorizerInterface $authorizer,
        private AuthExceptionMapper $exceptions,
        private AuthResponseFactory $responses,
        private array $abilities,
        private bool $requireAll = false,
    ) {}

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
        if ($principal === null) {
            return $this->responses->unauthorized($request, 'Authentication is required.');
        }

        if ($this->abilities === [] || !array_all($this->abilities, Ability::isConcrete(...))) {
            return $this->responses->forbidden($request, 'Permission denied.');
        }

        foreach ($this->abilities as $ability) {
            try {
                $allowed = $this->authorizer->can($principal, $ability)->allowed;
            } catch (\Throwable $e) {
                return $this->exceptions->toResponse($request, $e);
            }

            if ($allowed !== $this->requireAll) {
                return $allowed ? $next($request) : $this->responses->forbidden($request, 'Permission denied.');
            }
        }

        return $this->requireAll ? $next($request) : $this->responses->forbidden($request, 'Permission denied.');
    }
}
