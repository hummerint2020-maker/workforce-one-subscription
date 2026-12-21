<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Companies\Application\CompanyService;
use WfoHq\Licensing\Application\LicenceService;
use WfoHq\Licensing\Application\LicenceStates;
use WfoHq\Licensing\Domain\SiteHost;
use WfoHq\Platform\Admin\AdminAction;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Security\Capabilities;

/**
 * On the company page, below the subscription: the licence key (prefix only), its site binding, what HQ would sign
 * now, the last checks, and the issue / rotate / revoke / reset-binding forms.
 */
final class LicencePanel
{
    public function __construct(
        private readonly LicenceService $licences,
        private readonly LicenceStates $states,
        private readonly CompanyService $companies,
        private readonly FileSigner $signer,
        private readonly Clock $clock,
    ) {
    }

    public function render(int $companyId): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            return;
        }
        $company = $this->companies->get($companyId);
        if ($company === null) {
            return;
        }
        echo '<h2>' . esc_html__('Licence', 'wfo-hq') . '</h2>';
        $problem = $this->signer->problem();
        if ($problem !== null) {
            printf('<div class="notice notice-warning inline"><p>%s</p></div>', esc_html__('HQ cannot sign licences right now, so company sites get no answer:', 'wfo-hq') . ' ' . esc_html($problem->getMessage()));
        }
        $licence = $this->licences->forCompany($companyId);
        $resolved = $this->states->forCompany($company, $this->clock->now());
        $state = $resolved['state'];

        echo '<table class="form-table">';
        if ($licence === null) {
            self::row(__('Key', 'wfo-hq'), __('None issued yet.', 'wfo-hq'));
        } else {
            self::row(__('Key', 'wfo-hq'), $licence->keyPrefix . '… (' . $licence->status->value . ')');
            self::row(__('Issued', 'wfo-hq'), Time::show(Dates::toDb($licence->issuedAt)) . ($licence->rotatedAt !== null ? ' · ' . __('last new key', 'wfo-hq') . ' ' . Time::show(Dates::toDb($licence->rotatedAt)) : ''));
            if ($licence->revokedAt !== null && !$licence->isActive()) {
                self::row(__('Revoked', 'wfo-hq'), Time::show(Dates::toDb($licence->revokedAt)));
            }
            $companyHost = SiteHost::fromUrl($company->siteUrl);
            if ($licence->siteHost !== '') {
                $site = $licence->siteHost;
            } elseif ($companyHost !== null) {
                $site = sprintf(__('%s (from the company site address)', 'wfo-hq'), $companyHost);
            } else {
                $site = __('Not bound yet: the first check binds it', 'wfo-hq');
            }
            self::row(__('Site', 'wfo-hq'), $site);
            if ($licence->refusedHost !== '') {
                self::row(__('Last refused site', 'wfo-hq'), $licence->refusedHost . ' · ' . Time::show($licence->refusedAt !== null ? Dates::toDb($licence->refusedAt) : null));
            }
            self::row(__('Last check', 'wfo-hq'), $licence->lastCheckAt === null ? __('Never', 'wfo-hq') : sprintf(
                /* translators: 1: time, 2: plugin version, 3: employees, 4: daily workers, 5: mode the site applies, 6: mode HQ sent */
                __('%1$s · plugin %2$s · %3$d employees, %4$d daily workers · site applies %5$s, HQ sent %6$s', 'wfo-hq'),
                Time::show(Dates::toDb($licence->lastCheckAt)),
                $licence->lastPluginVersion,
                (int) $licence->lastEmployees,
                (int) $licence->lastDailyWorkers,
                $licence->lastModeApplied,
                $licence->lastModeSent
            ));
        }
        $next = $state->nextMode !== null && $state->nextAt !== null
            ? ' · ' . sprintf(__('then %1$s from %2$s', 'wfo-hq'), $state->nextMode->value, Time::show(Dates::toDb($state->nextAt)))
            : ($state->stale ? ' · ' . __('no next step announced (its date has passed or is missing)', 'wfo-hq') : '');
        self::row(__('HQ would sign now', 'wfo-hq'), $state->mode->value . $next);
        echo '</table>';

        if ($licence === null || !$licence->isActive()) {
            $this->form('wfohq_licence_issue', $companyId, '', __('Issue a licence key', 'wfo-hq'), 'button button-primary');
        } else {
            $this->form('wfohq_licence_rotate', $companyId, $licence->keyPrefix, __('New key (the old one stops working now)', 'wfo-hq'), 'button');
            if ($licence->siteHost !== '' || $licence->refusedHost !== '') {
                $this->form('wfohq_licence_reset_site', $companyId, $licence->keyPrefix, __('Reset site binding', 'wfo-hq'), 'button');
            }
            $this->form('wfohq_licence_revoke', $companyId, $licence->keyPrefix, __('Revoke key (the site gets no answer; this is not blocking)', 'wfo-hq'), 'button-link-delete');
        }

        if ($licence !== null) {
            $checkins = $this->licences->recentCheckins($licence->id);
            echo '<h3>' . esc_html__('Last checks', 'wfo-hq') . '</h3><table class="widefat striped" style="max-width:900px"><thead><tr><th>'
                . esc_html__('Time', 'wfo-hq') . '</th><th>' . esc_html__('IP', 'wfo-hq') . '</th><th>' . esc_html__('Plugin', 'wfo-hq') . '</th><th>'
                . esc_html__('Employees', 'wfo-hq') . '</th><th>' . esc_html__('Daily workers', 'wfo-hq') . '</th><th>' . esc_html__('Site applies', 'wfo-hq')
                . '</th><th>' . esc_html__('HQ sent', 'wfo-hq') . '</th></tr></thead><tbody>';
            if ($checkins === []) {
                echo '<tr><td colspan="7">' . esc_html__('No checks yet.', 'wfo-hq') . '</td></tr>';
            }
            foreach ($checkins as $c) {
                printf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td></tr>',
                    esc_html(Time::show(Dates::toDb($c->at))),
                    esc_html($c->ip),
                    esc_html($c->pluginVersion),
                    (int) $c->employees,
                    (int) $c->dailyWorkers,
                    esc_html($c->modeApplied),
                    esc_html($c->modeSent)
                );
            }
            echo '</tbody></table>';
        }
    }

    private function form(string $action, int $companyId, string $prefix, string $label, string $class): void
    {
        // One press only: a second submit would make (and show) nothing, and the first answer, with the key, would be lost.
        echo '<form method="post" action="' . esc_url(AdminAction::url()) . '" style="margin:8px 0" onsubmit="this.querySelector(\'button\').disabled=true">';
        AdminAction::field($action . '_' . $companyId, $action);
        printf('<input type="hidden" name="company_id" value="%d"><input type="hidden" name="expected_prefix" value="%s">', (int) $companyId, esc_attr($prefix));
        printf('<input type="text" name="reason" placeholder="%s" required minlength="3" maxlength="255"> ', esc_attr__('Reason', 'wfo-hq'));
        printf('<button class="%s" type="submit">%s</button></form>', esc_attr($class), esc_html($label));
    }

    private static function row(string $label, string $value): void
    {
        printf('<tr><th>%s</th><td>%s</td></tr>', esc_html($label), esc_html($value));
    }
}
