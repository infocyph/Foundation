<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Validation;

use Infocyph\Foundation\Runtime\NativeRunwireOperation;
use Infocyph\ReqShield\Support\ValidationResult;
use Infocyph\Webrick\Request\Request;

/**
 * Stateless application request-validation base class.
 *
 * ReqShield owns validation mechanics. Foundation supplies request input,
 * application defaults, and an explicit request-to-validator composition point.
 *
 * @api
 */
abstract class FormRequest
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     */
    public function __construct(private readonly ValidatorFactory $validators) {}

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\DatabaseProviderRequiredException
     * @throws \Infocyph\ReqShield\Exceptions\CastException
     * @throws \RuntimeException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenValidatorException
     */
    final public function __invoke(Request $request): ValidationResult
    {
        return $this->validate($request);
    }

    /** @return array<string,mixed> */
    abstract protected function rules(Request $request): array;

    /**
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\DatabaseProviderRequiredException
     * @throws \Infocyph\ReqShield\Exceptions\CastException
     * @throws \RuntimeException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenValidatorException
     */
    final public function validate(Request $request): ValidationResult
    {
        $context = NativeRunwireOperation::current();
        $validator = $this->validators->makeRules($this->rules($request), $this->options($request));
        $data = $this->input($request);

        return $context === null
            ? $validator->validate($data)
            : $validator->validateWithRunwire(
                $data,
                $context->runtime,
                $context->request,
                $context->scope,
            );
    }

    /**
     * @return array<int|string,mixed>
     * @throws \LogicException
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\DatabaseProviderRequiredException
     * @throws \Infocyph\ReqShield\Exceptions\CastException
     * @throws \RuntimeException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenValidatorException
     * @throws \Infocyph\ReqShield\Exceptions\ValidationException
     */
    final public function validated(Request $request): array
    {
        return $this->validate($request)->throw()->typed();
    }

    /** @return array<string,mixed> */
    protected function input(Request $request): array
    {
        return $request->all();
    }

    /**
     * Per-request ReqShield profile overrides. Supported keys match
     * Foundation validation.defaults (messages, aliases, sanitizers, casts,
     * locale, nesting/unknown-field policy, DTO and validation limits).
     *
     * @return array<string,mixed>
     */
    protected function options(Request $request): array
    {
        unset($request);

        return [];
    }
}
