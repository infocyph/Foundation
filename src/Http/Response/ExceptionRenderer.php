<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Http\Response;

use Infocyph\ReqShield\Exceptions\ValidationException;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;

final readonly class ExceptionRenderer
{
    public function __construct(private AuthExceptionMapper $auth) {}

    public static function supports(\Throwable $exception): bool
    {
        return AuthExceptionMapper::supportsDefault($exception)
            || $exception instanceof ValidationException;
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public function render(
        Request $request,
        \Throwable $exception,
    ): ?Response {
        if ($exception instanceof ValidationException) {
            return $request->expectsJson()
                ? Response::json([
                    'ok' => false,
                    'message' => 'Validation failed.',
                    'status' => 422,
                    'errors' => $exception->getErrors(),
                ], 422)
                : Response::plaintext('Validation failed.', 422);
        }

        return $this->auth->supports($exception)
            ? $this->auth->toResponse($request, $exception)
            : null;
    }
}
