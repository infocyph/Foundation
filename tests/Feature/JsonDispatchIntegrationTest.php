<?php

declare(strict_types=1);

use Infocyph\DBLayer\Pagination\CursorPaginator;
use Infocyph\Foundation\Http\JsonDispatch\Issue;
use Infocyph\Foundation\Http\JsonDispatch\JsonDispatchResponseFactory;
use Infocyph\Foundation\Http\Resource\JsonResource;
use Infocyph\Foundation\Http\Resource\ResourceCollection;
use Infocyph\Foundation\Testing\TestResponse;
use Infocyph\ReqShield\Support\ValidationResult;

it('emits JsonDispatch 3 success envelopes and resource transformations', function (): void {
    $factory = new JsonDispatchResponseFactory('example', '7.4.0');
    $resource = new class (['id' => 7, 'secret' => 'hidden']) extends JsonResource {
        /** @throws \UnexpectedValueException */
        #[\Override]
        public function resolve(): mixed
        {
            if (!is_array($this->resource)) {
                throw new \UnexpectedValueException('JSON resource must contain structured data.');
            }

            return ['id' => $this->resource['id'] ?? null];
        }
    };

    (new TestResponse($factory->success($resource)))->assertJsonPath('data', ['id' => 7]);

    $response = new TestResponse($factory->success(
        new ResourceCollection([$resource], static fn(mixed $item): mixed => $item),
        message: 'Ready',
    ));

    $response
        ->assertStatus(200)
        ->assertHeader('Content-Type', 'application/vnd.example.jd.v3+json; charset=utf-8')
        ->assertHeader('X-Api-Version-Selected', '7.4.0')
        ->assertHeader('Vary', 'Accept, X-Api-Version')
        ->assertJson([
            'status' => 'success',
            'message' => 'Ready',
            'data' => [['id' => 7]],
        ]);
    expect($response->status())->toBe(200);
});

it('keeps native semantic statuses and tunnels them only when explicitly configured', function (): void {
    $issue = new Issue('RATE_LIMITED', 'Too many requests', source: ['header' => 'Authorization']);
    $native = new TestResponse((new JsonDispatchResponseFactory())->fail([$issue], 429));
    $restricted = new TestResponse((new JsonDispatchResponseFactory(
        tunnelErrors: true,
    ))->error([
        new Issue('UPSTREAM_FAILED', 'Dependency unavailable'),
    ], 503));

    $native
        ->assertStatus(429)
        ->assertJsonPath('status', 'fail')
        ->assertJsonPath('status_code', 429);
    expect($native->response()->getHeaderLine('X-JD-Status-Code'))->toBe('');

    $restricted
        ->assertStatus(200)
        ->assertHeader('X-JD-Status-Code', '503')
        ->assertHeader('Cache-Control', 'no-store')
        ->assertJsonPath('status', 'error')
        ->assertJsonPath('status_code', 503);
});

it('maps ReqShield field failures without renormalizing validation output', function (): void {
    $response = new TestResponse((new JsonDispatchResponseFactory())->failureFromValidation(
        new ValidationResult([
            'profile.email' => ['The email is invalid.'],
            'items[0].sku' => ['The SKU is required.'],
        ]),
    ));

    $payload = $response->assertStatus(422)->json();
    $data = $payload['data'] ?? null;
    if (!is_array($data) || !array_is_list($data)) {
        throw new \UnexpectedValueException('Validation envelope must contain a list of errors.');
    }
    foreach ($data as $issue) {
        if (!is_array($issue) || !is_array($issue['source'] ?? null)) {
            throw new \UnexpectedValueException('Validation error must contain a structured source.');
        }
    }

    expect($data)->toHaveCount(2)
        ->and($data[0]['code'])->toBe('VALIDATION_FAILED')
        ->and($data[0]['source']['pointer'])->toBe('/profile/email')
        ->and($data[1]['source']['pointer'])->toBe('/items/0/sku');
});

