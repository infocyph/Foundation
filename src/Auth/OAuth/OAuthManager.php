<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth;

use Infocyph\Epicrypt\Auth\Oidc\OpenIdInteractionErrorCode;
use Infocyph\Epicrypt\Auth\Oidc\OpenIdInteractionPolicy;
use Infocyph\Epicrypt\Auth\Oidc\OpenIdInteractionRequirement;
use Infocyph\Epicrypt\Auth\Oidc\OpenIdInteractionState;
use Infocyph\Epicrypt\Auth\Oidc\OpenIdUserInfoProjector;
use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\OAuth\Audit\OAuthAuditRecorder;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationCodeManager;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationProtocolResult;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRedirectContext;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRequest;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRequestValidator;
use Infocyph\Foundation\Auth\OAuth\Authorization\OAuthAuthorizationCodeIssue;
use Infocyph\Foundation\Auth\OAuth\Client\OAuthClientManager;
use Infocyph\Foundation\Auth\OAuth\Consent\ConsentManager;
use Infocyph\Foundation\Auth\OAuth\Consent\OAuthConsent;
use Infocyph\Foundation\Auth\OAuth\Contract\JwkSetProviderInterface;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthTokenException;
use Infocyph\Foundation\Auth\OAuth\Metadata\AuthorizationServerMetadata;
use Infocyph\Foundation\Auth\OAuth\Metadata\OpenIdMetadataProvider;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthAccessTokenValidator;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthClientAuthentication;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthIntrospectionManager;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthIntrospectionResult;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthRevocationManager;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthTokenManager;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthTokenResponse;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;

