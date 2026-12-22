<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\EmailOutbox;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Flash;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Security\Capabilities;

/** Billing settings, the last run, a dry run, and the email outbox. */
final class BillingSettingsPage
{
    public const SLUG = 'wfo-hq-billing';

    public function __construct(private readonly BillingSettingsReader $settings, private readonly EmailOutbox $outbox)
    {
    }

    public static function url(): string
    {
        return Query::page(self::SLUG);
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>' . esc_html__('Billing settings', 'wfo-hq') . '</h1>';
        $old = Flash::render();
        $failed = $this->outbox->failedCount();
        if ($failed > 0) {
            printf('<div class="notice notice-warning inline"><p>%s</p></div>', esc_html(sprintf(_n('%d billing email could not be sent.', '%d billing emails could not be sent.', $failed, 'wfo-hq'), $failed)));
        }
        if (!wp_next_scheduled(BillingCron::TICK) || (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON)) {
            printf('<div class="notice notice-info inline"><p>%s</p></div>', esc_html__('Billing runs hourly through WP-Cron. On the HQ server, a system cron job that calls wp-cron.php every few minutes keeps it on time.', 'wfo-hq'));
        }

        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
        AdminAction::field('wfohq_billing_settings', 'wfohq_billing_settings');
        echo '<table class="form-table">';
        self::toggle('automation', __('Billing automation', 'wfo-hq'), $this->settings->automationOn(), __('Off: the hourly run only reports what it would do. On: it issues renewal invoices, starts first periods and moves statuses.', 'wfo-hq'));
        self::toggle('customer_emails', __('Emails to companies', 'wfo-hq'), $this->settings->customerEmailsOn(), __('Off: emails are kept in the list below and not sent. Turn on after the sender domain has SPF and DKIM.', 'wfo-hq'));
        self::toggle('trial_invoice', __('First invoice before a trial ends', 'wfo-hq'), $this->settings->trialInvoiceOn(), '');
        printf(
            '<tr><th>%s</th><td><input type="number" name="lead_days" min="0" max="60" value="%d"> <p class="description">%s</p></td></tr>',
            esc_html__('Days before the period ends', 'wfo-hq'),
            (int) ($old['lead_days'] ?? $this->settings->renewalLeadDays()),
            esc_html__('When the renewal invoice is issued.', 'wfo-hq')
        );
        printf(
            '<tr><th>%s</th><td><textarea name="instructions" rows="5" class="large-text">%s</textarea><p class="description">%s</p></td></tr>',
            esc_html__('How to pay', 'wfo-hq'),
            esc_textarea($old['instructions'] ?? $this->settings->paymentInstructions()),
            esc_html__('Shown at the end of every invoice email: the account or wallet to pay to, and what reference to write.', 'wfo-hq')
        );
        printf('<tr><th>%s</th><td><input type="text" name="from_name" value="%s" class="regular-text"></td></tr>', esc_html__('Sender name', 'wfo-hq'), esc_attr($old['from_name'] ?? BillingSettingsReader::fromName()));
        printf('<tr><th>%s</th><td><input type="email" name="from_email" value="%s" class="regular-text"><p class="description">%s</p></td></tr>', esc_html__('Sender address', 'wfo-hq'), esc_attr($old['from_email'] ?? BillingSettingsReader::fromEmail()), esc_html__('Empty: the WordPress default.', 'wfo-hq'));
        echo '</table>';
        printf('<p><button class="button button-primary" type="submit">%s</button></p></form>', esc_html__('Save settings', 'wfo-hq'));

        echo '<h2>' . esc_html__('Last billing run', 'wfo-hq') . '</h2>';
        $last = get_option(BillingSettingsReader::LAST_TICK);
        if (!is_array($last)) {
            echo '<p>' . esc_html__('Not run yet.', 'wfo-hq') . '</p>';
        } else {
            printf('<p>%s · %s</p>', esc_html(Time::show((string) ($last['at'] ?? ''))), esc_html(!empty($last['apply']) ? __('applied', 'wfo-hq') : __('dry run (nothing changed)', 'wfo-hq')));
            echo '<ul>';
            foreach (array_slice(is_array($last['actions'] ?? null) ? $last['actions'] : [], 0, 50) as $line) {
                echo '<li>' . esc_html((string) $line) . '</li>';
            }
            foreach (is_array($last['errors'] ?? null) ? $last['errors'] : [] as $line) {
                echo '<li style="color:#b32d2e">' . esc_html((string) $line) . '</li>';
            }
            echo '</ul>';
        }
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '" style="display:inline">';
        AdminAction::field('wfohq_billing_run', 'wfohq_billing_run');
        printf('<input type="hidden" name="apply" value="0"><button class="button" type="submit">%s</button></form> ', esc_html__('Dry run now', 'wfo-hq'));
        if ($this->settings->automationOn()) {
            echo '<form method="post" action="' . esc_url(AdminAction::url()) . '" style="display:inline">';
            AdminAction::field('wfohq_billing_run', 'wfohq_billing_run');
            printf('<input type="hidden" name="apply" value="1"><button class="button" type="submit">%s</button></form>', esc_html__('Run billing now', 'wfo-hq'));
        }

        echo '<h2>' . esc_html__('Billing emails', 'wfo-hq') . '</h2><table class="widefat striped"><thead><tr>';
        foreach ([__('When', 'wfo-hq'), __('Kind', 'wfo-hq'), __('To', 'wfo-hq'), __('Subject', 'wfo-hq'), __('Status', 'wfo-hq'), ''] as $head) {
            echo '<th>' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $rows = $this->outbox->recent(30);
        if ($rows === []) {
            echo '<tr><td colspan="6">' . esc_html__('No billing emails yet.', 'wfo-hq') . '</td></tr>';
        }
        foreach ($rows as $row) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td><details><summary>%s</summary><pre style="white-space:pre-wrap">%s</pre></details></td><td>%s</td><td>',
                esc_html(Time::show((string) $row['created_at'])),
                esc_html((string) $row['kind']),
                esc_html((string) $row['recipient']),
                esc_html((string) $row['subject']),
                esc_html((string) $row['body']),
                esc_html((string) $row['status'] . ((string) $row['last_error'] !== '' ? ' · ' . (string) $row['last_error'] : ''))
            );
            if ($row['status'] === 'failed') {
                echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
                AdminAction::field('wfohq_billing_email_retry_' . (int) $row['id'], 'wfohq_billing_email_retry');
                printf('<input type="hidden" name="email_id" value="%d"><button class="button-link" type="submit">%s</button></form>', (int) $row['id'], esc_html__('Send again', 'wfo-hq'));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private static function toggle(string $name, string $label, bool $on, string $help): void
    {
        printf(
            '<tr><th>%s</th><td><label><input type="checkbox" name="%s" value="1"%s> %s</label>%s</td></tr>',
            esc_html($label),
            esc_attr($name),
            checked($on, true, false),
            esc_html__('On', 'wfo-hq'),
            $help !== '' ? '<p class="description">' . esc_html($help) . '</p>' : ''
        );
    }
}
