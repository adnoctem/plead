<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Connection;

/**
 * Local-state helpers for mail addresses. The live server is the source of
 * truth; this only keeps the audit tables coherent when an address identity
 * changes (e.g. mail:address:rename).
 */
final class MailAddressRepository
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $server,
    ) {}

    /**
     * Move every local record of an address to its new name. Only rows that
     * key on the mailbox address itself are touched; recipient memberships in
     * other groups are left alone (they reference addresses, not mailboxes).
     */
    public function renameLocal(string $oldEmail, string $newEmail): void
    {
        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            foreach (['auto_replies' => 'email', 'mail_aliases' => 'email', 'mail_recipients' => 'list_email', 'inbox_deputies' => 'email'] as $table => $column) {
                $statement = $pdo->prepare("UPDATE {$table} SET {$column} = :new_email WHERE server = :server AND {$column} = :old_email");
                $statement->execute(['new_email' => $newEmail, 'server' => $this->server, 'old_email' => $oldEmail]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();

            throw $e;
        }
    }
}
