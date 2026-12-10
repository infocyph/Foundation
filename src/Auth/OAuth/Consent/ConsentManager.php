<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Consent;

use Infocyph\Foundation\Auth\Authorization\Gate\AuthorizerInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRequest;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthConsentStoreInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;

final readonly class ConsentManager
{
    public function __construct(
        private OAuthConsentStoreInterface $consents,
        private AuthorizerInterface $authorizer,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws \LogicException
     */
    public function grant(PrincipalInterface $principal, AuthorizationRequest $request): OAuthConsent
    {
        $accountId = $this->accountId($principal);
        $this->assertPermissions($principal, $request);
        $fingerprint = $this->fingerprint($request->scopes, $request->audiences);
        $existing = $this->consents->find($accountId, $request->client->clientId, $fingerprint);
        if ($existing instanceof OAuthConsent) {
            if (!$this->matches($existing, $accountId, $request->client->clientId, $fingerprint)) {
                throw new \LogicException('Stored OAuth consent does not match its authorization identity.');
            }
            if ($existing->active()) {
                return $existing;
            }
        }

        $consent = new OAuthConsent(
            id: $existing instanceof OAuthConsent ? $existing->id : bin2hex(random_bytes(16)),
            accountId: $accountId,
            clientId: $request->client->clientId,
            scopeFingerprint: $fingerprint,
            scopes: $request->scopes,
            audiences: $request->audiences,
            grantedAt: $this->clock->now(),
            metadata: $existing instanceof OAuthConsent ? $existing->metadata : [],
        );
        $this->consents->save($consent);

        return $consent;
    }

    /**
     * @throws \LogicException
     */
    public function hasConsent(PrincipalInterface $principal, AuthorizationRequest $request): bool
    {
        $accountId = $this->accountId($principal);
        if (!$this->permissionsAllowed($principal, $request)) {
            return false;
        }

        $fingerprint = $this->fingerprint($request->scopes, $request->audiences);
        $consent = $this->consents->findActive($accountId, $request->client->clientId, $fingerprint);

        return $consent instanceof OAuthConsent
            && $consent->active()
            && $this->matches($consent, $accountId, $request->client->clientId, $fingerprint);
    }

    /**
     * @throws \LogicException
     */
    public function revoke(PrincipalInterface $principal, string $clientId): int
    {
        return $this->consents->revoke($this->accountId($principal), $clientId, $this->clock->now());
    }

    /**
     * @throws \LogicException
     */
    private function accountId(PrincipalInterface $principal): string
    {
        $accountId = $principal->accountId();
        if (!is_string($accountId) || $accountId === '') {
            throw new \LogicException('OAuth user authorization requires an account principal.');
        }

        return $accountId;
    }

    /**
     * @throws \LogicException
     */
    private function assertPermissions(PrincipalInterface $principal, AuthorizationRequest $request): void
    {
        if (!$this->permissionsAllowed($principal, $request)) {
            throw new \LogicException('OAuth scope permission policy denied the authorization request.');
        }
    }

    /**
     * @param list<string> $scopes
     * @param list<string> $audiences
     * @throws \InvalidArgumentException
     */
    private function fingerprint(array $scopes, array $audiences): string
    {
        foreach ([$scopes, $audiences] as $values) {
            if (array_any($values, static fn(string $value): bool => $value === '' || str_contains($value, "\0"))) {
                throw new \InvalidArgumentException('OAuth consent scopes and audiences must be non-empty and cannot contain NUL bytes.');
            }
        }

        sort($scopes, SORT_STRING);
        sort($audiences, SORT_STRING);

        return hash('sha256', implode("\0", $scopes) . "\0\0" . implode("\0", $audiences));
    }

    private function matches(OAuthConsent $consent, string $accountId, string $clientId, string $fingerprint): bool
    {
        return $consent->accountId === $accountId
            && $consent->clientId === $clientId
            && hash_equals($fingerprint, $consent->scopeFingerprint)
            && hash_equals($fingerprint, $this->fingerprint($consent->scopes, $consent->audiences));
    }

    private function permissionsAllowed(PrincipalInterface $principal, AuthorizationRequest $request): bool
    {
        return array_all($request->requiredPermissions, fn($permission) => $this->authorizer->can(
            $principal,
            $permission,
            context: [
                'oauth_client_id' => $request->client->clientId,
                'oauth_scopes' => $request->scopes,
                'oauth_audiences' => $request->audiences,
            ],
        )->allowed);
    }
}
