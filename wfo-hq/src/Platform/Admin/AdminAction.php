<?php

namespace WfoHq\Platform\Admin;

use WfoHq\Platform\Errors\CommitUncertain;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Errors\StorageError;
use WfoHq\Platform\Security\Capabilities;

/**
 * Every HQ form goes through here: capability first, then the nonce, then the sanitized input.
 * run() turns the outcome into a notice and redirects back (Post/Redirect/Get).
 */
final class AdminAction
{
    public static function guard(string $nonceAction): Input
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        check_admin_referer($nonceAction);
        return Input::fromRequest();
    }

    /**
     * @param callable(Input): string $work does the operation and returns the success message
     * @param string $back the admin URL to return to
     * @param string|null $backOnSuccess where to go after success (default $back)
     */
    public static function run(string $nonceAction, callable $work, string $back, ?string $backOnSuccess = null): void
    {
        $input = self::guard($nonceAction);
        try {
            Flash::set('success', $work($input));
            $target = $backOnSuccess ?? $back;
        } catch (DomainError | CommitUncertain | StorageError $e) {
            self::fail($e, $input);
            $target = $back;
        }
        wp_safe_redirect($target);
        exit;
    }

    /**
     * Like run(), but a success renders a page in this response instead of redirecting: for something shown once
     * (a new licence key) that must never be stored to survive a redirect. Errors redirect back as in run().
     *
     * @param callable(Input): (callable(): void) $work does the operation and returns the page renderer
     */
    public static function runAndShow(string $nonceAction, callable $work, string $back): void
    {
        $input = self::guard($nonceAction);
        try {
            $render = $work($input);
        } catch (DomainError | CommitUncertain | StorageError $e) {
            self::fail($e, $input);
            wp_safe_redirect($back);
            exit;
        }
        $render();
        exit;
    }

    private static function fail(DomainError|CommitUncertain|StorageError $e, Input $input): void
    {
        if ($e instanceof DomainError) {
            Flash::set('error', $e->getMessage(), $input->old());
            return;
        }
        error_log('Workforce One HQ: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        Flash::set('error', $e instanceof CommitUncertain
            ? __('Saving could not be confirmed. Reload the page and check whether the change was saved before trying again.', 'wfo-hq')
            : __('The database refused the change; nothing was saved.', 'wfo-hq'), $input->old());
    }

    public static function field(string $nonceAction, string $action): void
    {
        wp_nonce_field($nonceAction);
        printf('<input type="hidden" name="action" value="%s">', esc_attr($action));
    }

    public static function url(): string
    {
        return admin_url('admin-post.php');
    }
}
