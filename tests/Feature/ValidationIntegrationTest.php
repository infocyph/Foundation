<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Validation\FormRequest;
use Infocyph\Foundation\Validation\ValidatorFactory;
use Infocyph\ReqShield\CompiledValidator;
use Infocyph\ReqShield\Exceptions\FrozenSchemaRegistryException;
use Infocyph\ReqShield\Exceptions\InputLimitException;
use Infocyph\ReqShield\Exceptions\InvalidValidatorProfileException;
use Infocyph\ReqShield\Schema\SchemaRegistry;
use Infocyph\ReqShield\Support\ValidationContext;
use Infocyph\Runwire\Runtime\Enum\RuntimeDriver;
use Infocyph\Runwire\RuntimeCapabilities;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\Webrick\Request\Request;

final class FoundationValidationUserData
{
    public int $age = 0;

    public string $email = '';

    /** @var array<string,mixed> */
    public array $profile = [];
}

it('accepts validation policy only from documented defaults and schema overrides', function (): void {
    $app = Foundation::web([
        'validation' => [
            'schemas' => [
                'users.store' => ['email' => 'required|email'],
            ],
        ],
    ])->boot();

    $result = $app->make(ValidatorFactory::class)->make('users.store')->validate([
        'email' => 'ada@example.com',
        'extra' => 'retained',
    ]);

    expect($result->fails())->toBeFalse()
        ->and($result->errors())->not->toHaveKey('extra');
});

it('exposes native ReqShield runtime features through the thin Foundation validator factory', function (): void {
    $app = Foundation::web([
        'validation' => [
            'defaults' => [
                'nested' => true,
                'nested_mode' => 'required',
                'messages' => [
                    'profile.name.required' => 'Profile Name is required.',
                ],
            ],
            'overrides' => [
                'users.store' => ['strip_unknown' => true],
                'users.strict' => ['strict' => true],
                'users.dto' => ['dto' => FoundationValidationUserData::class],
            ],
            'schemas' => [
                'users.store' => [
                    'email' => [
                        'rules' => 'required|email',
                        'sanitize' => ['trim', 'lowercase'],
                    ],
                    'age' => [
                        'rules' => 'required|integer|min:18',
                        'cast' => 'integer',
                    ],
                    'profile.name' => [
                        'rules' => 'required|string|min:3',
                        'alias' => 'Profile Name',
                    ],
                ],
                'users.strict' => ['email' => 'required|email'],
                'users.dto' => [
                    'email' => 'required|email',
                    'age' => [
                        'rules' => 'required|integer|min:18',
                        'cast' => 'integer',
                    ],
                ],
            ],
        ],
    ])->boot();

    $factory = $app->make(ValidatorFactory::class);
    $result = $factory->make('users.store')->validate([
        'email' => '  ADA@EXAMPLE.COM  ',
        'age' => '21',
        'profile' => ['name' => 'Ada'],
        'extra' => 'discard-me',
    ]);

    expect($result->fails())->toBeFalse()
        ->and($result->typed())->toBe([
            'email' => 'ada@example.com',
            'age' => 21,
            'profile.name' => 'Ada',
        ]);

    $dtoResult = $factory->make('users.dto')->validate([
        'email' => 'ada@example.com',
        'age' => '21',
    ]);
    expect($dtoResult->toDTO())->toBeInstanceOf(FoundationValidationUserData::class);

    $validator = $factory->make('users.store');
    $schema = $validator->exportSchema('introspection');
    expect($schema['email'])->toMatchArray(['sanitizers' => ['trim', 'lowercase']])
        ->and($schema['age'])->toMatchArray(['cast' => 'integer']);

    $strict = $factory->make('users.strict')->validate([
        'email' => 'ada@example.com',
        'extra' => 'not-allowed',
    ]);
    expect($strict->fails())->toBeTrue()
        ->and($strict->errors())->toHaveKey('extra');

    $after = $factory->make('users.store')
        ->after(function (ValidationContext $context): void {
            if ($context->get('email') === 'blocked@example.com') {
                $context->addError('email', 'Blocked sender.');
            }
        });

    expect($after->validate([
        'email' => 'blocked@example.com',
        'age' => 21,
        'profile' => ['name' => 'Ada'],
    ])->fails())->toBeTrue();
});

