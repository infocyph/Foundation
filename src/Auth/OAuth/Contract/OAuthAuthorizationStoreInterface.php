<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\OAuth\Contract;

use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationStoreInterface as EpicryptAuthorizationStore;

/** Application administration extends the native protocol persistence contract. */
interface OAuthAuthorizationStoreInterface extends EpicryptAuthorizationStore
{
    /** @return list<OAuthAuthorizationRecord> */
    public function recent(int $limit = 100, ?string $clientId = null): array;

    /** @return array{record:?OAuthAuthorizationRecord,changed:bool} */
    public function revokeWithResult(string $authorizationId, int $revokedAt): array;
}
