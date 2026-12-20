<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\SigningKeyService;
use WfoHq\Licensing\Domain\Base64Url;
use WfoHq\Licensing\Domain\SigningKey;
use WfoHq\Platform\Errors\DomainError;

/**
 * Manages HQ's licence signing keys from the server.
 */
final class SigningKeyCommand
{
    public function __construct(private readonly SigningKeyService $keys, private readonly FileSigner $signer)
    {
    }

    /**
     * Creates a signing key: writes the secret to a new file (mode 0400) and registers the public key.
     *
     * ## OPTIONS
     *
     * --file=<path>
     * : Absolute path of the new key file, outside the WordPress folder. It must not exist yet.
     *
     * [--kid=<kid>]
     * : Key id (1-16 lower-case letters or digits). Default: the year and the next free letter.
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function create(array $args, array $assoc): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            \WP_CLI::error('PHP has no sodium extension.');
        }
        $file = (string) ($assoc['file'] ?? '');
        if ($file === '' || !str_starts_with($file, '/')) {
            \WP_CLI::error('--file must be an absolute path.');
        }
        $dir = realpath(dirname($file));
        if ($dir === false || !is_dir($dir) || !is_writable($dir)) {
            \WP_CLI::error('The folder of --file does not exist or cannot be written.');
        }
        $target = $dir . '/' . basename($file);
        foreach ([ABSPATH, WP_CONTENT_DIR] as $wordpress) {
            if (KeyFile::isInside($target, $wordpress)) {
                \WP_CLI::error('The key file must be outside the WordPress folder.');
            }
        }
        if (file_exists($target)) {
            \WP_CLI::error('That file already exists; pick a new name (an existing key is never overwritten).');
        }
        try {
            $kid = SigningKey::checkKid(isset($assoc['kid']) ? (string) $assoc['kid'] : $this->keys->nextKid());
            if ($this->keys->find($kid) !== null) {
                throw new DomainError('signing_key.exists', 'The key id ' . $kid . ' is already used.');
            }
        } catch (DomainError $e) {
            \WP_CLI::error($e->getMessage());
        }

        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = Base64Url::encode(sodium_crypto_sign_publickey($pair));
        $line = KeyFile::line($kid, $secret);
        sodium_memzero($pair);
        sodium_memzero($secret);

        $old = umask(0277);
        $handle = @fopen($target, 'x'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- a new file outside WordPress; 'x' never overwrites.
        umask($old);
        if ($handle === false) {
            \WP_CLI::error('Could not create the key file.');
        }
        $written = fwrite($handle, $line); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        sodium_memzero($line);
        chmod($target, 0400); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
        if ($written === false) {
            unlink($target); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            \WP_CLI::error('Could not write the key file.');
        }
        try {
            $key = $this->keys->register($kid, $public);
        } catch (\Throwable $e) {
            unlink($target); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            \WP_CLI::error('The key was not registered (' . $e->getMessage() . '); the file was removed.');
        }
        \WP_CLI::success(sprintf('Created signing key %s (fingerprint %s) in %s.', $key->kid, $key->fingerprint(), $target));
        \WP_CLI::log('Add to wp-config.php:');
        \WP_CLI::log(sprintf("define('WFOHQ_SIGNING_KEY_FILE', '%s');", $target));
        \WP_CLI::log('Trusted key for the company plugin:');
        \WP_CLI::log(sprintf("'%s' => '%s',", $key->kid, $key->publicKey));
        \WP_CLI::log('Keep an encrypted copy of the file offline.');
    }

    /**
     * Lists the registered signing keys.
     *
     * @subcommand list
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function listKeys(array $args, array $assoc): void
    {
        $current = $this->signer->problem() === null ? $this->signer->kid() : null;
        foreach ($this->keys->all() as $key) {
            \WP_CLI::log(sprintf(
                '%s  %s  %s  created %s%s%s',
                $key->kid,
                $key->fingerprint(),
                $key->publicKey,
                $key->createdAt->format('Y-m-d H:i'),
                $key->retiredAt !== null ? '  retired ' . $key->retiredAt->format('Y-m-d H:i') : '',
                $key->kid === $current ? '  (signing now)' : ''
            ));
        }
    }

    /**
     * Retires a signing key: HQ stops signing with it.
     *
     * ## OPTIONS
     *
     * <kid>
     * : The key id.
     *
     * --reason=<reason>
     * : Why (kept in the audit log).
     *
     * @param list<string> $args
     * @param array<string, string> $assoc
     */
    public function retire(array $args, array $assoc): void
    {
        $current = $this->signer->problem() === null ? $this->signer->kid() : null;
        try {
            $this->keys->retire((string) ($args[0] ?? ''), (string) ($assoc['reason'] ?? ''), $current);
        } catch (DomainError $e) {
            \WP_CLI::error($e->getMessage());
        }
        \WP_CLI::success('Retired ' . ($args[0] ?? '') . '.');
    }
}
