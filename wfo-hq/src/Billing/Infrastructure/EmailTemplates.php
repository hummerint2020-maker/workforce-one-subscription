<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\MessageBuilder;

/**
 * The words of billing emails: Arabic first, then English, in one plain-text message (open question 4's default).
 */
final class EmailTemplates implements MessageBuilder
{
    public function build(string $kind, array $facts): array
    {
        $f = static fn (string $key): string => trim(str_replace(["\r", "\n"], ' ', $facts[$key] ?? ''));
        $instructions = isset($facts['instructions']) ? trim($facts['instructions']) : '';
        $pay = $instructions !== ''
            ? $instructions
            : 'طريقة الدفع هتوصلك من فريق Workforce One. / The Workforce One team will send you how to pay.';
        $amount = $f('amount') . ' ' . $f('currency');
        $balance = ($f('balance') !== '' ? $f('balance') : $f('amount')) . ' ' . $f('currency');
        switch ($kind) {
            case 'invoice_issued':
                return self::message(
                    'فاتورة جديدة / New invoice ' . $f('number'),
                    "فاتورة جديدة من Workforce One لـ {$f('company')}\nرقم الفاتورة: {$f('number')}\n" . ($f('period') !== '' ? "الفترة: {$f('period')}\n" : '') . "المبلغ: {$amount}\nآخر ميعاد: {$f('due')}",
                    "New invoice from Workforce One for {$f('company')}\nInvoice: {$f('number')}\n" . ($f('period') !== '' ? "Period: {$f('period')}\n" : '') . "Amount: {$amount}\nDue: {$f('due')}",
                    $pay
                );
            case 'reminder_due':
            case 'reminder_overdue':
            case 'reminder_grace_ending':
                $ar = ['reminder_due' => 'النهارده آخر ميعاد لدفع الفاتورة', 'reminder_overdue' => 'الفاتورة متأخرة', 'reminder_grace_ending' => 'بعد يومين الموقع هيدخل التشغيل المحدود لو الفاتورة ما اتدفعتش'][$kind];
                $en = ['reminder_due' => 'Your invoice is due today', 'reminder_overdue' => 'Your invoice is overdue', 'reminder_grace_ending' => 'In 2 days the site moves to limited mode unless the invoice is paid'][$kind];
                return self::message(
                    'تذكير / Reminder ' . $f('number'),
                    "{$ar}: {$f('number')}\nالمطلوب: {$balance}",
                    "{$en}: {$f('number')}\nBalance due: {$balance}",
                    $pay
                );
            case 'payment_received':
                return self::message(
                    'وصلنا الدفع / Payment received ' . $f('number'),
                    "وصلنا {$amount} على الفاتورة {$f('number')}. الباقي: {$balance}",
                    "We received {$amount} on invoice {$f('number')}. Balance: {$balance}",
                    ''
                );
            case 'status_limited':
                return self::message(
                    'الموقع في التشغيل المحدود / Limited mode',
                    "اشتراك {$f('company')} مش مدفوع، فالموقع دخل التشغيل المحدود. الحضور والانصراف شغالين، والتعديلات متوقفة لحد الدفع.",
                    "The {$f('company')} subscription is not paid, so the site is in limited mode. Sign in and out keep working; changes are paused until payment.",
                    $pay
                );
            case 'status_suspended':
                return self::message(
                    'الاشتراك موقوف / Subscription suspended',
                    "اشتراك {$f('company')} اتوقف. البيانات محفوظة، وكل حاجة بترجع لما الاشتراك يتدفع.",
                    "The {$f('company')} subscription is suspended. The data is kept, and everything comes back when it is paid.",
                    $pay
                );
            default:
                return self::message($kind, '', '', '');
        }
    }

    /** @return array{subject: string, body: string} */
    private static function message(string $subject, string $arabic, string $english, string $pay): array
    {
        $body = trim($arabic . "\n\n" . $english);
        if ($pay !== '') {
            $body .= "\n\n" . $pay;
        }
        return ['subject' => 'Workforce One: ' . $subject, 'body' => $body . "\n"];
    }
}
