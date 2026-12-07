<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth;

use Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller;
use Infocyph\Foundation\Database\AuthSchema\AuthTables;
use Infocyph\Foundation\Database\DBLayerFactory;

final readonly class AuthPruner
{
    public function __construct(
        private DBLayerFactory $database,
        private AuthTables $tables,
        private AuthSchemaInstaller $schema,
        private bool $oauthEnabled = false,
    ) {}

    /**
     * @return array<string,int>
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    public function prune(?string $connection = null, int $retentionHours = 24): array
    {
        if ($retentionHours < 0) {
            throw new \InvalidArgumentException('Auth prune retention hours cannot be negative.');
        }
        $readiness = $this->schema->readiness($connection);
        if (!$readiness['installed']) {
            throw new \RuntimeException(
                'Authentication schema is not installed; provision it with the Core AuthSchemaInstaller before pruning.',
            );
        }

        $db = $this->database->connection($connection);
        $now = time();
        $retainedBefore = $now - ($retentionHours * 3600);
        $table = fn(string $name): string => $this->table($db, $name);

        $counts = [
            'sessions' => $db->delete(
                'DELETE FROM ' . $table($this->tables->sessions()) . ' WHERE expires_at < ?',
                [$now],
            ),
            'password_resets' => $db->delete(
                'DELETE FROM ' . $table($this->tables->passwordResets())
                . ' WHERE expires_at < ? OR (consumed_at IS NOT NULL AND consumed_at < ?)',
                [$now, $retainedBefore],
            ),
            'email_verifications' => $db->delete(
                'DELETE FROM ' . $table($this->tables->emailVerifications())
                . ' WHERE expires_at < ? OR (consumed_at IS NOT NULL AND consumed_at < ?)',
                [$now, $retainedBefore],
            ),
            'remember_tokens' => $db->delete(
                'DELETE FROM ' . $table($this->tables->rememberTokens())
                . ' WHERE expires_at < ? OR (revoked_at IS NOT NULL AND revoked_at < ?)',
                [$now, $retainedBefore],
            ),
            'refresh_tokens' => $db->delete(
                'DELETE FROM ' . $table($this->tables->refreshTokens())
                . ' WHERE expires_at < ? OR (revoked_at IS NOT NULL AND revoked_at < ?)',
                [$now, $retainedBefore],
            ),
            'grants' => $db->delete(
                'DELETE FROM ' . $table($this->tables->grants())
                . ' WHERE (expires_at IS NOT NULL AND expires_at < ?) OR (revoked_at IS NOT NULL AND revoked_at < ?)',
                [$now, $retainedBefore],
            ),
            'passkeys' => $db->delete(
                'DELETE FROM ' . $table($this->tables->passkeyCredentials())
                . ' WHERE revoked_at IS NOT NULL AND revoked_at < ?',
                [$retainedBefore],
            ),
            'devices' => $db->delete(
                'DELETE FROM ' . $table($this->tables->devices())
                . ' WHERE revoked_at IS NOT NULL AND revoked_at < ?',
                [$retainedBefore],
            ),
            'lockouts' => $db->delete(
                'DELETE FROM ' . $table($this->tables->lockouts()) . ' WHERE until_at IS NOT NULL AND until_at < ?',
                [$now],
            ),
        ];

        if ($this->oauthEnabled) {
            $counts['oauth_authorization_codes'] = $db->delete(
                'DELETE FROM ' . $table($this->tables->oauthAuthorizationCodes()) . ' WHERE expires_at < ?',
                [$now],
            );
            // Rotated/revoked refresh rows are deliberately retained until expiry so replay detection remains authoritative.
            $counts['oauth_refresh_tokens'] = $db->delete(
                'DELETE FROM ' . $table($this->tables->oauthRefreshTokens()) . ' WHERE expires_at < ?',
                [$now],
            );
            $counts['oauth_access_revocations'] = $db->delete(
                'DELETE FROM ' . $table($this->tables->oauthAccessRevocations()) . ' WHERE expires_at < ?',
                [$now],
            );
        }

        return $counts;
    }

    /**
     * @throws \RuntimeException
     */
    private function table(\Infocyph\DBLayer\Connection\Connection $connection, string $table): string
    {
        $prefix = $connection->getTablePrefix();
        $physical = $prefix !== '' && !str_starts_with($table, $prefix) ? $prefix . $table : $table;
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $physical) !== 1) {
            throw new \RuntimeException(sprintf('Unsafe authentication table identifier "%s".', $physical));
        }

        return $physical;
    }
}
