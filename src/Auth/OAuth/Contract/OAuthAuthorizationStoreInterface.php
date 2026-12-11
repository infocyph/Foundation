<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Contract;

use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationStoreInterface as EpicryptAuthorizationStore;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;

/** Application administration extends the native protocol persistence contract. */
interface OAuthAuthorizationStoreInterface extends EpicryptAuthorizationStore
{
    /** Bind a newly issued native authorization exactly once to its original authenticated epoch. */
    public function bindAccountEpoch(OAuthAuthorizationRecord $record, int $securityEpoch, AccountProviderInterface $accounts): bool;

    /** @return array{record:OAuthAuthorizationRecord,securityEpoch:int}|null */
    public function findBound(string $authorizationId): ?array;

    /** @return list<OAuthAuthorizationRecord> */
    public function recent(int $limit = 100, ?string $clientId = null): array;

    /** @return array{record:?OAuthAuthorizationRecord,changed:bool} */
    public function revokeWithResult(string $authorizationId, int $revokedAt): array;
}
