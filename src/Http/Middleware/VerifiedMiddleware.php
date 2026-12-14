<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Middleware;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Principal\CurrentPrincipalContext;
use Infocyph\Foundation\Http\Response\AuthResponseFactory;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

final readonly class VerifiedMiddleware
{
    public function __construct(
        private CurrentPrincipalContext $principals,
        private AccountProviderInterface $accounts,
        private AuthResponseFactory $responses,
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
        $accountId = $principal?->accountId();

        if ($principal === null || $accountId === null || $accountId === '') {
            return $this->responses->unauthorized($request, 'Authentication is required.');
        }

        $account = $this->accounts->findById($accountId);
        if ($account === null || $account->id() !== $accountId || $account->status() !== AccountStatus::ACTIVE || !Account::hasVerifiedEmail($account)) {
            return $this->responses->forbidden($request, 'A verified account is required.');
        }

        return $next($request);
    }
}
