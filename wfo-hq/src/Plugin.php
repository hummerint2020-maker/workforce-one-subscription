<?php

namespace WfoHq;

use WfoHq\Platform\Admin\Menu;
use WfoHq\Platform\Admin\Notices;
use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\SystemContext;
use WfoHq\Platform\Audit\WpdbAuditStore;
use WfoHq\Platform\Audit\WpRequestContext;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Clock\SystemClock;
use WfoHq\Platform\Db\Db;
use WfoHq\Platform\Db\DbTransaction;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Migrations\Migrations;
use WfoHq\Platform\Migrations\Runner;
use WfoHq\Platform\Security\Capabilities;

/**
 * The composition root: the only place that builds services and registers hooks.
 * Each module will add a register() call here.
 */
final class Plugin
{
    private static ?Plugin $instance = null;

    private ?Db $db = null;
    private ?Clock $clock = null;
    private ?Transaction $transaction = null;
    private ?Audit $audit = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public static function boot(): void
    {
        $plugin = self::instance();
        add_action('plugins_loaded', [$plugin, 'maybeMigrate']);
        add_action('admin_menu', [Menu::class, 'register']);
        add_action('admin_notices', [Notices::class, 'render']);
    }

    /** Activation hook. */
    public static function activate(bool $networkWide = false): void
    {
        if ($networkWide) {
            // Stopping here keeps WordPress from recording the network activation.
            wp_die(esc_html__('Workforce One HQ runs on a single site only. Activate it on one site, not the whole network.', 'wfo-hq'));
        }
        try {
            $result = self::instance()->runner()->run(true);
        } catch (\Throwable $e) {
            $result = Runner::FAILED . ': ' . $e->getMessage();
        }
        if ($result !== Runner::MIGRATED && $result !== Runner::CURRENT) {
            // The plugin stays active; the admin notice shows the error and a later request retries.
            error_log('Workforce One HQ: migrations on activation ended with ' . $result); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
        Capabilities::grantOnActivation();
    }

    /** Runs pending migrations after an update. Costs one option read when the database is current. */
    public function maybeMigrate(): void
    {
        if (Migrations::storedVersion() >= Migrations::LATEST) {
            return;
        }
        try {
            $this->runner()->run();
        } catch (\Throwable $e) {
            // Never take the site down over a migration: log it and let the admin notice explain.
            error_log('Workforce One HQ: migrations stopped: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    public function db(): Db
    {
        global $wpdb;
        return $this->db ??= new Db($wpdb);
    }

    public function clock(): Clock
    {
        return $this->clock ??= new SystemClock();
    }

    public function transaction(): Transaction
    {
        return $this->transaction ??= new DbTransaction($this->db());
    }

    public function audit(): Audit
    {
        return $this->audit ??= new Audit(new WpdbAuditStore($this->db()), $this->clock(), new WpRequestContext());
    }

    public function runner(): Runner
    {
        // Migrations are the system's own act, whichever request triggers them.
        $audit = new Audit(new WpdbAuditStore($this->db()), $this->clock(), new SystemContext());
        return new Runner($this->db(), $this->clock(), $this->transaction(), $audit, Migrations::dir(), Migrations::LATEST);
    }
}
