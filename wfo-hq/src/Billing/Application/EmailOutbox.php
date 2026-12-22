<?php

namespace WfoHq\Billing\Application;

use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;

/**
 * Billing emails are written in the same transaction as the change they report, and sent afterwards by the cron.
 * A failed send never undoes money. Customer emails are kept as "suppressed" while they are switched off.
 */
final class EmailOutbox
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly EmailOutboxRepository $outbox,
        private readonly MessageBuilder $messages,
        private readonly BillingSettings $settings,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, string> $facts
     * @return bool false when this dedupe key was already queued
     */
    public function queue(string $kind, string $dedupe, string $recipient, array $facts, ?int $companyId, ?int $invoiceId, bool $toCustomer = true): bool
    {
        if (trim($recipient) === '') {
            return false;
        }
        $message = $this->messages->build($kind, $facts);
        return $this->outbox->insert([
            'company_id' => $companyId,
            'invoice_id' => $invoiceId,
            'kind' => $kind,
            'dedupe' => substr($dedupe, 0, 80),
            'recipient' => substr($recipient, 0, 190),
            'subject' => mb_substr($message['subject'], 0, 190),
            'body' => $message['body'],
            'status' => $toCustomer && !$this->settings->customerEmailsOn() ? 'suppressed' : 'queued',
            'created_at' => Dates::toDb($this->clock->now()),
        ]);
    }

    /**
     * Sends what is due. Runs outside any transaction.
     *
     * @return array{sent: int, failed: int}
     */
    public function deliver(int $limit, MailSender $mail): array
    {
        $sent = 0;
        $failed = 0;
        foreach ($this->outbox->due($limit, self::MAX_ATTEMPTS) as $row) {
            $id = (int) $row['id'];
            if (!$this->outbox->claim($id)) {
                continue;
            }
            $error = $mail->send((string) $row['recipient'], (string) $row['subject'], (string) $row['body']);
            if ($error === '') {
                $this->outbox->markSent($id, $this->clock->now());
                $sent++;
            } else {
                $this->outbox->markFailed($id, $error);
                $failed++;
            }
        }
        return ['sent' => $sent, 'failed' => $failed];
    }

    public function retry(int $id): bool
    {
        return $this->outbox->retry($id);
    }

    /** @return list<array<string, string|null>> */
    public function recent(int $limit = 30): array
    {
        return $this->outbox->recent($limit);
    }

    public function failedCount(): int
    {
        return $this->outbox->failedCount();
    }
}
