<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Middleware;

use Infocyph\Foundation\Auth\Authorization\Role\RoleManager;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

/**
 * Public role authorization middleware.
 *
 * @api
 */
final readonly class RoleMiddleware
{
    /** @var array<string, true> */
    private array $roleLookup;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        private CurrentPrincipalContext $principals,
        private RoleManager $roleManager,
        private AuthResponseFactory $responses,
        array $roles,
        private bool $requireAll = false,
    ) {
        $this->roleLookup = array_fill_keys($roles, true);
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
        $accountId = $principal?->accountId();

        if ($principal === null || $accountId === null || $accountId === '') {
            return $this->responses->unauthorized($request, 'Authentication is required.');
        }

        $remaining = $this->roleLookup;
        if ($remaining === []) {
            return $this->responses->forbidden($request, 'Role requirement was not satisfied.');
        }
        foreach ($this->roleManager->forAccount($accountId) as $role) {
            if (!isset($remaining[$role->name])) {
                continue;
            }
            unset($remaining[$role->name]);
            if (!$this->requireAll || $remaining === []) {
                return $next($request);
            }
        }

        return $this->responses->forbidden($request, 'Role requirement was not satisfied.');
    }
}