it('preserves DBLayer cursor tokens and replaces existing cursor query values', function (): void {
    $cursor = 'opaque+/= token';
    $paginator = new CursorPaginator(
        items: [['id' => 2], ['id' => 3]],
        perPage: 2,
        cursor: 'current-token',
        nextCursor: $cursor,
        hasMore: true,
        previousCursor: 'previous-token',
        hasPrevious: true,
    );
    $response = new TestResponse((new JsonDispatchResponseFactory())->paginated(
        $paginator,
        '/users?filter=active&cursor=stale#results',
    ));
    $json = $response->json();

    \PHPUnit\Framework\Assert::assertIsArray(($json['_properties'] ?? null));
    \PHPUnit\Framework\Assert::assertIsArray(($json['_properties']['/data'] ?? null));

    \PHPUnit\Framework\Assert::assertIsArray(($json['_links'] ?? null));
    expect($json['_properties']['/data']['pagination'])->toBe([
        'mode' => 'cursor',
        'limit' => 2,
        'count' => 2,
        'has_more' => true,
        'next_cursor' => $cursor,
        'previous_cursor' => 'previous-token',
    ])->and($json['_links']['next'])
        ->toBe('/users?filter=active&cursor=opaque%2B%2F%3D%20token#results')
        ->and(substr_count(foundationFixtureString($json['_links']['next']), 'cursor='))
        ->toBe(1)
        ->and($json['_links']['previous'])
        ->toBe('/users?filter=active&cursor=previous-token#results');

    $repeated = new TestResponse((new JsonDispatchResponseFactory())->paginated(
        $paginator,
        '/users?filter.name=a+b&tag=a&tag=b&flag&%63ursor=old&cursor%5B%5D=older#results',
    ));
    $repeated->assertJsonPath('_links.next', '/users?filter.name=a+b&tag=a&tag=b&flag&cursor=opaque%2B%2F%3D%20token#results')
        ->assertJsonPath('_links.previous', '/users?filter.name=a+b&tag=a&tag=b&flag&cursor=previous-token#results');
});

it('rejects invalid issue and status combinations before rendering', function (): void {
    $factory = new JsonDispatchResponseFactory();

    $paginator = new CursorPaginator(items: [['id' => 1]], perPage: 2, cursor: null, nextCursor: null, hasMore: false);
    $transformed = false;
    $transform = static function (mixed $item) use (&$transformed): mixed {
        $transformed = true;

        return $item;
    };

    expect(fn() => new JsonDispatchResponseFactory("example\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn() => new Issue("BROKEN\n", 'Broken'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $factory->paginated($paginator, '/users', $transform, 204))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $factory->paginated($paginator, '/users', $transform, 205))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $factory->paginated($paginator, '/users', $transform, 400))->toThrow(InvalidArgumentException::class)
        ->and($transformed)->toBeFalse();

    expect(fn() => $factory->success([], 204))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => $factory->fail([], 422))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => $factory->error([new Issue('BROKEN', 'Broken')], 422))
        ->toThrow(InvalidArgumentException::class);
});

it('preserves the public mixed JSON success and JSON-path assertion contracts', function (): void {
    $factory = new JsonDispatchResponseFactory();
    foreach ([true, false, 1.25, 7, 'scalar', null] as $value) {
        $response = new TestResponse($factory->success($value));
        expect($response->assertJsonPath('data', $value))->toBe($response);
    }

    $serializable = new class implements JsonSerializable {
        #[\Override]
        public function jsonSerialize(): mixed
        {
            return ['id' => 13];
        }
    };
    (new TestResponse($factory->success($serializable)))->assertJsonPath('data', ['id' => 13]);
    $object = (object) ['id' => 17];
    $response = new TestResponse($factory->success($object));
    $response->assertJsonPath('data', ['id' => 17]);
    expect(fn() => $response->assertJsonPath('data', $object))->toThrow(RuntimeException::class);
});
