<?php

namespace WfoHq;

use WfoHq\Billing\Application\ActivationService;
use WfoHq\Billing\Application\BillingTickService;
use WfoHq\Billing\Application\EffectApplier;
use WfoHq\Billing\Application\EmailOutbox;
use WfoHq\Billing\Application\InvoiceService;
use WfoHq\Billing\Application\PaymentService;
use WfoHq\Billing\Infrastructure\BillingCron;
use WfoHq\Billing\Infrastructure\BillingModule;
use WfoHq\Billing\Infrastructure\BillingSettingsReader;
use WfoHq\Billing\Infrastructure\EmailTemplates;
use WfoHq\Billing\Infrastructure\FilterTaxPolicy;
use WfoHq\Billing\Infrastructure\WpdbEffectRepository;
use WfoHq\Billing\Infrastructure\WpdbEmailOutbox;
use WfoHq\Billing\Infrastructure\WpdbInvoiceRepository;
use WfoHq\Billing\Infrastructure\WpdbPaymentRepository;
use WfoHq\Companies\Application\CompanyService;
use WfoHq\Provisioning\Application\AgentApiService;
use WfoHq\Provisioning\Application\AgentTokenService;
use WfoHq\Provisioning\Application\ProvisioningService;
use WfoHq\Provisioning\Infrastructure\ProvisioningCron;
use WfoHq\Provisioning\Infrastructure\ProvisioningModule;
use WfoHq\Provisioning\Infrastructure\ProvisioningSettingsReader;
use WfoHq\Provisioning\Infrastructure\WpdbAgentTokenRepository;
use WfoHq\Provisioning\Infrastructure\WpdbJobRepository;
use WfoHq\Companies\Infrastructure\CompaniesModule;
use WfoHq\Companies\Infrastructure\WpdbCompanyRepository;
use WfoHq\Licensing\Application\CheckinsPurgeService;
use WfoHq\Licensing\Application\CheckService;
use WfoHq\Licensing\Application\LicenceService;
use WfoHq\Licensing\Application\LicenceStates;
use WfoHq\Licensing\Application\SigningKeyService;
use WfoHq\Licensing\Infrastructure\FileSigner;
use WfoHq\Licensing\Infrastructure\LicensingModule;
use WfoHq\Licensing\Infrastructure\PurgeCron;
use WfoHq\Licensing\Infrastructure\SettingsReader;
use WfoHq\Licensing\Infrastructure\WpdbLicenceRepository;
use WfoHq\Licensing\Infrastructure\WpdbSigningKeyRepository;
use WfoHq\Plans\Application\PlanService;
use WfoHq\Plans\Infrastructure\PlansModule;
use WfoHq\Plans\Infrastructure\WpdbPlanRepository;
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
use WfoHq\Platform\RateLimit\RateLimiter;
use WfoHq\Platform\RateLimit\WpdbRateLimiter;
use WfoHq\Platform\Security\Random;
use WfoHq\Platform\Security\SystemRandom;
use WfoHq\Platform\Security\Capabilities;
use WfoHq\Subscriptions\Application\EntitlementsService;
use WfoHq\Subscriptions\Application\OverrideService;
use WfoHq\Subscriptions\Application\SubscriptionService;
use WfoHq\Subscriptions\Domain\BillingDurations;
use WfoHq\Subscriptions\Infrastructure\SubscriptionsModule;
use WfoHq\Subscriptions\Infrastructure\WpdbOverrideRepository;
use WfoHq\Subscriptions\Infrastructure\WpdbSubscriptionRepository;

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
    private ?PlanService $plans = null;
    private ?SubscriptionService $subscriptions = null;
    private ?OverrideService $overrides = null;
    private ?EntitlementsService $entitlements = null;
    private ?CompanyService $companies = null;
    private ?FileSigner $signer = null;
    private ?LicenceService $licences = null;
    private ?CheckService $licenceCheck = null;
    private ?SigningKeyService $signingKeys = null;
    private ?InvoiceService $invoices = null;
    private ?PaymentService $payments = null;
    private ?ActivationService $activation = null;
    private ?EffectApplier $effects = null;
    private ?EmailOutbox $billingOutbox = null;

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
        // Modules, in dependency order: Plans <- Subscriptions <- Companies.
        PlansModule::register($plugin);
        SubscriptionsModule::register($plugin);
        CompaniesModule::register($plugin);
        LicensingModule::register($plugin);
        BillingModule::register($plugin);
        ProvisioningModule::register($plugin);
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
        PurgeCron::schedule();
        BillingCron::schedule();
        ProvisioningCron::schedule();
    }

    /** Deactivation hook: stops HQ's scheduled jobs (data stays). */
    public static function deactivate(): void
    {
        PurgeCron::unschedule();
        BillingCron::unschedule();
        ProvisioningCron::unschedule();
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

    public function plans(): PlanService
    {
        return $this->plans ??= new PlanService(new WpdbPlanRepository($this->db()), $this->transaction(), $this->audit(), $this->clock());
    }

    public function subscriptions(): SubscriptionService
    {
        $settings = new SettingsReader();
        return $this->subscriptions ??= new SubscriptionService(
            new WpdbSubscriptionRepository($this->db()),
            $this->plans(),
            $this->transaction(),
            $this->audit(),
            $this->clock(),
            new BillingDurations($settings->graceDays(), $settings->suspendDays())
        );
    }

    public function overrides(): OverrideService
    {
        return $this->overrides ??= new OverrideService(new WpdbOverrideRepository($this->db()), new WpdbSubscriptionRepository($this->db()), $this->transaction(), $this->audit(), $this->clock(), new WpRequestContext());
    }

    public function entitlements(): EntitlementsService
    {
        return $this->entitlements ??= new EntitlementsService(new WpdbSubscriptionRepository($this->db()), new WpdbOverrideRepository($this->db()), $this->plans(), $this->clock());
    }

    public function companies(): CompanyService
    {
        return $this->companies ??= new CompanyService(new WpdbCompanyRepository($this->db()), $this->subscriptions(), $this->transaction(), $this->audit(), $this->clock());
    }

    public function random(): Random
    {
        return new SystemRandom();
    }

    public function rateLimiter(): RateLimiter
    {
        return new WpdbRateLimiter($this->db(), $this->clock());
    }

    public function signer(): FileSigner
    {
        return $this->signer ??= FileSigner::fromConfig(new WpdbSigningKeyRepository($this->db()));
    }

    public function signingKeys(): SigningKeyService
    {
        return $this->signingKeys ??= new SigningKeyService(new WpdbSigningKeyRepository($this->db()), $this->transaction(), $this->audit(), $this->clock());
    }

    public function licenceStates(): LicenceStates
    {
        return new LicenceStates($this->subscriptions(), $this->entitlements(), $this->plans(), new SettingsReader());
    }

    public function licences(): LicenceService
    {
        return $this->licences ??= new LicenceService(new WpdbLicenceRepository($this->db()), $this->companies(), $this->transaction(), $this->audit(), $this->clock(), $this->random());
    }

    public function licenceCheck(): CheckService
    {
        return $this->licenceCheck ??= new CheckService(new WpdbLicenceRepository($this->db()), $this->companies(), $this->licenceStates(), $this->signer(), $this->transaction(), $this->audit(), $this->clock(), \WfoHq\Licensing\Infrastructure\StagingLicence::seconds());
    }

    public function licensingPurge(): CheckinsPurgeService
    {
        return new CheckinsPurgeService(new WpdbLicenceRepository($this->db()), $this->rateLimiter(), $this->clock());
    }

    public function billingOutbox(): EmailOutbox
    {
        return $this->billingOutbox ??= new EmailOutbox(new WpdbEmailOutbox($this->db()), new EmailTemplates(), new BillingSettingsReader(), $this->clock());
    }

    public function effectApplier(): EffectApplier
    {
        return $this->effects ??= new EffectApplier($this->subscriptions(), new WpdbInvoiceRepository($this->db()), new WpdbEffectRepository($this->db()), $this->audit(), $this->clock());
    }

    public function activation(): ActivationService
    {
        return $this->activation ??= new ActivationService(
            $this->companies(),
            $this->licences(),
            $this->subscriptions(),
            new WpdbInvoiceRepository($this->db()),
            $this->effectApplier(),
            $this->transaction()
        );
    }

    public function invoices(): InvoiceService
    {
        return $this->invoices ??= new InvoiceService(
            $this->subscriptions(),
            $this->plans(),
            $this->companies(),
            new WpdbInvoiceRepository($this->db()),
            new WpdbPaymentRepository($this->db()),
            $this->effectApplier(),
            $this->activation(),
            $this->billingOutbox(),
            new FilterTaxPolicy(),
            new BillingSettingsReader(),
            $this->transaction(),
            $this->audit(),
            $this->clock(),
            new WpRequestContext()
        );
    }

    public function payments(): PaymentService
    {
        return $this->payments ??= new PaymentService(
            $this->subscriptions(),
            $this->companies(),
            new WpdbInvoiceRepository($this->db()),
            new WpdbPaymentRepository($this->db()),
            $this->effectApplier(),
            $this->activation(),
            $this->billingOutbox(),
            $this->transaction(),
            $this->audit(),
            $this->clock(),
            new WpRequestContext()
        );
    }

    public function billingTick(): BillingTickService
    {
        return new BillingTickService(
            $this->subscriptions(),
            $this->plans(),
            $this->companies(),
            $this->invoices(),
            new WpdbInvoiceRepository($this->db()),
            new WpdbPaymentRepository($this->db()),
            $this->activation(),
            $this->billingOutbox(),
            new BillingSettingsReader(),
            $this->transaction(),
            $this->clock()
        );
    }

    public function agentTokens(): AgentTokenService
    {
        return new AgentTokenService(new WpdbAgentTokenRepository($this->db()), new WpdbJobRepository($this->db()), $this->transaction(), $this->audit(), $this->clock(), $this->random(), new WpRequestContext());
    }

    public function provisioning(): ProvisioningService
    {
        return new ProvisioningService(
            new WpdbJobRepository($this->db()),
            $this->companies(),
            $this->subscriptions(),
            $this->plans(),
            $this->licences(),
            new ProvisioningSettingsReader(),
            $this->transaction(),
            $this->audit(),
            $this->clock(),
            new WpRequestContext(),
            new WpdbAgentTokenRepository($this->db())
        );
    }

    public function agentApi(): AgentApiService
    {
        return new AgentApiService(
            new WpdbJobRepository($this->db()),
            $this->companies(),
            $this->licences(),
            new ProvisioningSettingsReader(),
            $this->transaction(),
            $this->audit(),
            $this->clock(),
            $this->random()
        );
    }

    public function runner(): Runner
    {
        // Migrations are the system's own act, whichever request triggers them.
        $audit = new Audit(new WpdbAuditStore($this->db()), $this->clock(), new SystemContext());
        return new Runner($this->db(), $this->clock(), $this->transaction(), $audit, Migrations::dir(), Migrations::LATEST);
    }
}