it('isolates FormRequest overrides and native ReqShield profiles across reused validation calls', function (): void {
    $app = Foundation::web([
        'validation' => [
            'defaults' => [
                'sanitizers' => ['email' => ['trim', 'lowercase']],
                'casts' => ['age' => 'integer'],
                'messages' => ['email.required' => 'Email required by default.'],
            ],
        ],
    ])->boot();

    $factory = $app->make(ValidatorFactory::class);
    $form = new class ($factory) extends FormRequest {
        #[\Override]
        protected function options(Request $request): array
        {
            unset($request);

            return [
                'strip_unknown' => true,
                'dto' => FoundationValidationUserData::class,
                'limits' => ['max_fields' => 4],
            ];
        }

        #[\Override]
        protected function rules(Request $request): array
        {
            unset($request);

            return ['email' => 'required|email', 'age' => 'required|integer'];
        }
    };
    $request = static fn(array $post): Request => Request::fake(
        post: foundationStringMap($post),
        method: 'POST',
        headers: ['Host' => 'localhost'],
    );

    $first = $form->validate($request([
        'email' => '  FIRST@EXAMPLE.TEST  ',
        'age' => '21',
        'ignored' => 'secret',
    ]));
    $dto = $first->toDTO();
    \PHPUnit\Framework\Assert::assertInstanceOf(FoundationValidationUserData::class, $dto);

    expect($first->passes())->toBeTrue()
        ->and($first->typed())->toBe(['email' => 'first@example.test', 'age' => 21])

        ->and($dto->email)->toBe('first@example.test')
        ->and($dto->age)->toBe(21)
        ->and($form->validate($request([
            'email' => '  SECOND@EXAMPLE.TEST  ',
            'age' => '22',
            'ignored' => 'other',
        ]))->typed())->toBe(['email' => 'second@example.test', 'age' => 22])
        ->and($form->validate($request(['age' => '21']))->first('email'))
        ->toBe('Email required by default.');

    // A request-only DTO/strip policy must not leak to another validator
    // resolved from the same long-lived Foundation factory.
    $plain = $factory->makeRules(['email' => 'required|email'], [
        'sanitizers' => ['email' => ['trim']],
    ])->validate(['email' => '  UPPER@EXAMPLE.TEST  ']);
    $defaults = $factory->makeRules(['email' => 'required|email'])
        ->validate(['email' => '  LOWER@EXAMPLE.TEST  ']);

    expect($plain->typed()['email'] ?? null)->toBe('UPPER@EXAMPLE.TEST')
        ->and($plain->toDTO())->not->toBeInstanceOf(FoundationValidationUserData::class)
        ->and($defaults->typed()['email'] ?? null)->toBe('lower@example.test')
        ->and($defaults->toDTO())->not->toBeInstanceOf(FoundationValidationUserData::class);
});

it('freezes named validation schema topology at application composition', function (): void {
    $app = Foundation::web([
        'validation' => [
            'schemas' => [
                'users.profile' => [
                    'email' => 'required|email',
                ],
            ],
            'extend' => [
                'users.profile' => [
                    'name' => 'required|string|min:2',
                ],
            ],
        ],
    ])->boot();

    $registry = $app->make(SchemaRegistry::class);

    expect($registry->isFrozen())->toBeTrue()
        ->and($registry->schema('users.profile'))->toBe([
            'email' => 'required|email',
            'name' => 'required|string|min:2',
        ])
        ->and(fn() => $registry->define('runtime.schema', ['id' => 'required']))
        ->toThrow(FrozenSchemaRegistryException::class);
});

