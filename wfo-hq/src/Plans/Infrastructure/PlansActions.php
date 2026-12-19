<?php

namespace WfoHq\Plans\Infrastructure;

use WfoHq\Plans\Application\PlanService;
use WfoHq\Plans\Domain\EntitlementCatalog;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Input;
use WfoHq\Platform\Admin\Query;
use WfoHq\Platform\Errors\DomainError;

/**
 * The plan forms (admin-post.php). Each one: capability + nonce in AdminAction, then one service call.
 */
final class PlansActions
{
    public function __construct(private readonly PlanService $plans)
    {
    }

    public function planAdd(): void
    {
        AdminAction::run('wfohq_plan_add', function (Input $in): string {
            $id = $this->plans->createPlan($in->text('code'), $in->text('name_ar'), $in->text('name_en'), $in->bool('is_public'), $in->int('sort'));
            return sprintf(__('Plan created (id %d). Add its first version below.', 'wfo-hq'), $id);
        }, Query::page(PlansModule::PAGE));
    }

    public function planUpdate(): void
    {
        $id = $this->postedId('plan_id');
        AdminAction::run('wfohq_plan_update_' . $id, function (Input $in) use ($id): string {
            $this->plans->updatePlan($id, $in->text('name_ar'), $in->text('name_en'), $in->bool('is_public'), $in->int('sort'));
            return __('Plan saved.', 'wfo-hq');
        }, Query::page(PlansModule::PAGE, ['plan' => $id]));
    }

    public function versionAdd(): void
    {
        $planId = $this->postedId('plan_id');
        $from = $this->postedId('copied_from');
        $back = Query::page(PlansModule::PAGE, ['plan' => $planId, 'action' => 'new-version'] + ($from > 0 ? ['from' => $from] : []));
        AdminAction::run('wfohq_version_add_' . $planId, function (Input $in) use ($planId): string {
            $copied = $in->int('copied_from');
            $this->plans->createVersion($planId, $in->minor('price_monthly'), $in->minor('price_yearly'), $in->text('currency'), self::validFrom($in), self::entitlements($in), $copied > 0 ? $copied : null);
            return __('Version created.', 'wfo-hq');
        }, $back, Query::page(PlansModule::PAGE, ['plan' => $planId]));
    }

    public function versionUpdate(): void
    {
        $id = $this->postedId('version_id');
        $planId = $this->postedId('plan_id');
        AdminAction::run('wfohq_version_update_' . $id, function (Input $in) use ($id): string {
            $this->plans->updateVersion($id, $in->minor('price_monthly'), $in->minor('price_yearly'), $in->text('currency'), self::validFrom($in), self::entitlements($in));
            return __('Version saved.', 'wfo-hq');
        }, Query::page(PlansModule::PAGE, ['plan' => $planId, 'version' => $id, 'action' => 'edit']), Query::page(PlansModule::PAGE, ['plan' => $planId]));
    }

    public function versionRetire(): void
    {
        $id = $this->postedId('version_id');
        $planId = $this->postedId('plan_id');
        AdminAction::run('wfohq_version_retire_' . $id, function (Input $in) use ($id): string {
            $this->plans->retireVersion($id, $in->text('reason'));
            return __('Version retired: new companies can no longer take it.', 'wfo-hq');
        }, Query::page(PlansModule::PAGE, ['plan' => $planId]));
    }

    private static function validFrom(Input $in): \DateTimeImmutable
    {
        $date = $in->localDateTime('valid_from');
        if ($date === null) {
            throw new DomainError('plan_version.valid_from_invalid', 'Pick the date this version starts.');
        }
        return $date;
    }

    /** @return array<string, string> */
    private static function entitlements(Input $in): array
    {
        $values = [];
        foreach (EntitlementCatalog::LIMITS as $key) {
            $values[$key] = $in->text($key);
        }
        $allowed = $in->checked('features');
        foreach (EntitlementCatalog::FEATURES as $feature) {
            $values['feature.' . $feature] = in_array($feature, $allowed, true) ? '1' : '0';
        }
        return $values;
    }

    /** The id the nonce is tied to, read before the nonce check (the nonce action then includes it). */
    private function postedId(string $name): int
    {
        return isset($_POST[$name]) ? absint(wp_unslash($_POST[$name])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- part of the nonce action checked right after.
    }
}
