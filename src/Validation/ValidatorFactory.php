<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Validation;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\ReqShield\CompiledValidator;
use Infocyph\ReqShield\Contracts\DatabaseProvider;
use Infocyph\ReqShield\Schema\SchemaRegistry;
use Infocyph\ReqShield\Support\ValidatorProfile;
use Infocyph\ReqShield\Validator;

/**
 * Creates native ReqShield validators from Foundation-owned named schemas or
 * application-owned rule arrays.
 *
 * Rule execution, sanitization, casting, schema compilation and validation
 * semantics remain ReqShield responsibilities. Foundation only resolves the
 * application schema and applies its configured profile.
 * @api
 */
final readonly class ValidatorFactory
{
    public function __construct(
        private ConfigRepository $config,
        private SchemaRegistry $schemas,
        private ?DatabaseProvider $database = null,
    ) {}

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidValidatorProfileException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\DatabaseProviderRequiredException
     * @throws \Infocyph\ReqShield\Exceptions\CastException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenValidatorException
     */
    public function compile(string $schema): CompiledValidator
    {
        return new CompiledValidator($this->make($schema));
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidValidatorProfileException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\DatabaseProviderRequiredException
     * @throws \Infocyph\ReqShield\Exceptions\CastException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenValidatorException
     */
    public function make(string $schema): Validator
    {
        $schema = trim($schema);

        return $this->makeRules($this->rules($schema), $this->overrides($schema));
    }

    /**
     * Create a ReqShield validator from application-owned rules while retaining
     * Foundation validation.defaults and optional per-request overrides.
     *
     * @param array<string,mixed> $rules
     * @param array<string,mixed> $overrides
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidValidatorProfileException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     * @throws \Infocyph\ReqShield\Exceptions\DatabaseProviderRequiredException
     * @throws \Infocyph\ReqShield\Exceptions\CastException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Infocyph\ReqShield\Exceptions\FrozenValidatorException
     */
    public function makeRules(array $rules, array $overrides = []): Validator
    {
        $defaults = ValueNormalizer::associativeArray($this->config->get('validation.defaults', []));
        $profile = ValidatorProfile::fromArray(array_replace([
            'fail_fast' => $this->config->get('validation.fail_fast', true),
        ], $defaults));
        if ($overrides !== []) {
            $profile = $profile->overlay($overrides);
        }

        return $profile->apply(Validator::make($rules, $this->database));
    }

    /** @return array<string, mixed> */
    private function overrides(string $schema): array
    {
        $configured = $this->config->get('validation.overrides', []);

        // Integer array keys were never part of the named override contract.
        if (!is_array($configured) || (string) (int) $schema === $schema) {
            return [];
        }

        return ValueNormalizer::associativeArray($configured[$schema] ?? null);
    }

    /**
     * @return array<string, mixed>
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Infocyph\ReqShield\Exceptions\InvalidSchemaException
     */
    private function rules(string $schema): array
    {
        $rules = $this->schemas->schema($schema);
        if ($rules === null || $rules === []) {
            throw new ConfigurationException(sprintf('Validation schema "%s" is not defined.', $schema));
        }

        return $rules;
    }
}
