<?php

namespace WfoHq\Billing\Infrastructure;

use WfoHq\Billing\Application\MailSender;

final class WpMailSender implements MailSender
{
    public function send(string $to, string $subject, string $body): string
    {
        $error = '';
        $catch = static function (\WP_Error $e) use (&$error): void {
            $error = $e->get_error_message();
        };
        add_action('wp_mail_failed', $catch);
        $headers = ['Content-Type: text/plain; charset=UTF-8'];
        $from = BillingSettingsReader::fromEmail();
        if ($from !== '') {
            $headers[] = sprintf('From: %s <%s>', str_replace(['"', "\r", "\n"], '', BillingSettingsReader::fromName()), $from);
        }
        $ok = wp_mail($to, $subject, $body, $headers);
        remove_action('wp_mail_failed', $catch);
        if ($ok) {
            return '';
        }
        return $error !== '' ? $error : 'wp_mail refused the message.';
    }
}
