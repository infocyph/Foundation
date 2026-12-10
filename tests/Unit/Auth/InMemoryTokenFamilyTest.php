<?php

declare(strict_types=1);

use Infocyph\Foundation\Auth\Authentication\RememberMe\RememberTokenRecord;
use Infocyph\Foundation\Auth\Authentication\TokenAuth\RefreshTokenRecord;
use Infocyph\Foundation\Auth\Support\InMemoryRefreshTokenStore;
use Infocyph\Foundation\Auth\Support\InMemoryRememberTokenStore;
use Infocyph\Foundation\Testing\FrozenClock;

it('retains typed refresh and remember family revocation and rotation semantics', function (): void {
    $clock = new FrozenClock(100);
    $refresh = new InMemoryRefreshTokenStore($clock);
    $first = new RefreshTokenRecord('hash', null, null, 'a', 'owner', 'family', 90, 200);
    $next = new RefreshTokenRecord('hash2', null, null, 'b', 'owner', 'family', 100, 200);
    $refresh->save($first);
    expect($refresh->rotateIfActive($first, $next))->toBeTrue()
        ->and($refresh->rotateIfActive($first, $next))->toBeFalse()
        ->and($refresh->find('a')?->rotatedAt)->toBe(100);
    $clock->advance(1);
    $refresh->revokeFamily('family');
    expect($refresh->wasFamilyRevoked('family'))->toBeTrue()
        ->and($refresh->find('a')?->revokedAt)->toBe(101)
        ->and($refresh->find('b')?->revokedAt)->toBe(101)
        ->and(fn() => $refresh->save(new RefreshTokenRecord('hash3', null, null, 'new', 'owner', 'family', 101, 200)))->toThrow(LogicException::class);

    $remember = new InMemoryRememberTokenStore($clock);
    $record = new RememberTokenRecord('device', 'selector', 'hash', 'c', 'owner', 'other', 90, 200);
    $remember->save($record);
    expect($remember->markUsed($record, 101)?->lastUsedAt)->toBe(101);
    expect($remember->findBySelector('selector')?->lastUsedAt)->toBe(101);
    $remember->revokeFamily('other');
    expect($remember->markUsed($record, 102))->toBeNull()
        ->and($remember->wasFamilyRevoked('other'))->toBeTrue()
        ->and($remember->find('c')?->revokedAt)->toBe(101)
        ->and(fn() => $remember->save(new RememberTokenRecord('device', 'selector2', 'hash2', 'new', 'owner', 'other', 101, 200)))->toThrow(LogicException::class);
});
