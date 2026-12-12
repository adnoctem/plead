<?php

declare(strict_types=1);

namespace App\Inbox;

use App\Reconciler\MailGroupReconciler;
use App\Repository\AutoReplyRepository;
use App\Repository\SyncLogRepository;
use Psr\Log\LoggerInterface;

/**
 * Cleans up inbox-defined absences once their end date has passed.
 *
 * Plesk expires the auto-reply itself natively (end_date), but a deputy
 * forwarding has no end date and stays active until it is removed - so the
 * watcher removes it explicitly and disables the reply row (audit trail).
 * Runs even when the inbox feature is disabled, so leftover forwardings from
 * a previous configuration still get cleaned up.
 */
final class InboxExpiry
{
    public function __construct(
        private readonly AutoReplyRepository $autoReplies,
        private readonly MailGroupReconciler $forwardings,
        private readonly SyncLogRepository $syncLog,
        private readonly LoggerInterface $logger,
        private readonly bool $dryRun,
    ) {}

    public function activateDueDeputies(?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        foreach ($this->autoReplies->dueDeputies($now) as $candidate) {
            $email = $candidate['email'];
            $deputy = $candidate['deputy_email'];

            try {
                $this->forwardings->adoptForAbsence($email, $deputy);
                $this->autoReplies->activateDeputy($email, $deputy, $now);
            } catch (\Throwable $e) {
                $this->logger->error('Unable to activate deputy for {email}: {error}', [
                    'email' => $email,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** @return int number of expired entries cleaned up */
    public function expire(?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();

        $count = 0;
        foreach ($this->autoReplies->endedInboxEntries($now) as $row) {
            $email = (string) $row['email'];
            $deputy = trim((string) ($row['deputy_email'] ?? ''));

            $logId = $this->syncLog->logPending('auto_reply', $email, 'expire', [
                'source' => 'inbox',
                'deputy' => $deputy,
                'end' => (string) $row['end_date'],
            ]);

            $disabled = $this->autoReplies->disable($email, (string) $row['end_date'], $deputy);
            $this->syncLog->resolve($logId, $this->dryRun ? 'dry-run' : 'ok');

            if (null === $disabled) {
                continue;
            }

            $this->logger->info('Inbox absence for {email} with deputy {deputy} expired.', [
                'email' => $email,
                'deputy' => '' === $deputy ? '(none)' : $deputy,
            ]);

            ++$count;
        }

        return $count;
    }
}
