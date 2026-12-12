<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Authorization;

use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationApproval;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationCodeConsumer;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationCodeConsumeResult as EpicryptConsumeResult;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationCodeConsumeStatus as EpicryptConsumeStatus;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationCodeIssuer;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRequest as EpicryptAuthorizationRequest;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Audit\AuthEventSeverity;
use Infocyph\Foundation\Auth\Audit\AuthEventType;
use Infocyph\Foundation\Auth\Authorization\Gate\AuthorizerInterface;
use Infocyph\Foundation\Auth\Contract\Clock\ClockInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\OAuth\Audit\OAuthAuditRecorder;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthAuthorizationStoreInterface;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException;
use Infocyph\Foundation\Auth\Principal\PrincipalInterface;
use Infocyph\Foundation\Auth\Principal\PrincipalType;

/**
 * Application-facing OAuth authorization code lifecycle manager.
 *
 * @api
 */
final readonly class AuthorizationCodeManager
{
    /**
     * @throws \InvalidArgumentException
     */
    public function __construct(
        private OAuthAuthorizationCodeIssuer $issuer,
        private OAuthAuthorizationCodeConsumer $consumer,
        private AuthorizerInterface $authorizer,
        private ClockInterface $clock,
        private OAuthAuthorizationStoreInterface $authorizations,
        private AccountProviderInterface $accounts,
        private int $ttlSeconds = 60,
        private ?OAuthAuditRecorder $audit = null,
    ) {
        if ($this->ttlSeconds < 1 || $this->ttlSeconds > 600) {
            throw new \InvalidArgumentException('OAuth authorization code TTL must be between 1 and 600 seconds.');
        }
    }

    /**
     * @throws \Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \JsonException
     */
    public function consume(
        #[\SensitiveParameter]
        string $code,
        string $clientId,
        string $redirectUri,
        #[\SensitiveParameter]
        string $codeVerifier,
    ): OAuthAuthorizationCode {
        $result = $this->consumer->consume($code, $clientId, $redirectUri, $codeVerifier);
        $this->auditConsumeResult($result, $clientId);
        if (!$result->consumed || $result->code === null) {
            throw OAuthProtocolException::invalidGrant();
        }

        $protocol = $result->code;

        return new OAuthAuthorizationCode(
            id: $protocol->codeId,
            codeHash: hash('sha256', $code),
            clientId: $protocol->clientId,
            accountId: $protocol->subject,
            authorizationId: $protocol->authorizationId,
            redirectUriHash: $protocol->redirectUriHash,
            pkceChallenge: $protocol->pkceChallenge,
            scopes: $protocol->scopes,
            audiences: $protocol->audiences,
            issuedAt: $protocol->issuedAt,
            expiresAt: $protocol->expiresAt,
            consumedAt: $this->clock->now(),
        );
    }

    /**
     * @throws \LogicException
     * @throws OAuthProtocolException
     * @throws \Infocyph\Epicrypt\Exception\ConfigurationException
     * @throws \Throwable
     */
    public function issue(AuthorizationRequest $request, PrincipalInterface $principal): OAuthAuthorizationCodeIssue
    {
        $accountId = $principal->accountId();
        if (!is_string($accountId) || $accountId === '') {
            throw new \LogicException('OAuth authorization code issuance requires an account principal.');
        }
        $this->assertPermissions($principal, $request);

        $metadata = $principal->metadata();
        $securityEpoch = $this->authenticatedEpoch($principal, $accountId);

        $authenticationTime = $metadata['auth_time'] ?? null;
        $now = $this->clock->now();
        if (!is_int($authenticationTime) || $authenticationTime < 1 || $authenticationTime > $now) {
            if ($request->openId()) {
                throw new OAuthProtocolException(
                    'login_required',
                    'OpenID authorization requires a verified authentication timestamp.',
                    400,
                    true,
                );
            }
            // Non-OpenID OAuth codes do not assert an ID-token auth_time.
            $authenticationTime = $now;
        }
        if ($request->openId()
            && $request->openIdMaximumAuthenticationAge !== null
            && ($request->openIdMaximumAuthenticationAge === 0
                || ($now - $authenticationTime) > $request->openIdMaximumAuthenticationAge)
        ) {
            throw new OAuthProtocolException(
                'login_required',
                'OpenID authorization requires recent authentication.',
                400,
                true,
            );
        }
        $authenticationContext = is_string($metadata['acr'] ?? null) ? $metadata['acr'] : null;
        $authenticationMethods = is_array($metadata['amr'] ?? null)
            ? array_values(array_filter($metadata['amr'], is_string(...)))
            : [];

        $issued = $this->issuer->issue(
            new EpicryptAuthorizationRequest(
                clientId: $request->client->clientId,
                redirectUri: $request->redirectUri,
                scopes: $request->scopes,
                audiences: $request->audiences,
                codeChallenge: $request->codeChallenge,
                state: $request->state,
            ),
            new OAuthAuthorizationApproval(
                subject: $accountId,
                scopes: $request->scopes,
                authenticationTime: $authenticationTime,
                authenticationContext: $authenticationContext,
                authenticationMethods: $authenticationMethods,
            ),
            $this->ttlSeconds,
            $request->openIdNonce,
        );

        if (!$this->authorizations->bindAccountEpoch($issued->authorization, $securityEpoch, $this->accounts)) {
            $this->authorizations->revoke($issued->authorization->authorizationId, $this->clock->now());

            throw new OAuthProtocolException('login_required', 'OAuth authorization requires current account authentication.', 400, true);
        }

        return new OAuthAuthorizationCodeIssue(
            code: $issued->token,
            authorization: $this->authorization($issued->authorization, $securityEpoch),
            expiresAt: $issued->code->expiresAt,
        );
    }

    /**
     * @throws \LogicException
     */
    private function assertPermissions(PrincipalInterface $principal, AuthorizationRequest $request): void
    {
        foreach ($request->requiredPermissions as $permission) {
            if (!$this->authorizer->can($principal, $permission)->allowed) {
                throw new \LogicException('OAuth scope permission policy denied the authorization request.');
            }
        }
    }

    private function auditConsumeResult(EpicryptConsumeResult $result, string $clientId): void
    {
        $code = $result->code;
        $metadata = [
            'client_id' => $clientId,
            'authorization_id' => $code?->authorizationId,
            'result' => $result->status->value,
        ];
        $accountId = $code?->subject;

        match ($result->status) {
            EpicryptConsumeStatus::CONSUMED => $this->audit?->record(
                AuthEventType::OAUTH_AUTHORIZATION_CODE_CONSUMED,
                $accountId,
                $metadata,
            ),
            EpicryptConsumeStatus::EXPIRED => $this->audit?->record(
                AuthEventType::OAUTH_AUTHORIZATION_CODE_EXPIRED,
                $accountId,
                $metadata,
                AuthEventSeverity::WARNING,
            ),
            EpicryptConsumeStatus::REPLAYED => $this->audit?->record(
                AuthEventType::OAUTH_AUTHORIZATION_CODE_REPLAY,
                $accountId,
                $metadata,
                AuthEventSeverity::WARNING,
            ),
            EpicryptConsumeStatus::INVALID,
            EpicryptConsumeStatus::AUTHORIZATION_INACTIVE,
            EpicryptConsumeStatus::CLIENT_MISMATCH,
            EpicryptConsumeStatus::PKCE_MISMATCH,
            EpicryptConsumeStatus::REDIRECT_MISMATCH => $this->audit?->record(
                AuthEventType::OAUTH_INVALID_REQUEST,
                metadata: $metadata,
                severity: AuthEventSeverity::WARNING,
            ),
        };
    }

    /** @throws OAuthProtocolException */
    private function authenticatedEpoch(PrincipalInterface $principal, string $accountId): int
    {
        $metadata = $principal->metadata();
        $securityEpoch = $metadata['security_epoch'] ?? null;
        $account = $this->accounts->findById($accountId);
        if ($principal->type() !== PrincipalType::ACCOUNT || !is_int($securityEpoch) || $securityEpoch < 1
            || $account === null || $account->id() !== $accountId || $account->status() !== AccountStatus::ACTIVE
            || $account->securityEpoch() !== $securityEpoch
        ) {
            throw new OAuthProtocolException('login_required', 'OAuth authorization requires current account authentication.', 400, true);
        }

        return $securityEpoch;
    }

    private function authorization(OAuthAuthorizationRecord $record, int $securityEpoch): OAuthAuthorization
    {
        return new OAuthAuthorization(
            id: $record->authorizationId,
            clientId: $record->clientId,
            accountId: $record->subject,
            scopes: $record->scopes,
            audiences: $record->audiences,
            createdAt: $record->authorizedAt,
            expiresAt: $record->expiresAt,
            revokedAt: $record->revokedAt,
            securityEpoch: $securityEpoch,
        );
    }
}
