<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Http;

use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRedirectContext;
use Infocyph\Foundation\Auth\OAuth\Authorization\AuthorizationRequest;
use Infocyph\Foundation\Auth\OAuth\Exception\OAuthProtocolException;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthIntrospectionResult;
use Infocyph\Foundation\Auth\OAuth\Token\OAuthTokenResponse;
use Infocyph\Webrick\Response\Response;

final readonly class OAuthHttpResponseFactory
{
    private const array NO_STORE_HEADERS = [
        'Cache-Control' => 'no-store',
        'Pragma' => 'no-cache',
    ];

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function authorizationError(
        AuthorizationRedirectContext $redirect,
        OAuthProtocolException $exception,
        string $issuer,
    ): Response {
        if (!$exception->redirectAllowed) {
            return $this->error($exception);
        }

        $parameters = [
            'error' => $exception->error,
            'error_description' => $exception->description,
            'iss' => $issuer,
        ];
        if ($redirect->state !== null) {
            $parameters['state'] = $redirect->state;
        }

        return Response::redirect($this->appendQuery($redirect->redirectUri, $parameters));
    }

    /**
     * @throws \LogicException
     * @throws \RuntimeException
     */
    public function authorizationSuccess(AuthorizationRequest $request, #[\SensitiveParameter] string $code, string $issuer): Response
    {
        $parameters = [
            'code' => $code,
            'iss' => $issuer,
        ];
        if ($request->state !== null) {
            $parameters['state'] = $request->state;
        }

        return Response::redirect($this->appendQuery($request->redirectUri, $parameters));
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function error(OAuthProtocolException $exception): Response
    {
        $headers = self::NO_STORE_HEADERS;
        if ($exception->error === 'invalid_client') {
            $headers['WWW-Authenticate'] = 'Basic realm="oauth"';
        }

        return Response::json([
            'error' => $exception->error,
            'error_description' => $exception->description,
        ], $exception->status, $headers);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function introspection(OAuthIntrospectionResult $result): Response
    {
        return Response::json($result->toArray(), 200, self::NO_STORE_HEADERS);
    }

    /**
     * @param array{keys:list<array<string, mixed>>} $jwks
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function jwks(array $jwks): Response
    {
        return Response::json($jwks, 200);
    }

    /**
     * @param array<string, mixed> $metadata
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function metadata(array $metadata): Response
    {
        return Response::json($metadata, 200);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function revocation(): Response
    {
        return Response::empty(200, self::NO_STORE_HEADERS);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function token(OAuthTokenResponse $token): Response
    {
        return Response::json($token->toArray(), 200, self::NO_STORE_HEADERS);
    }

    /**
     * @param array<string, mixed> $claims
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function userInfo(array $claims): Response
    {
        return Response::json($claims, 200, self::NO_STORE_HEADERS);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function userInfoError(OAuthProtocolException $exception): Response
    {
        return Response::json([
            'error' => $exception->error,
            'error_description' => $exception->description,
        ], $exception->status, [
            ...self::NO_STORE_HEADERS,
            'WWW-Authenticate' => sprintf('Bearer error="%s"', $exception->error),
        ]);
    }

    /**
     * @param array<string, string> $parameters
     * @throws \LogicException
     */
    private function appendQuery(string $redirectUri, #[\SensitiveParameter] array $parameters): string
    {
        if (str_contains($redirectUri, '#')) {
            throw new \LogicException('Validated OAuth redirect URIs must not contain fragments.');
        }

        $encoded = http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
        if ($encoded === '') {
            return $redirectUri;
        }

        if (!str_contains($redirectUri, '?')) {
            return $redirectUri . '?' . $encoded;
        }

        $separator = str_ends_with($redirectUri, '?') || str_ends_with($redirectUri, '&') ? '' : '&';

        return $redirectUri . $separator . $encoded;
    }
}