it('keeps non-database validation lazy and enforces ReqShield input bounds', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-validation-lazy-' . bin2hex(random_bytes(6));
    $databaseDirectory = $basePath . '/database';
    mkdir($databaseDirectory, 0775, true);
    $database = $databaseDirectory . '/unused.sqlite';

    try {
        $app = Foundation::web([
            'app' => ['base_path' => $basePath],
            'database' => [
                'default' => 'main',
                'connections' => [
                    'main' => [
                        'driver' => 'sqlite',
                        'database' => $database,
                    ],
                ],
            ],
            'validation' => [
                'schemas' => [
                    'users.email' => ['email' => 'required|email'],
                ],
            ],
        ])->boot();

        $factory = $app->make(ValidatorFactory::class);
        $result = $factory->make('users.email')->validate([
            'email' => 'ada@example.test',
        ]);

        expect($result->passes())->toBeTrue()
            ->and(is_file($database))->toBeFalse()
            ->and(fn() => $factory->makeRules(
                ['email' => 'required|email'],
                ['limits' => ['max_fields' => 1]],
            )->validate([
                'email' => 'ada@example.test',
                'extra' => 'bounded',
            ]))->toThrow(InputLimitException::class);
    } finally {
        if (is_file($database)) {
            unlink($database);
        }
        is_dir($databaseDirectory) && rmdir($databaseDirectory);
        is_dir($basePath) && rmdir($basePath);
    }
});

it('keeps frozen compiled validator state isolated across sequential and Fiber reuse', function (): void {
    $app = Foundation::web([
        'validation' => [
            'schemas' => [
                'users.email' => [
                    'email' => [
                        'rules' => 'required|email',
                        'sanitize' => ['trim', 'lowercase'],
                    ],
                ],
            ],
        ],
    ])->boot();

    $factory = $app->make(ValidatorFactory::class);
    $builder = $factory->make('users.email')->after(
        static function (ValidationContext $context): void {
            expect(Fiber::suspend($context->get('email')))->toBeNull();
        },
    );
    $compiled = new CompiledValidator($builder);

    $sequential = $factory->compile('users.email');
    expect($sequential->validate(['email' => ' FIRST@EXAMPLE.TEST '])->typed()['email'] ?? null)
        ->toBe('first@example.test')
        ->and($sequential->validate(['email' => ' SECOND@EXAMPLE.TEST '])->typed()['email'] ?? null)
        ->toBe('second@example.test');

    $fiberA = new Fiber(
        static fn(): array => $compiled->validate([
            'email' => ' A@EXAMPLE.TEST ',
        ])->typed(),
    );
    $fiberB = new Fiber(
        static fn(): array => $compiled->validate([
            'email' => ' B@EXAMPLE.TEST ',
        ])->typed(),
    );

    expect($fiberA->start())->toBe('a@example.test')
        ->and($fiberB->start())->toBe('b@example.test');

    $fiberA->resume();
    $fiberB->resume();

    expect(foundationStringMap($fiberA->getReturn())['email'] ?? null)->toBe('a@example.test')
        ->and(foundationStringMap($fiberB->getReturn())['email'] ?? null)->toBe('b@example.test');
});

it('applies native ReqShield profiles and exposes typed input and schema export directly', function (): void {
    $app = Foundation::web([
        'validation' => [
            'defaults' => [
                'sanitizers' => ['email' => ['trim', 'lowercase']],
                'casts' => ['age' => 'integer'],
            ],
            'schemas' => ['users.native' => ['email' => 'required|email', 'age' => 'required|integer']],
            'overrides' => ['users.native' => ['strict' => true]],
        ],
    ]);
    $factory = $app->make(ValidatorFactory::class);
    $validator = $factory->make('users.native');
    $result = $validator->validate(['email' => ' ADA@EXAMPLE.TEST ', 'age' => '21']);
    expect($result->passes())->toBeTrue()
        ->and($result->input()->string('email'))->toBe('ada@example.test')
        ->and($result->input()->int('age'))->toBe(21)
        ->and($validator->exportSchema())->toHaveKey('properties');

    expect(fn(): mixed => $factory->makeRules(['email' => 'required'], ['unknown_profile_option' => true]))
        ->toThrow(InvalidValidatorProfileException::class);
    expect(fn(): mixed => $factory->makeRules(['email' => 'required'], ['limits' => ['max_fields' => 0]]))
        ->toThrow(InvalidValidatorProfileException::class);
});

