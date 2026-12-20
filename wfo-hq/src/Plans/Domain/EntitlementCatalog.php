<?php

namespace WfoHq\Plans\Domain;

use WfoHq\Platform\Errors\DomainError;

/**
 * Every entitlement HQ knows: two limits and the company plugin's feature switches (ews_feature_<name>,
 * copied from workforce-one/src/Settings/Options.php). A feature value '1' lets the company admin turn it on;
 * '0' keeps it off.
 */
final class EntitlementCatalog
{
    public const LIMITS = ['max_employees', 'max_daily_workers'];

    public const MAX_LIMIT = 1000000;

    public const FEATURES = [
        'breaks', 'overtime', 'tasks', 'my_approvals', 'hub_reports', 'my_requests_leave', 'my_requests_cx_balance',
        'leave_return', 'leave_holidays', 'leave_page', 'app_api', 'api_refresh_safe', 'health', 'advances', 'hr_letters',
        'occasions', 'system_messages', 'substitutes', 'corrections', 'schedule_planner', 'planner_gemini', 'ai_reports',
        'ai_summary', 'leave_files', 'whatsapp', 'office_minimum', 'week_lock', 'skeleton', 'attendance_cards',
        'leave_type', 'schedule_change', 'daily_workers', 'achievements', 'recognition', 'face_signin',
    ];

    /** @return list<string> every key, limits first */
    public static function keys(): array
    {
        $keys = self::LIMITS;
        foreach (self::FEATURES as $feature) {
            $keys[] = 'feature.' . $feature;
        }
        return $keys;
    }

    public static function isKnown(string $key): bool
    {
        return in_array($key, self::LIMITS, true) || (str_starts_with($key, 'feature.') && in_array(substr($key, 8), self::FEATURES, true));
    }

    public static function isLimit(string $key): bool
    {
        return in_array($key, self::LIMITS, true);
    }

    /** The company plugin's option for a feature key: feature.breaks → ews_feature_breaks. */
    public static function optionName(string $key): string
    {
        if (!str_starts_with($key, 'feature.') || !self::isKnown($key)) {
            throw new DomainError('entitlement.unknown_key', 'Unknown feature: ' . $key);
        }
        return 'ews_feature_' . substr($key, 8);
    }

    /** Checks a key and its value and returns the value in its stored form. */
    public static function normalize(string $key, string $value): string
    {
        if (!self::isKnown($key)) {
            throw new DomainError('entitlement.unknown_key', 'Unknown entitlement: ' . $key);
        }
        $value = trim($value);
        if (self::isLimit($key)) {
            if (!preg_match('/^\d{1,7}$/', $value) || (int) $value > self::MAX_LIMIT) {
                throw new DomainError('entitlement.value_invalid', sprintf('%s must be a whole number from 0 to %d.', $key, self::MAX_LIMIT));
            }
            return (string) (int) $value;
        }
        if ($value !== '0' && $value !== '1') {
            throw new DomainError('entitlement.value_invalid', $key . ' must be 0 (off) or 1 (allowed).');
        }
        return $value;
    }
}
