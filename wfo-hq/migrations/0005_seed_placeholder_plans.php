<?php
/**
 * 0005: placeholder plans until Ahmed decides (PLAN.md, open questions 1 and 2): basic / pro / business,
 * price 0, every feature allowed. Safe to run twice (INSERT IGNORE on the unique keys). The feature list is
 * written out here on purpose: a merged migration never changes when the catalog grows.
 */

use WfoHq\Platform\Db\Db;

if (!defined('ABSPATH')) {
    exit;
}

return static function (Db $db): void {
    $features = [
        'breaks', 'overtime', 'tasks', 'my_approvals', 'hub_reports', 'my_requests_leave', 'my_requests_cx_balance',
        'leave_return', 'leave_holidays', 'leave_page', 'app_api', 'api_refresh_safe', 'health', 'advances', 'hr_letters',
        'occasions', 'system_messages', 'substitutes', 'corrections', 'schedule_planner', 'planner_gemini', 'ai_reports',
        'ai_summary', 'leave_files', 'whatsapp', 'office_minimum', 'week_lock', 'skeleton', 'attendance_cards',
        'leave_type', 'schedule_change', 'daily_workers', 'achievements', 'recognition', 'face_signin',
    ];
    $seed = [
        ['basic', 'الأساسية', 'Basic', 10, 25, 10],
        ['pro', 'الاحترافية', 'Pro', 20, 100, 50],
        ['business', 'الأعمال', 'Business', 30, 300, 150],
    ];
    $plans = $db->table('plans');
    $versions = $db->table('plan_versions');
    $entitlements = $db->table('plan_entitlements');
    foreach ($seed as [$code, $nameAr, $nameEn, $sort, $employees, $dailyWorkers]) {
        $db->exec(
            'INSERT IGNORE INTO %i (code, name_ar, name_en, is_public, sort, created_at) VALUES (%s, %s, %s, 0, %d, UTC_TIMESTAMP())',
            $plans,
            $code,
            $nameAr,
            $nameEn,
            $sort
        );
        $planId = (int) $db->var('SELECT id FROM %i WHERE code = %s', $plans, $code);
        if ($planId < 1) {
            throw new \RuntimeException('Seed: plan ' . $code . ' could not be read back.');
        }
        $db->exec(
            "INSERT IGNORE INTO %i (plan_id, version, price_monthly_minor, price_yearly_minor, currency, valid_from, created_at, updated_at)
             VALUES (%d, 1, 0, 0, 'EGP', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            $versions,
            $planId
        );
        $versionId = (int) $db->var('SELECT id FROM %i WHERE plan_id = %d AND version = 1', $versions, $planId);
        if ($versionId < 1) {
            throw new \RuntimeException('Seed: version 1 of ' . $code . ' could not be read back.');
        }
        $rows = ['max_employees' => (string) $employees, 'max_daily_workers' => (string) $dailyWorkers];
        foreach ($features as $feature) {
            $rows['feature.' . $feature] = '1';
        }
        foreach ($rows as $key => $value) {
            $db->exec('INSERT IGNORE INTO %i (plan_version_id, ent_key, ent_value) VALUES (%d, %s, %s)', $entitlements, $versionId, $key, $value);
        }
    }
};
