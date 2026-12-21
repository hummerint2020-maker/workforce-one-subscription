<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\SigningKeyService;
use WfoHq\Platform\Admin\Time;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Security\Capabilities;

/**
 * Signing keys: whether HQ can sign, the registered public keys, and the list the company plugin must trust.
 * Keys are created and retired from the server with WP-CLI only (the secret never passes through a browser).
 */
final class SigningKeysPage
{
    public function __construct(private readonly SigningKeyService $keys, private readonly FileSigner $signer)
    {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE)) {
            wp_die(esc_html__('You do not have access to this page.', 'wfo-hq'), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>' . esc_html__('Licence signing keys', 'wfo-hq') . '</h1>';
        $problem = $this->signer->problem();
        if ($problem === null) {
            printf('<div class="notice notice-success inline"><p>%s</p></div>', esc_html(sprintf(
                /* translators: %s: key id */
                __('HQ signs licences with the key %s.', 'wfo-hq'),
                $this->signer->kid()
            )));
        } else {
            printf('<div class="notice notice-error inline"><p>%s</p></div>', esc_html__('HQ cannot sign licences:', 'wfo-hq') . ' ' . esc_html($problem->getMessage()));
        }

        $keys = $this->keys->all();
        echo '<table class="widefat striped"><thead><tr><th>' . esc_html__('Key id', 'wfo-hq') . '</th><th>' . esc_html__('Fingerprint', 'wfo-hq') . '</th><th>'
            . esc_html__('Public key', 'wfo-hq') . '</th><th>' . esc_html__('Created', 'wfo-hq') . '</th><th>' . esc_html__('Retired', 'wfo-hq') . '</th></tr></thead><tbody>';
        if ($keys === []) {
            echo '<tr><td colspan="5">' . esc_html__('No signing key yet.', 'wfo-hq') . '</td></tr>';
        }
        $trusted = [];
        foreach ($keys as $key) {
            printf(
                '<tr><td><code>%s</code></td><td><code>%s</code></td><td><code>%s</code></td><td>%s</td><td>%s</td></tr>',
                esc_html($key->kid),
                esc_html($key->fingerprint()),
                esc_html($key->publicKey),
                esc_html(Time::show(Dates::toDb($key->createdAt))),
                esc_html($key->retiredAt !== null ? Time::show(Dates::toDb($key->retiredAt)) : '—')
            );
            if (!$key->isRetired()) {
                $trusted[] = sprintf("    '%s' => '%s',", $key->kid, $key->publicKey);
            }
        }
        echo '</tbody></table>';
        if ($trusted !== []) {
            echo '<h2>' . esc_html__('Keys the company plugin trusts', 'wfo-hq') . '</h2><pre>' . esc_html("[\n" . implode("\n", $trusted) . "\n]") . '</pre>';
        }
        echo '<h2>' . esc_html__('From the server', 'wfo-hq') . '</h2><pre>' . esc_html(
            "wp wfo-hq signing-key create --file=/home/<user>/wfohq-keys/hq.key\nwp wfo-hq signing-key list\nwp wfo-hq signing-key retire <kid> --reason=\"...\""
        ) . '</pre>';
        echo '<p class="description">' . esc_html__('Run them as the user PHP runs as, keep the file outside the WordPress folder, and keep an encrypted copy offline: losing it means company sites fall back to limited mode once their last licence expires.', 'wfo-hq') . '</p></div>';
    }
}
