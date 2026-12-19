<?php

namespace WfoHq\Platform\Audit;

use WfoHq\Platform\Clock\Clock;

/**
 * The record of every change to money, state or keys. Call it inside the same transaction as the change:
 * a failed audit write then cancels the change, and a cancelled change leaves no entry.
 */
final class Audit
{
    private const MAX_DETAILS_BYTES = 65535;
    private const SECRET_KEY = '/key|token|secret|password|signature/i';

    public function __construct(
        private readonly AuditStore $store,
        private readonly Clock $clock,
        private readonly RequestContext $context,
    ) {
    }

    /**
     * @param string $action <object>.<past_verb>, e.g. company.suspended
     * @param string $objectType e.g. company, invoice, schema
     * @param array<array-key, mixed> $details anything useful; secrets are redacted
     * @return int the entry's id
     */
    public function record(string $action, string $objectType, int|string $objectId = '', array $details = []): int
    {
        if (!preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $action) || strlen($action) > 64) {
            throw new \InvalidArgumentException('Bad audit action: ' . $action);
        }
        if (!preg_match('/^[a-z_]{1,32}$/', $objectType)) {
            throw new \InvalidArgumentException('Bad audit object type: ' . $objectType);
        }
        $objectId = (string) $objectId;
        if (strlen($objectId) > 64) {
            throw new \InvalidArgumentException('Audit object id longer than 64 characters.');
        }

        return $this->store->insert([
            'actor_user_id' => max(0, $this->context->actorUserId()),
            'action'        => $action,
            'object_type'   => $objectType,
            'object_id'     => $objectId,
            'details'       => $details === [] ? null : self::encode(self::redact(self::toArrays($details))),
            'ip'            => $this->context->ip(),
            'at'            => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Objects become plain arrays first, so a secret inside an object is redacted too.
     *
     * @param array<array-key, mixed> $details
     * @return array<array-key, mixed>
     */
    private static function toArrays(array $details): array
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $plain = json_decode((string) json_encode($details, $flags), true);
        return is_array($plain) ? $plain : [];
    }

    /**
     * @param array<array-key, mixed> $details
     * @return array<array-key, mixed>
     */
    private static function redact(array $details): array
    {
        foreach ($details as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key)) {
                $details[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $details[$key] = self::redact($value);
            }
        }
        return $details;
    }

    /** @param array<array-key, mixed> $details */
    private static function encode(array $details): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $json = (string) json_encode($details, $flags);
        if (strlen($json) <= self::MAX_DETAILS_BYTES) {
            return $json;
        }
        // Too big: keep the top-level keys that fit, and say it was cut.
        $kept = ['_truncated' => true];
        foreach ($details as $key => $value) {
            $try = $kept + [$key => $value];
            if (strlen((string) json_encode($try, $flags)) > self::MAX_DETAILS_BYTES) {
                break;
            }
            $kept = $try;
        }
        return (string) json_encode($kept, $flags);
    }
}