it('uses the same canonical schema name for native rules and Foundation profile overrides', function (): void {
    $app = Foundation::web([
        'validation' => [
            'schemas' => ['users.strict' => ['email' => 'required|email']],
            'overrides' => ['users.strict' => ['strict' => true]],
        ],
    ])->boot();
    $factory = $app->make(ValidatorFactory::class);
    $input = ['email' => 'ada@example.test', 'extra' => 'rejected'];

    expect($factory->make(' users.strict ')->validate($input)->errors())->toHaveKey('extra')
        ->and($factory->compile(' users.strict ')->validate($input)->errors())->toHaveKey('extra');
});


it('rejects foreign native validation ownership before application rule hooks run', function (): void {
    $app = Foundation::web()->boot();
    $form = new class ($app->make(ValidatorFactory::class)) extends FormRequest {
        public int $calls = 0;

        #[\Override]
        protected function rules(Request $request): array
        {
            unset($request);
            ++$this->calls;

            return ['email' => 'required|email'];
        }
    };
    $request = Request::fake(post: ['email' => 'ada@example.test'], method: 'POST');
    $foreign = RuntimeContext::fromCapabilities(
        new RuntimeCapabilities(RuntimeDriver::NATIVE),
        'foreign-validation',
        pid: (int) getmypid() + 1,
    );

    RunwireIntegration::share(null, null, static function () use ($form, $request): void {
        expect(fn() => $form->validate($request))->toThrow(LogicException::class, 'different process')
            ->and($form->calls)->toBe(0);
    }, $foreign);

    expect($form->validate($request)->passes())->toBeTrue()
        ->and($form->calls)->toBe(1);
});


it('retains the named profile string-key boundary for numeric schema names', function (): void {
    $registry = new SchemaRegistry();
    $registry->define('42', ['email' => 'required|email']);
    $registry->define('042', ['email' => 'required|email']);
    $factory = new ValidatorFactory(new ConfigRepository([
        'validation' => ['overrides' => [42 => ['strict' => true], '042' => ['strict' => true]]],
    ]), $registry->freeze());
    $input = ['email' => 'ada@example.test', 'extra' => 'present'];

    expect($factory->make('42')->validate($input)->passes())->toBeTrue()
        ->and($factory->make('042')->validate($input)->errors())->toHaveKey('extra');
});

it('fails closed on malformed or colliding configured schema definitions', function (mixed $schemas): void {
    foreach (['schemas', 'extend'] as $key) {
        $config = new ConfigRepository(['validation' => [$key => $schemas]]);
        expect(fn() => \Infocyph\Foundation\Validation\ValidationServiceProvider::schemaRegistry($config))
            ->toThrow(\Infocyph\ReqShield\Exceptions\InvalidSchemaException::class);
    }
})->with([
    'scalar' => ['invalid'],
    'invalid rule map' => [['users.profile' => 'required']],
    'invalid name' => [[' ' => ['email' => 'required']]],
    'duplicate normalized name' => [['users.profile' => ['email' => 'required'], ' users.profile ' => ['email' => 'email']]],
]);

it('preserves string schema keys through native normalization without PHP integer key coercion', function (): void {
    $registry = \Infocyph\Foundation\Validation\ValidationServiceProvider::schemaRegistry(new ConfigRepository([
        'validation' => ['schemas' => [' 42 ' => ['email' => 'required']]],
    ]));
    expect($registry->schema('42'))->toBe(['email' => 'required']);
});
