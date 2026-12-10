<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Authorization\Grant;

interface GrantStoreInterface
{
    /** Insert a new identity; reject duplicates. */
    public function create(AccessGrant $grant): void;

    /**
     * @return list<AccessGrant>
     */
    public function grantsForPrincipal(string $principalId): array;

    public function revoke(string $grantId): void;

}
