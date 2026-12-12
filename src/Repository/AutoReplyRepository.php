<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Connection;
use App\Util\DateNormalizer;

final class AutoReplyRepository
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $server,
    ) {}

    public function upsert(string $email, string $message, string $startDate, string $endDate, string $subject = '', string $format = '', string $deputyEmail = ''): void
    {
        // (Re)scheduling records a fresh intent: the previous reconcile state
        // no longer matches, so the row is flagged dirty for the watcher.
        $statement = $this->connection->pdo()->prepare(
            <<<'SQL'
                INSERT INTO auto_replies (server, email, message, start_date, end_date, subject, format, deputy_email, status, reconciled, reconciled_at, updated_at)
                VALUES (:server, :email, :message, :start_date, :end_date, :subject, :format, :deputy_email, 'scheduled', 0, NULL, :updated_at)
                ON CONFLICT(server, email) DO UPDATE SET
                    message = :message,
                    start_date = :start_date,
                    end_date = :end_date,
                    subject = :subject,
                    format = :format,
                    deputy_email = :deputy_email,
                    status = 'scheduled',
                    reconciled = 0,
                    reconciled_at = NULL,
                    updated_at = :updated_at
                SQL,
        );
        $statement->execute([
            'server' => $this->server,
            'email' => $email,
            'message' => $message,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'subject' => $subject,
            'format' => $format,
            'deputy_email' => $deputyEmail,
            'updated_at' => DateNormalizer::now(),
        ]);
    }

    /**
     * Mark an entry disabled. The row is deliberately kept - the status
     * column and the sync log form the audit trail - but reconciled is reset
     * so the watcher still has to push the disable to Plesk.
     *
     * @return null|array<string, mixed> the precise disable intent queued
     */
    public function disable(string $email, ?string $expectedEnd = null, ?string $expectedDeputy = null): ?array
    {
        $statement = $this->connection->pdo()->prepare(
            <<<'SQL'
                UPDATE auto_replies
                SET status = 'disabled',
                    reconciled = 0,
                    reconciled_at = NULL,
                    updated_at = :updated_at
                WHERE server = :server AND email = :email
                    AND (:expected_end IS NULL OR (end_date = :expected_end
                        AND deputy_email = :expected_deputy AND status = 'scheduled'))
                RETURNING *
                SQL,
        );
        $statement->execute([
            'server' => $this->server,
            'email' => $email,
            'expected_end' => $expectedEnd,
            'expected_deputy' => $expectedDeputy,
            'updated_at' => DateNormalizer::now(),
        ]);

        return $statement->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** @return null|array<string, mixed> */
    public function find(string $email): ?array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT email, message, start_date, end_date, subject, format, deputy_email, status, reconciled, reconciled_at, updated_at
             FROM auto_replies WHERE server = :server AND email = :email',
        );
        $statement->execute(['server' => $this->server, 'email' => $email]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return false === $row ? null : $row;
    }

    /**
     * Intents Plesk has not seen yet: scheduled replies whose start time has
     * arrived, plus entries waiting to be disabled.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pending(\DateTimeImmutable $now): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT email, message, start_date, end_date, subject, format, deputy_email, status, reconciled, reconciled_at, updated_at
             FROM auto_replies WHERE server = :server AND reconciled = 0 ORDER BY email',
        );
        $statement->execute(['server' => $this->server]);

        return $this->dueRows($statement->fetchAll(\PDO::FETCH_ASSOC), $now);
    }

    /**
     * Every entry that applies at the given time, reconciled or not - used by
     * the watcher's --full sweep to re-verify the server state.
     *
     * @return array<int, array<string, mixed>>
     */
    public function dueAll(\DateTimeImmutable $now): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT email, message, start_date, end_date, subject, format, deputy_email, status, reconciled, reconciled_at, updated_at
             FROM auto_replies WHERE server = :server ORDER BY email',
        );
        $statement->execute(['server' => $this->server]);

        return $this->dueRows($statement->fetchAll(\PDO::FETCH_ASSOC), $now);
    }

    /** @param null|array<string, mixed> $applied desired state sent to Plesk */
    public function markReconciled(string $email, string $reconciledAt, ?array $applied = null): void
    {
        $applied ??= $this->find($email);
        if (null === $applied) {
            return;
        }

        $fields = ['status', 'message', 'subject', 'format', 'start_date', 'end_date', 'deputy_email', 'updated_at'];
        $matches = implode(' AND ', array_map(static fn (string $field): string => $field.' = :'.$field, $fields));
        $statement = $this->connection->pdo()->prepare(
            "UPDATE auto_replies SET reconciled = ({$matches}),
                reconciled_at = CASE WHEN ({$matches}) THEN :reconciled_at ELSE NULL END
             WHERE server = :server AND email = :email",
        );
        $statement->execute(array_intersect_key($applied, array_flip($fields)) + [
            'reconciled_at' => $reconciledAt, 'server' => $this->server, 'email' => $email,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function allEntries(): array
    {
        $statement = $this->connection->pdo()->prepare(
            'SELECT email, message, start_date, end_date, subject, format, deputy_email, status, reconciled, reconciled_at, updated_at
             FROM auto_replies WHERE server = :server ORDER BY email',
        );
        $statement->execute(['server' => $this->server]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return list<array{email: string, deputy_email: string}> due forwarding candidates */
    public function dueDeputies(\DateTimeImmutable $now): array
    {
        $statement = $this->connection->pdo()->prepare(
            "SELECT email, deputy_email FROM auto_replies WHERE server = :server AND status = 'scheduled'
             AND deputy_email != '' AND julianday(:now) BETWEEN julianday(start_date) AND julianday(end_date)
             AND NOT EXISTS (SELECT 1 FROM mail_recipients WHERE server = auto_replies.server
                 AND list_email = email AND recipient_email = deputy_email COLLATE NOCASE AND removed_at IS NULL)",
        );
        $statement->execute(['server' => $this->server, 'now' => $now->format(\DateTimeInterface::ATOM)]);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Claim and queue only the route required by the current schedule. */
    public function activateDeputy(string $email, string $expectedDeputy, \DateTimeImmutable $now): void
    {
        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $insert = $pdo->prepare(
                "INSERT INTO mail_recipients (server, list_email, recipient_email, updated_at)
                 SELECT server, email, deputy_email, :now FROM auto_replies
                 WHERE server = :server AND email = :email AND status = 'scheduled'
                     AND deputy_email = :deputy AND julianday(:now) BETWEEN julianday(start_date) AND julianday(end_date)
                     AND NOT EXISTS (SELECT 1 FROM mail_recipients WHERE server = auto_replies.server
                         AND list_email = email AND recipient_email = deputy_email COLLATE NOCASE AND removed_at IS NULL)
                 ON CONFLICT(server, list_email, recipient_email) DO UPDATE SET
                     removed_at = NULL, reconciled = 0, reconciled_at = NULL, updated_at = :now
                 WHERE removed_at IS NOT NULL
                 RETURNING recipient_email",
            );
            $insert->execute(['server' => $this->server, 'email' => $email, 'deputy' => $expectedDeputy, 'now' => $now->format(\DateTimeInterface::ATOM)]);
            $deputy = $insert->fetchColumn();
            $insert->closeCursor();
            if (false !== $deputy) {
                $claim = $pdo->prepare(
                    'INSERT INTO inbox_deputies (server, email, deputy, active) VALUES (:server, :email, :deputy, 1)
                     ON CONFLICT(server, email, deputy) DO UPDATE SET active = 1',
                );
                $claim->execute(['server' => $this->server, 'email' => $email, 'deputy' => $deputy]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }

    /**
     * Scheduled inbox entries whose absence has ended and that still carry a
     * deputy forwarding: Plesk expires the auto-reply itself via end_date,
     * but forwarding has no end date and must be removed explicitly.
     *
     * @return array<int, array<string, mixed>>
     */
    public function endedInboxEntries(\DateTimeImmutable $now): array
    {
        $statement = $this->connection->pdo()->prepare(
            "SELECT email, message, start_date, end_date, subject, format, deputy_email, status, reconciled, reconciled_at, updated_at
             FROM auto_replies
             WHERE server = :server AND status = 'scheduled' AND deputy_email != ''",
        );
        $statement->execute(['server' => $this->server]);

        return array_values(array_filter(
            $statement->fetchAll(\PDO::FETCH_ASSOC),
            static fn (array $row): bool => new \DateTimeImmutable((string) $row['end_date']) < $now,
        ));
    }

    /**
     * A disabled entry applies whenever the watcher runs; a scheduled one only
     * once its start time has been reached (start_date is ISO 8601 with an
     * offset, so the comparison is done in PHP, not SQL).
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function dueRows(array $rows, \DateTimeImmutable $now): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => 'disabled' === $row['status']
                || new \DateTimeImmutable($row['start_date']) <= $now,
        ));
    }
}
