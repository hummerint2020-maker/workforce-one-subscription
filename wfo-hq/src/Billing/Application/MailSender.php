<?php

namespace WfoHq\Billing\Application;

interface MailSender
{
    /** @return string '' when sent, otherwise why not */
    public function send(string $to, string $subject, string $body): string;
}
