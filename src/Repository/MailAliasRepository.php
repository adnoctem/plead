<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Connection;
use App\Util\DateNormalizer;

final class MailAliasRepository
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $server,
    ) {}

    /** Import observed history without overwriting a concurrent intent. */
    public function recordObserved(string $email, string $alias, bool $removed): void
    {
        $statement = $this->connection->pdo()->prepare(
            'INSERT INTO mail_aliases (server, email, alias_email, removed_at, reconciled, reconciled_at, updated_at)
             VALUES (:server, :owner, :member, :removed, 1, :now, :now)
             ON CONFLICT DO NOTHING',
        );
        $now = DateNormalizer::now();
        $statement->execute([
            'server' => $this->server, 'owner' => $email, 'member' => $alias,
            'removed' => $removed ? $now : null, 'now' => $now,
        ]);
    }

    /** Add or re-activate an alias for a mailbox. */
    public function upsertActive(string $email, string $aliasEmail): void
    {
        // Every local change records a fresh intent: the row is flagged dirty
        // until the reconciler confirms it on Plesk.
        $statement = $this->connection->pdo()->prepare(
            <<<'SQL'
                INSERT INTO mail_aliases (server, email, alias_email, removed_at, reconciled, reconciled_at, updated_at)
                VALUES (:server, :email, :alias_email, NULL, 0, NULL, :updated_at)
                ON CONFLICT(server, email, alias_email) DO UPDATE SET
                    removed_at = NULL,
                    reconciled = 0,
                    reconciled_at = NULL,
                    updated_at = :updated_at
                SQL,
        );
        $statement->execute([
            'server' => $this->server,
            'email' => $email,
            'alias_email' => $aliasEmail,
            'updated_at' => DateNormalizer::now(),
        ]);
    }

    /** Soft-delete an alias, preserving history. */
    public function remove(string $email, string $aliasEmail): void
    {
        $statement = $this->connection->pdo()->prepare(
            <<<'SQL'
                INSERT INTO mail_aliases (server, email, alias_email, removed_at, reconciled, reconciled_at, updated_at)
                VALUES (:server, :email, :alias_email, :removed_at, 0, NULL, :updated_at)
                ON CONFLICT(server, email, alias_email) DO UPDATE SET
                    removed_at = COALESCE(removed_at, :removed_at),
                    reconciled = 0,
                    reconciled_at = NULL,
                    updated_at = :updated_at
                SQL,
        );
        $statement->execute([
            'server' => $this->server,
            'email' => $email,
            'alias_email' => $aliasEmail,
            'removed_at' => DateNormalizer::now(),
            'updated_at' => DateNormalizer::now(),
        ]);
    }

    /** @return string[] currently active alias addresses for a mailbox */
    public function activeAliases(string $email): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT alias_email FROM mail_aliases
             WHERE server = :server AND email = :email AND removed_at IS NULL
             ORDER BY alias_email',
        );
        $statement->execute(['server' => $this->server, 'email' => $email]);

        return array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'alias_email');
    }

    /**
     * Mailboxes with at least one alias awaiting confirmation on Plesk.
     *
     * @return string[]
     */
    public function unreconciledLists(): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT DISTINCT email FROM mail_aliases
             WHERE server = :server AND reconciled = 0
             ORDER BY email',
        );
        $statement->execute(['server' => $this->server]);

        return array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'email');
    }

    /** @param null|string[] $applied membership observed or applied on Plesk */
    public function markListReconciled(string $email, ?array $applied = null): void
    {
        $applied ??= $this->activeAliases($email);
        $statement = $this->connection->pdo()->prepare(
            'WITH matches AS (
                SELECT alias_email, ((removed_at IS NULL) = (alias_email IN (SELECT value FROM json_each(:applied)))) AS confirmed
                FROM mail_aliases WHERE server = :server AND email = :owner
             )
             UPDATE mail_aliases SET reconciled = matches.confirmed,
                 reconciled_at = CASE WHEN matches.confirmed THEN :now ELSE NULL END
             FROM matches WHERE server = :server AND email = :owner
                 AND mail_aliases.alias_email = matches.alias_email',
        );
        $statement->execute([
            'applied' => json_encode(array_values($applied), JSON_THROW_ON_ERROR),
            'server' => $this->server, 'owner' => $email, 'now' => DateNormalizer::now(),
        ]);
    }

    /** @return string[] email addresses of every mailbox plead manages aliases for */
    public function managedLists(): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT DISTINCT email FROM mail_aliases
             WHERE server = :server
             ORDER BY email',
        );
        $statement->execute(['server' => $this->server]);

        return array_column($statement->fetchAll(\PDO::FETCH_ASSOC), 'email');
    }

    public function hasHistory(string $email): bool
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT COUNT(*) FROM mail_aliases WHERE server = :server AND email = :email',
        );
        $statement->execute(['server' => $this->server, 'email' => $email]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * @return array<int, array{alias_email: string, removed_at: null|string, reconciled: string, updated_at: string}> full row history for a mailbox
     */
    public function history(string $email): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT alias_email, removed_at, reconciled, updated_at
             FROM mail_aliases
             WHERE server = :server AND email = :email
             ORDER BY removed_at IS NOT NULL, alias_email',
        );
        $statement->execute(['server' => $this->server, 'email' => $email]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * One row per mailbox with activity counts for mail:alias:list (--local).
     *
     * @return array<int, array<string, mixed>>
     */
    public function index(): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT email,
                    SUM(CASE WHEN removed_at IS NULL THEN 1 ELSE 0 END) AS active_count,
                    SUM(CASE WHEN removed_at IS NOT NULL THEN 1 ELSE 0 END) AS removed_count,
                    SUM(CASE WHEN reconciled = 0 THEN 1 ELSE 0 END) AS pending_count
             FROM mail_aliases
             WHERE server = :server
             GROUP BY email
             ORDER BY email',
        );
        $statement->execute(['server' => $this->server]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
