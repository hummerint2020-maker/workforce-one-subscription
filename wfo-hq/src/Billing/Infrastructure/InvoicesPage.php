<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\EffectRepository;
use WfoHq\Billing\Application\InvoiceService;
use WfoHq\Billing\Application\PaymentService;
use WfoHq\Billing\Domain\Balance;
use WfoHq\Billing\Domain\Invoice;
use WfoHq\Billing\Domain\InvoiceStatus;
use WfoHq\Billing\Domain\PaymentKind;
use WfoHq\Billing\Domain\PaymentMethod;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Flash;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Money\Minor;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Subscriptions\Domain\BillingPeriod;

/** Invoices: the list with filters, and one invoice with its payments and forms. */
final class InvoicesPage
{
    public const SLUG = 'wfo-hq-invoices';

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly EffectRepository $effects,
        private readonly CompanyService $companies,
        private readonly PlanService $plans,
        private readonly Clock $clock,
    ) {
    }

    public static function url(int $invoiceId = 0): string
    {
        return Query::page(self::SLUG, $invoiceId > 0 ? ['invoice' => $invoiceId] : []);
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        echo '<div class="wrap">';
        $old = Flash::render();
        $id = Query::int('invoice');
        if ($id > 0) {
            $this->detail($id, $old);
        } else {
            $this->list();
        }
        echo '</div>';
    }

    private function list(): void
    {
        $status = Query::key('status');
        $search = Query::text('s');
        $page = max(1, Query::int('paged'));
        echo '<h1>' . esc_html__('Invoices', 'wfo-hq') . '</h1>';
        echo '<ul class="subsubsub">';
        $filters = ['' => __('All', 'wfo-hq'), 'issued' => __('Waiting for payment', 'wfo-hq'), 'overdue' => __('Overdue', 'wfo-hq'), 'paid' => __('Paid', 'wfo-hq'), 'void' => __('Void', 'wfo-hq')];
        $links = [];
        foreach ($filters as $key => $label) {
            $links[] = sprintf('<li><a href="%s"%s>%s</a></li>', esc_url(Query::page(self::SLUG, $key !== '' ? ['status' => $key] : [])), $key === $status ? ' class="current"' : '', esc_html($label));
        }
        echo implode(' | ', $links) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each part escaped above.
        printf(
            '<form method="get" style="float:right"><input type="hidden" name="page" value="%s"><input type="hidden" name="status" value="%s"><input type="search" name="s" value="%s" placeholder="%s"> <button class="button">%s</button></form><br class="clear">',
            esc_attr(self::SLUG),
            esc_attr($status),
            esc_attr($search),
            esc_attr__('Invoice number or company', 'wfo-hq'),
            esc_html__('Search', 'wfo-hq')
        );
        $result = $this->invoices->page($status, $search, $page);
        echo '<table class="widefat striped"><thead><tr>';
        foreach ([__('Number', 'wfo-hq'), __('Company', 'wfo-hq'), __('Kind', 'wfo-hq'), __('Period', 'wfo-hq'), __('Amount', 'wfo-hq'), __('Due', 'wfo-hq'), __('Status', 'wfo-hq')] as $head) {
            echo '<th>' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if ($result['rows'] === []) {
            echo '<tr><td colspan="7">' . esc_html__('No invoices.', 'wfo-hq') . '</td></tr>';
        }
        $now = $this->clock->now();
        foreach ($result['rows'] as $invoice) {
            printf(
                '<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%s</td><td>%s</td><td>%s EGP</td><td>%s</td><td>%s</td></tr>',
                esc_url(self::url($invoice->id)),
                esc_html($invoice->number),
                esc_html($this->companyName($invoice->companyId)),
                esc_html($invoice->kind->value),
                esc_html(self::period($invoice)),
                esc_html(Minor::format($invoice->amountMinor)),
                esc_html(Time::show(Dates::toDb($invoice->dueAt), 'Y-m-d')),
                esc_html(self::statusLabel($invoice, $now))
            );
        }
        echo '</tbody></table>';
        $pages = (int) ceil($result['total'] / InvoiceService::PER_PAGE);
        if ($pages > 1) {
            echo '<p>';
            for ($i = 1; $i <= $pages; $i++) {
                $args = array_filter(['status' => $status, 's' => $search, 'paged' => $i]);
                printf($i === $page ? ' <strong>%2$d</strong>' : ' <a href="%1$s">%2$d</a>', esc_url(Query::page(self::SLUG, $args)), (int) $i);
            }
            echo '</p>';
        }
    }

    /** @param array<string, string> $old */
    private function detail(int $id, array $old): void
    {
        $invoice = $this->invoices->get($id);
        printf('<p><a href="%s">&larr; %s</a></p>', esc_url(self::url()), esc_html__('All invoices', 'wfo-hq'));
        if ($invoice === null) {
            echo '<p>' . esc_html__('That invoice does not exist.', 'wfo-hq') . '</p>';
            return;
        }
        $payments = $this->payments->forInvoice($invoice->id);
        $balance = Balance::of($invoice->amountMinor, $payments);
        $now = $this->clock->now();
        echo '<h1>' . esc_html(sprintf(__('Invoice %s', 'wfo-hq'), $invoice->number)) . '</h1>';
        $version = $this->plans->version($invoice->planVersionId);
        $plan = $version !== null ? $this->plans->plan($version->planId) : null;
        echo '<table class="form-table">';
        self::row(__('Company', 'wfo-hq'), sprintf('<a href="%s">%s</a>', esc_url(Query::page('wfo-hq-companies', ['company' => $invoice->companyId])), esc_html($this->companyName($invoice->companyId))), true);
        self::row(__('Status', 'wfo-hq'), self::statusLabel($invoice, $now) . ($invoice->status === InvoiceStatus::Void ? ' · ' . $invoice->voidReason : ''));
        self::row(__('Kind', 'wfo-hq'), $invoice->kind->value);
        self::row(__('Plan', 'wfo-hq'), ($plan !== null ? $plan->nameEn . ' · ' : '') . $invoice->cycle->value);
        self::row(__('Period', 'wfo-hq'), self::period($invoice));
        self::row(__('Issued / due', 'wfo-hq'), Time::show(Dates::toDb($invoice->issuedAt), 'Y-m-d') . ' · ' . Time::show(Dates::toDb($invoice->dueAt), 'Y-m-d'));
        self::row(__('Subtotal', 'wfo-hq'), Minor::format($invoice->subtotalMinor) . ' EGP');
        self::row(__('Tax', 'wfo-hq'), Minor::format($invoice->taxMinor) . ' EGP');
        self::row(__('Total', 'wfo-hq'), Minor::format($invoice->amountMinor) . ' EGP');
        self::row(__('Still owed', 'wfo-hq'), Minor::format(max(0, $balance)) . ' EGP' . ($balance < 0 ? ' · ' . sprintf(__('%s EGP paid over the total, kept as credit for the next invoice', 'wfo-hq'), Minor::format(-$balance)) : ''));
        $effect = $this->effects->find($invoice->id);
        if ($effect !== null) {
            self::row(__('What payment changed', 'wfo-hq'), $effect['effect'] === 'review'
                ? __('Nothing: this invoice no longer fits the paid period, so its money is kept as credit for the next invoice. Check the dates and change them by hand if needed.', 'wfo-hq')
                : $effect['effect'] . ' · ' . Time::show($effect['applied_at']) . self::periodChange($effect['before'], $effect['after']));
        }
        echo '</table>';

        echo '<h2>' . esc_html__('Payments', 'wfo-hq') . '</h2><table class="widefat striped"><thead><tr>';
        foreach ([__('Kind', 'wfo-hq'), __('Amount', 'wfo-hq'), __('Method', 'wfo-hq'), __('Reference', 'wfo-hq'), __('Received', 'wfo-hq'), __('Note', 'wfo-hq'), ''] as $head) {
            echo '<th>' . esc_html($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if ($payments === []) {
            echo '<tr><td colspan="7">' . esc_html__('No payments yet.', 'wfo-hq') . '</td></tr>';
        }
        foreach ($payments as $payment) {
            echo '<tr>';
            printf(
                '<td>%s</td><td>%s EGP</td><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>',
                esc_html($payment->kind->value),
                esc_html(Minor::format($payment->amountMinor)),
                esc_html($payment->method),
                esc_html($payment->sourceRef),
                // The day is a Cairo day (PaymentService::receivedAt), whatever time zone this WordPress shows.
                esc_html($payment->receivedAt->setTimezone(new \DateTimeZone(BillingPeriod::ZONE))->format('Y-m-d')),
                esc_html($payment->note)
            );
            $left = Balance::refundable($payment, $payments);
            if ($payment->kind === PaymentKind::Payment && $left > 0) {
                echo '<details><summary>' . esc_html__('Refund', 'wfo-hq') . '</summary><form method="post" action="' . esc_url(AdminAction::url()) . '">';
                AdminAction::field('wfohq_payment_refund_' . $payment->id, 'wfohq_payment_refund');
                printf('<input type="hidden" name="payment_id" value="%d"><input type="hidden" name="invoice_id" value="%d">', (int) $payment->id, (int) $invoice->id);
                printf('<p><input type="text" name="amount" value="%s" required size="10"> EGP</p>', esc_attr(Minor::format($left)));
                printf('<p><input type="text" name="source_ref" placeholder="%s" required maxlength="100"></p>', esc_attr__('Reference of the money sent back', 'wfo-hq'));
                printf('<p><input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"></p>', esc_attr__('Reason', 'wfo-hq'));
                printf('<p><button class="button" type="submit">%s</button></p><p class="description">%s</p></form></details>', esc_html__('Record refund', 'wfo-hq'), esc_html__('A refund does not change the paid period.', 'wfo-hq'));
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        if ($invoice->status !== InvoiceStatus::Void && ($invoice->status === InvoiceStatus::Issued || $balance > 0)) {
            echo '<h2>' . esc_html__('Record a payment', 'wfo-hq') . '</h2><form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_payment_record_' . $invoice->id, 'wfohq_payment_record');
            printf('<input type="hidden" name="invoice_id" value="%d"><table class="form-table">', (int) $invoice->id);
            printf('<tr><th>%s</th><td><input type="text" name="amount" value="%s" required size="12"> EGP</td></tr>', esc_html__('Amount', 'wfo-hq'), esc_attr($old['amount'] ?? Minor::format(max(0, $balance))));
            echo '<tr><th>' . esc_html__('Method', 'wfo-hq') . '</th><td><select name="method">';
            foreach (PaymentMethod::manual() as $method) {
                printf('<option value="%1$s"%2$s>%1$s</option>', esc_attr($method->value), selected($old['method'] ?? '', $method->value, false));
            }
            echo '</select></td></tr>';
            printf('<tr><th>%s</th><td><input type="text" name="source_ref" value="%s" required maxlength="100"><p class="description">%s</p></td></tr>', esc_html__('Reference', 'wfo-hq'), esc_attr($old['source_ref'] ?? ''), esc_html__('The transfer or receipt number. The same number cannot be recorded twice.', 'wfo-hq'));
            printf('<tr><th>%s</th><td><input type="date" name="received_on" value="%s" required></td></tr>', esc_html__('Day the money arrived', 'wfo-hq'), esc_attr($old['received_on'] ?? $now->setTimezone(new \DateTimeZone(BillingPeriod::ZONE))->format('Y-m-d')));
            printf('<tr><th>%s</th><td><input type="text" name="note" value="%s" maxlength="255" class="regular-text"></td></tr></table>', esc_html__('Note', 'wfo-hq'), esc_attr($old['note'] ?? ''));
            printf('<p><button class="button button-primary" type="submit">%s</button></p></form>', esc_html__('Record payment', 'wfo-hq'));
        }

        if ($invoice->status === InvoiceStatus::Issued) {
            echo '<h2>' . esc_html__('Void this invoice', 'wfo-hq') . '</h2><form method="post" action="' . esc_url(AdminAction::url()) . '">';
            AdminAction::field('wfohq_invoice_void_' . $invoice->id, 'wfohq_invoice_void');
            printf('<input type="hidden" name="invoice_id" value="%d">', (int) $invoice->id);
            printf('<p><input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255" class="regular-text"> ', esc_attr__('Reason', 'wfo-hq'));
            printf('<button class="button-link-delete" type="submit">%s</button></p><p class="description">%s</p></form>', esc_html__('Void', 'wfo-hq'), esc_html__('Only an invoice with no money on it can be voided. Its number stays used.', 'wfo-hq'));
        }
    }

    private function companyName(int $id): string
    {
        $company = $this->companies->get($id);
        return $company !== null ? $company->name : '#' . $id;
    }

    private static function statusLabel(Invoice $invoice, \DateTimeImmutable $now): string
    {
        if ($invoice->status === InvoiceStatus::Issued) {
            return $now >= $invoice->dueAt ? __('overdue', 'wfo-hq') : __('waiting for payment', 'wfo-hq');
        }
        return $invoice->status === InvoiceStatus::Paid ? __('paid', 'wfo-hq') : __('void', 'wfo-hq');
    }

    private static function period(Invoice $invoice): string
    {
        if ($invoice->coversStart === null || $invoice->coversEnd === null) {
            return __('Starts when the first period starts', 'wfo-hq');
        }
        return Time::show(Dates::toDb($invoice->coversStart), 'Y-m-d') . ' → ' . Time::show(Dates::toDb($invoice->coversEnd), 'Y-m-d');
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function periodChange(array $before, array $after): string
    {
        $end = static fn (array $side): string => is_string($side['period_end'] ?? null) ? Time::show($side['period_end'], 'Y-m-d') : '—';
        return ' · ' . sprintf(__('period end %1$s → %2$s', 'wfo-hq'), $end($before), $end($after));
    }

    private static function row(string $label, string $value, bool $html = false): void
    {
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($label), $html ? wp_kses_post($value) : esc_html($value));
    }
}
