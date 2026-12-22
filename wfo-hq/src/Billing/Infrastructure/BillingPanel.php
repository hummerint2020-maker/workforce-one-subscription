<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\ActivationService;
use WfoHq\Billing\Application\InvoiceService;
use WfoHq\Billing\Application\PaymentService;
use WfoHq\Billing\Domain\Balance;
use WfoHq\Billing\Domain\InvoiceKind;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\Standing;
use WfoHq\Subscriptions\Domain\SubscriptionStatus;

/** On the company page, between the subscription and the licence: billing standing, activation, invoices. */
final class BillingPanel
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly ActivationService $activation,
        private readonly SubscriptionService $subscriptions,
        private readonly CompanyService $companies,
        private readonly Clock $clock,
    ) {
    }

    public function render(int $companyId): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            return;
        }
        $company = $this->companies->get($companyId);
        $s = $this->subscriptions->liveForCompany($companyId);
        echo '<h2>' . esc_html__('Billing', 'wfo-hq') . '</h2>';
        if ($company === null || $s === null) {
            echo '<p>' . esc_html__('No live subscription, so nothing to bill.', 'wfo-hq') . '</p>';
            return;
        }
        $now = $this->clock->now();
        echo '<table class="form-table">';
        if ($s->isBilling()) {
            $state = Standing::of($s, $this->subscriptions->durations(), $now);
            $next = Standing::next($s, $this->subscriptions->durations(), $now);
            self::row(__('Where it stands', 'wfo-hq'), $state->value . ($next !== null ? ' · ' . sprintf(__('%1$s from %2$s', 'wfo-hq'), $next[0]->value, Time::show(Dates::toDb($next[1]))) : ''));
        } else {
            self::row(__('Where it stands', 'wfo-hq'), __('Set by hand: billing does not change the status.', 'wfo-hq'));
        }
        $credit = $this->invoices->creditOf($s->id);
        if ($credit > 0) {
            self::row(__('Credit', 'wfo-hq'), Minor::format($credit) . ' EGP ' . __('(taken off the next invoice)', 'wfo-hq'));
        }
        echo '</table>';

        if ($s->activatedAt === null && $s->periodEnd === null && $s->status !== SubscriptionStatus::Cancelled) {
            $c = $this->activation->conditions($companyId, $s);
            echo '<h3>' . esc_html__('Before the first period starts', 'wfo-hq') . '</h3><ul>';
            self::check($c['first_check'], __('The company site checked in with HQ', 'wfo-hq'));
            self::check($c['admin_access'], __('The company admin has access', 'wfo-hq'));
            self::check($c['paid_or_trial'], __('The first invoice is paid (or the company is on trial)', 'wfo-hq'));
            echo '</ul>';
            if (!$c['admin_access']) {
                echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
                AdminAction::field('wfohq_company_admin_confirm_' . $companyId, 'wfohq_company_admin_confirm');
                printf('<input type="hidden" name="company_id" value="%d">', (int) $companyId);
                printf('<p><input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('How you know (for example: they signed in on a call)', 'wfo-hq'));
                printf('<button class="button" type="submit">%s</button></p></form>', esc_html__('Confirm admin access', 'wfo-hq'));
            }
            if ($c['first_check'] && $c['admin_access'] && $c['paid_or_trial'] && !$c['archived'] && $s->isBilling()) {
                echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
                AdminAction::field('wfohq_billing_activate_' . $companyId, 'wfohq_billing_activate');
                printf('<input type="hidden" name="company_id" value="%d"><p><button class="button button-primary" type="submit">%s</button></p></form>', (int) $companyId, esc_html__('Start the first period now', 'wfo-hq'));
            }
        }

        $list = $this->invoices->forSubscription($s->id);
        echo '<h3>' . esc_html__('Invoices', 'wfo-hq') . '</h3>';
        if ($list === []) {
            echo '<p>' . esc_html__('No invoices yet.', 'wfo-hq') . '</p>';
        } else {
            echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__('Number', 'wfo-hq') . '</th><th>' . esc_html__('Kind', 'wfo-hq') . '</th><th>'
                . esc_html__('Amount', 'wfo-hq') . '</th><th>' . esc_html__('Still owed', 'wfo-hq') . '</th><th>' . esc_html__('Due', 'wfo-hq') . '</th><th>' . esc_html__('Status', 'wfo-hq') . '</th></tr></thead><tbody>';
            foreach ($list as $invoice) {
                $owed = $invoice->status === InvoiceStatus::Void ? 0 : max(0, Balance::of($invoice->amountMinor, $this->payments->forInvoice($invoice->id)));
                printf(
                    '<tr><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    esc_url(InvoicesPage::url($invoice->id)),
                    esc_html($invoice->number),
                    esc_html($invoice->kind->value),
                    esc_html(Minor::format($invoice->amountMinor)),
                    esc_html(Minor::format($owed)),
                    esc_html(Time::show(Dates::toDb($invoice->dueAt), 'Y-m-d')),
                    esc_html($invoice->status->value)
                );
            }
            echo '</tbody></table>';
        }

        if ($s->status === SubscriptionStatus::Cancelled) {
            return;
        }
        $hasInitial = false;
        foreach ($list as $invoice) {
            if ($invoice->kind === InvoiceKind::Initial && $invoice->status !== InvoiceStatus::Void) {
                $hasInitial = true;
            }
        }
        if (!$hasInitial && $s->periodEnd === null) {
            self::issueForm('wfohq_invoice_initial', $s->id, $companyId, __('Issue the first invoice', 'wfo-hq'));
        }
        if ($s->periodEnd !== null) {
            self::issueForm('wfohq_invoice_renewal', $s->id, $companyId, sprintf(__('Issue the renewal invoice (from %s)', 'wfo-hq'), Time::show(Dates::toDb($s->periodEnd), 'Y-m-d')));
        }
    }

    private static function issueForm(string $action, int $subscriptionId, int $companyId, string $label): void
    {
        $nonce = $action === 'wfohq_invoice_initial' ? 'wfohq_invoice_initial_' : 'wfohq_invoice_renewal_';
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '">';
        AdminAction::field($nonce . $subscriptionId, $action);
        printf('<input type="hidden" name="subscription_id" value="%d"><input type="hidden" name="company_id" value="%d">', (int) $subscriptionId, (int) $companyId);
        printf('<p><input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason', 'wfo-hq'));
        printf('<button class="button" type="submit">%s</button></p></form>', esc_html($label));
    }

    private static function check(bool $done, string $label): void
    {
        printf('<li>%s %s</li>', $done ? '&#10003;' : '&#9675;', esc_html($label));
    }

    private static function row(string $label, string $value): void
    {
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($label), esc_html($value));
    }
}
