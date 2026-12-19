<?php

namespace WfoHq\Companies\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * A company Ahmed is adding, checked field by field.
 */
final class NewCompany
{
    private function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly string $contactEmail,
        public readonly string $contactPhone,
        public readonly string $serverCode,
        public readonly string $notes,
    ) {
    }

    public static function from(string $slug, string $name, string $contactEmail, string $contactPhone, string $serverCode, string $notes): self
    {
        $slug = Slug::check(trim($slug));
        $name = trim($name);
        if (mb_strlen($name) < 1 || mb_strlen($name) > 190) {
            throw new DomainError('company.name_invalid', 'The company name is 1 to 190 characters.');
        }
        $contactEmail = trim($contactEmail);
        if (filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false || strlen($contactEmail) > 190) {
            throw new DomainError('company.email_invalid', 'Write a valid contact email.');
        }
        $contactPhone = trim($contactPhone);
        if (!preg_match('/^[0-9+ ()-]{0,32}$/', $contactPhone)) {
            throw new DomainError('company.phone_invalid', 'The phone number has digits, spaces, +, - and brackets only (32 at most).');
        }
        $serverCode = trim($serverCode);
        if (!preg_match('/^[a-z0-9-]{0,32}$/', $serverCode)) {
            throw new DomainError('company.server_code_invalid', 'The server code is lowercase letters, digits and dashes (32 at most).');
        }
        $notes = trim($notes);
        if (mb_strlen($notes) > 2000) {
            throw new DomainError('company.notes_invalid', 'Notes are 2000 characters at most.');
        }
        return new self($slug, $name, $contactEmail, $contactPhone, $serverCode, $notes);
    }
}
