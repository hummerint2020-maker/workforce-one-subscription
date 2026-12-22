<?php

namespace WfoHq\Provisioning\Infrastructure;

/** Shows a new agent token once, in the response to the form that made it. Nothing keeps it. */
final class TokenRevealPage
{
    public static function render(string $agentName, string $plainToken, string $backUrl): void
    {
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>' . esc_html__('New agent token', 'wfo-hq') . '</title>';
        echo '<style>body{font:15px/1.5 -apple-system,Segoe UI,Roboto,sans-serif;max-width:760px;margin:48px auto;padding:0 16px;color:#1d2327}'
            . 'input{width:100%;font:15px monospace;padding:10px;box-sizing:border-box}.warn{background:#fcf9e8;border-left:4px solid #dba617;padding:12px}</style></head><body>';
        printf('<h1>%s</h1>', esc_html(sprintf(
            /* translators: %s: agent name */
            __('New token for the agent "%s"', 'wfo-hq'),
            $agentName
        )));
        printf('<p class="warn">%s</p>', esc_html__('Copy it now into /etc/wfo-agent.conf on the server (see the agent guide). This is the only time it is shown: HQ keeps only a fingerprint of it.', 'wfo-hq'));
        printf('<p><label>%s<input type="text" readonly value="%s" onclick="this.select()" autocomplete="off" spellcheck="false"></label></p>', esc_html__('Token', 'wfo-hq'), esc_attr($plainToken));
        printf('<p><label>%s<input type="text" readonly value="%s" onclick="this.select()" autocomplete="off" spellcheck="false"></label></p>', esc_html__('The line for the config file', 'wfo-hq'), esc_attr('agent_token = ' . $plainToken));
        printf('<p><a href="%s" rel="noreferrer">%s</a></p>', esc_url($backUrl), esc_html__('Back to the agents', 'wfo-hq'));
        echo '</body></html>';
    }
}
