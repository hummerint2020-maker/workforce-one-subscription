<?php

namespace WfoHq\Billing\Application;

/** Turns an email kind and its facts into a subject and a plain-text body (the words live in Infrastructure). */
interface MessageBuilder
{
    /**
     * @param array<string, string> $facts
     * @return array{subject: string, body: string}
     */
    public function build(string $kind, array $facts): array;
}