/** @api */
final readonly class OAuthManager
{
    public function __construct(
        private AuthorizationRequestValidator $authorizationRequests,
        private ConsentManager $consents,
        private AuthorizationCodeManager $authorizationCodes,
        private OAuthTokenManager $tokens,
        private OAuthRevocationManager $revocations,
        private OAuthIntrospectionManager $introspection,
        private AuthorizationServerMetadata $metadata,
        private JwkSetProviderInterface $jwks,
        private OAuthClientManager $clients,
        private ?OAuthAuditRecorder $audit = null,
        private ?OpenIdMetadataProvider $openIdMetadata = null,
        private ?OpenIdUserInfoProjector $openIdUserInfo = null,
        private ?OAuthAccessTokenValidator $openIdAccessTokens = null,
        private ?OpenIdInteractionPolicy $openIdInteractions = null,
        private ?ClockInterface $clock = null,
    ) {}

    /**
     * @throws \LogicException
     * @throws OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Throwable
     */
    public function approve(AuthorizationRequest $request, PrincipalInterface $principal): OAuthAuthorizationCodeIssue
    {
        $issue = $this->authorizationCodes->issue($request, $principal);
        $this->audit?->record(AuthEventType::OAUTH_AUTHORIZATION_CODE_ISSUED, $principal->accountId(), [
            'client_id' => $request->client->clientId,
            'authorization_id' => $issue->authorization->id,
        ]);

        return $issue;
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function authorizationProtocolResult(array $parameters): AuthorizationProtocolResult
    {
        try {
            return $this->authorizationRequests->evaluate($parameters);
        } catch (OAuthProtocolException $exception) {
            $this->recordInvalidRequest($exception, 'redirect_validation');

            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function authorizationRedirectContext(array $parameters): AuthorizationRedirectContext
    {
        return $this->authorizationRedirectContextFor($parameters, $this->authorizationProtocolResult($parameters));
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     */
    public function authorizationRedirectContextFor(
        array $parameters,
        AuthorizationProtocolResult $result,
    ): AuthorizationRedirectContext {
        try {
            return $this->authorizationRequests->redirectContextFor($parameters, $result);
        } catch (OAuthProtocolException $exception) {
            $this->recordInvalidRequest($exception, 'redirect_validation');

            throw $exception;
        }
    }

    public function clients(): OAuthClientManager
    {
        return $this->clients;
    }

    public function deny(AuthorizationRequest $request, ?PrincipalInterface $principal = null): void
    {
        $this->audit?->record(
            AuthEventType::OAUTH_AUTHORIZATION_DENIED,
            $principal?->accountId(),
            [
                'client_id' => $request->client->clientId,
                'scopes' => $request->scopes,
                'audiences' => $request->audiences,
                'reason' => 'resource_owner_denied',
            ],
            AuthEventSeverity::WARNING,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\InvalidTokenException
     * @throws \JsonException
     * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
     */
    public function exchange(
        array $parameters,
        OAuthClientAuthentication $authentication,
        #[\SensitiveParameter]
        ?string $dpopProof = null,
    ): OAuthTokenResponse {
        try {
            $response = $this->tokens->exchange($parameters, $authentication, $dpopProof);
        } catch (OAuthProtocolException $exception) {
            $type = $exception->error === 'invalid_client'
                ? AuthEventType::OAUTH_CLIENT_AUTH_FAILURE
                : AuthEventType::OAUTH_INVALID_REQUEST;
            $this->audit?->record($type, metadata: [
                'client_id' => $authentication->clientId,
                'grant_type' => is_string($parameters['grant_type'] ?? null) ? $parameters['grant_type'] : null,
                'error' => $exception->error,
            ], severity: AuthEventSeverity::WARNING);

            throw $exception;
        }

        $this->audit?->record(AuthEventType::OAUTH_CLIENT_AUTH_SUCCESS, metadata: [
            'client_id' => $authentication->clientId,
            'grant_type' => is_string($parameters['grant_type'] ?? null) ? $parameters['grant_type'] : null,
        ]);
        $this->audit?->record(AuthEventType::OAUTH_ACCESS_TOKEN_ISSUED, metadata: [
            'client_id' => $authentication->clientId,
            'grant_type' => is_string($parameters['grant_type'] ?? null) ? $parameters['grant_type'] : null,
            'scopes' => $response->scopes,
            'token_type' => $response->tokenType,
        ]);

        return $response;
    }

    /**
     * @throws \LogicException
     */
    public function grantConsent(PrincipalInterface $principal, AuthorizationRequest $request): OAuthConsent
    {
        $consent = $this->consents->grant($principal, $request);
        $this->audit?->record(AuthEventType::OAUTH_AUTHORIZATION_APPROVED, $principal->accountId(), [
            'client_id' => $request->client->clientId,
            'scopes' => $request->scopes,
            'audiences' => $request->audiences,
        ]);

        return $consent;
    }

    /**
     * @throws \LogicException
     */
    public function hasConsent(PrincipalInterface $principal, AuthorizationRequest $request): bool
    {
        return $this->consents->hasConsent($principal, $request);
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function introspect(
        #[\SensitiveParameter]
        string $token,
        OAuthClientAuthentication $authentication,
    ): OAuthIntrospectionResult {
        $result = $this->introspection->introspect($token, $authentication);
        $this->audit?->record(AuthEventType::OAUTH_INTROSPECTION, metadata: [
            'client_id' => $authentication->clientId,
            'active' => $result->active,
            'token_type' => $result->tokenType,
        ]);

        return $result;
    }

    /** @return array{keys:list<array<string, mixed>>} */
    public function jwks(): array
    {
        return $this->jwks->jwks();
    }

    /**
     * @return array<string, mixed>
     * @throws \LogicException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function metadata(): array
    {
        return $this->metadata->toArray();
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \LogicException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function openIdInteraction(
        AuthorizationRequest $request,
        ?PrincipalInterface $principal,
    ): OpenIdInteractionRequirement {
        if (!$this->openIdInteractions instanceof OpenIdInteractionPolicy
            || $request->openIdProtocol === null) {
            throw new \LogicException('OpenID Connect interaction policy is unavailable.');
        }

        $result = $this->openIdInteractions->evaluate(
            $request->openIdProtocol,
            $this->openIdInteractionState($request, $principal),
        );
        if ($result->error instanceof OpenIdInteractionErrorCode) {
            throw new OAuthProtocolException(
                $result->error->value,
                'The OpenID authorization interaction cannot proceed without user interaction.',
                400,
                true,
            );
        }

        return $result->requirement
            ?? throw new \LogicException('OpenID interaction returned no requirement.');
    }

    /**
     * @return array<string, mixed>
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function openIdMetadata(): array
    {
        if (!$this->openIdMetadata instanceof OpenIdMetadataProvider) {
            throw new \LogicException('OpenID Connect is not enabled.');
        }

        return $this->openIdMetadata->toArray();
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function revoke(
        #[\SensitiveParameter]
        string $token,
        OAuthClientAuthentication $authentication,
        ?string $tokenTypeHint = null,
    ): void {
        $this->revocations->revoke($token, $authentication, $tokenTypeHint);
    }

    /**
     * @throws \LogicException
     */
    public function revokeConsent(PrincipalInterface $principal, string $clientId): int
    {
        $count = $this->consents->revoke($principal, $clientId);
        if ($count > 0) {
            $this->audit?->record(AuthEventType::OAUTH_AUTHORIZATION_REVOKED, $principal->accountId(), [
                'client_id' => $clientId,
                'reason' => 'consent_revoked',
            ]);
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \LogicException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Infocyph\Epicrypt\Exception\Token\KeyResolutionException
     * @throws \JsonException
     * @throws \Infocyph\Epicrypt\Exception\Token\UnsupportedAlgorithmException
     */
    public function userInfo(
        #[\SensitiveParameter]
        string $token,
        string $audience,
        string $method,
        string $uri,
        #[\SensitiveParameter]
        ?string $dpopProof = null,
    ): array {
        if (!$this->openIdUserInfo instanceof OpenIdUserInfoProjector
            || !$this->openIdAccessTokens instanceof OAuthAccessTokenValidator) {
            throw new \LogicException('OpenID Connect is not enabled.');
        }

        try {
            $verified = $this->openIdAccessTokens->verifyResource(
                $token,
                $audience,
                $method,
                $uri,
                $dpopProof,
            );
        } catch (OAuthTokenException) {
            throw new OAuthProtocolException(
                'invalid_token',
                'The access token is invalid.',
                401,
            );
        }

        $account = $verified->account;
        if ($account === null || !in_array('openid', $verified->claims->scopes, true)) {
            throw new OAuthProtocolException(
                'insufficient_scope',
                'The access token does not grant OpenID UserInfo access.',
                403,
            );
        }

        return $this->openIdUserInfo->project(
            $account->id(),
            $verified->client->clientId,
            $verified->claims->scopes,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    public function validateAuthorizationRequest(array $parameters): AuthorizationRequest
    {
        try {
            return $this->authorizationRequests->validate($parameters);
        } catch (OAuthProtocolException $exception) {
            $reason = $exception->error === 'invalid_scope' ? 'scope_validation' : 'authorization_request';
            $this->recordInvalidRequest($exception, $reason);

            throw $exception;
        }
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     */
    public function validateAuthorizationResult(AuthorizationProtocolResult $result): AuthorizationRequest
    {
        try {
            return $this->authorizationRequests->validateResult($result);
        } catch (OAuthProtocolException $exception) {
            $reason = $exception->error === 'invalid_scope' ? 'scope_validation' : 'authorization_request';
            $this->recordInvalidRequest($exception, $reason);

            throw $exception;
        }
    }

    /**
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     */
    private function openIdInteractionState(
        AuthorizationRequest $request,
        ?PrincipalInterface $principal,
    ): OpenIdInteractionState {
        $accountId = $principal?->accountId();
        $metadata = $principal?->metadata() ?? [];
        $authenticationTime = $metadata['auth_time'] ?? null;
        $now = $this->clock?->now() ?? time();
        // A reusable session timestamp cannot prove authentication performed
        // for this authorization interaction, even in the same clock second.
        if ($request->openIdMaximumAuthenticationAge === 0
            || !is_int($authenticationTime) || $authenticationTime < 1 || $authenticationTime > $now
        ) {
            $authenticationTime = null;
        }
        $authenticated = is_string($accountId) && $accountId !== '' && $authenticationTime !== null;
        $authenticationContext = $metadata['acr'] ?? null;
        $authenticationContext = is_string($authenticationContext) && $authenticationContext !== ''
            ? $authenticationContext
            : null;
        $authenticationMethods = $metadata['amr'] ?? [];
        $authenticationMethods = is_array($authenticationMethods)
            ? array_values(array_filter($authenticationMethods, is_string(...)))
            : [];

        return new OpenIdInteractionState(
            subject: $authenticated ? $accountId : null,
            authenticationTime: $authenticationTime,
            authenticationContext: $authenticated ? $authenticationContext : null,
            authenticationMethods: $authenticated ? $authenticationMethods : [],
            consentRequired: $principal === null || !$this->hasConsent($principal, $request),
        );
    }

    private function recordInvalidRequest(OAuthProtocolException $exception, string $reason): void
    {
        $this->audit?->record(
            AuthEventType::OAUTH_INVALID_REQUEST,
            metadata: [
                'error' => $exception->error,
                'reason' => $reason,
            ],
            severity: AuthEventSeverity::WARNING,
        );
    }
}
