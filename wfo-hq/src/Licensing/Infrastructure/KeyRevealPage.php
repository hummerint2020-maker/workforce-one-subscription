<?php

namespace WfoHq\Licensing\Infrastructure;

/**
 * Shows a new licence key once, in the response to the form that made it. Nothing keeps it: no redirect,
 * no transient, no cache, and the back link carries no referrer.
 */
final class KeyRevealPage
{
    public static function render(string $companyName, string $plainKey, string $backUrl): void
    {
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>' . esc_html__('New licence key', 'wfo-hq') . '</title>';
        echo '<style>body{font:15px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;max-width:720px;margin:48px auto;padding:0 16px;color:#1d2327}'
            . 'input{width:100%;font:16px monospace;padding:10px;box-sizing:border-box}.warn{background:#fcf9e8;border-left:4px solid #dba617;padding:12px}</style></head><body>';
        printf('<h1>%s</h1>', esc_html(sprintf(
            /* translators: %s: company name */
            __('New licence key for %s', 'wfo-hq'),
            $companyName
        )));
        printf('<p class="warn">%s</p>', esc_html__('Copy it now into the company site. This is the only time it is shown: HQ keeps only a fingerprint of it, and reloading this page will not show it again.', 'wfo-hq'));
        printf('<p><input type="text" readonly value="%s" onclick="this.select()" autocomplete="off" spellcheck="false"></p>', esc_attr($plainKey));
        printf('<p><a href="%s" rel="noreferrer">%s</a></p>', esc_url($backUrl), esc_html__('Back to the company', 'wfo-hq'));
        echo '</body></html>';
    }
}
