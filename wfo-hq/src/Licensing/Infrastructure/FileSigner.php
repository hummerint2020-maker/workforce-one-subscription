<?php

namespace WfoHq\Licensing\Infrastructure;

use WfoHq\Licensing\Application\Signer;
use WfoHq\Licensing\Application\SigningKeyRepository;
use WfoHq\Licensing\Application\SigningUnavailable;
use WfoHq\Licensing\Domain\Base64Url;

/**
 * Signs with the key in the file named by WFOHQ_SIGNING_KEY_FILE (in wp-config.php). The file lives outside
 * WordPress, readable by its owner only, and its public half must match the one registered in signing_keys.
 * Any doubt: no signing (the endpoint answers 503 and HQ shows why), never a guess.
 */
final class FileSigner implements Signer
{
    /** @var array{kid: string, secret: string}|null */
    private ?array $key = null;
    private ?SigningUnavailable $failure = null;

    public function __construct(private readonly SigningKeyRepository $keys, private readonly ?string $path, private readonly string $wordpressDir)
    {
    }

    public static function fromConfig(SigningKeyRepository $keys): self
    {
        $path = defined('WFOHQ_SIGNING_KEY_FILE') ? constant('WFOHQ_SIGNING_KEY_FILE') : null;
        return new self($keys, is_string($path) && $path !== '' ? $path : null, ABSPATH);
    }

    public function kid(): string
    {
        return $this->load()['kid'];
    }

    public function sign(string $message): string
    {
        return sodium_crypto_sign_detached($message, $this->load()['secret']);
    }

    /** Why HQ cannot sign, or null when it can. */
    public function problem(): ?SigningUnavailable
    {
        try {
            $this->load();
            return null;
        } catch (SigningUnavailable $e) {
            return $e;
        }
    }

    /** @return array{kid: string, secret: string} */
    private function load(): array
    {
        if ($this->key !== null) {
            return $this->key;
        }
        if ($this->failure !== null) {
            throw $this->failure;
        }
        try {
            return $this->key = $this->read();
        } catch (SigningUnavailable $e) {
            $this->failure = $e;
            throw $e;
        }
    }

    /** @return array{kid: string, secret: string} */
    private function read(): array
    {
        if ($this->path === null) {
            throw new SigningUnavailable('not_configured', 'WFOHQ_SIGNING_KEY_FILE is not set in wp-config.php.');
        }
        if (!function_exists('sodium_crypto_sign_detached')) {
            throw new SigningUnavailable('no_sodium', 'PHP has no sodium extension.');
        }
        if (!str_starts_with($this->path, '/')) {
            throw new SigningUnavailable('relative_path', 'WFOHQ_SIGNING_KEY_FILE must be an absolute path.');
        }
        clearstatcache(true, $this->path);
        $real = realpath($this->path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new SigningUnavailable('unreadable', 'The signing key file cannot be read.');
        }
        if (KeyFile::isInside($real, $this->wordpressDir)) {
            throw new SigningUnavailable('inside_wordpress', 'The signing key file is inside the WordPress folder; move it outside.');
        }
        $perms = fileperms($real);
        if ($perms === false || ($perms & 0077) !== 0) {
            throw new SigningUnavailable('permissions', 'The signing key file is readable by others; run chmod 400 on it.');
        }
        $contents = file_get_contents($real); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file outside WordPress.
        $parsed = is_string($contents) ? KeyFile::parse($contents) : null;
        if ($parsed === null) {
            throw new SigningUnavailable('malformed', 'The signing key file is not in the expected format.');
        }
        $registered = $this->keys->find($parsed['kid']);
        if ($registered === null) {
            throw new SigningUnavailable('unknown_kid', 'The key ' . $parsed['kid'] . ' is not registered in HQ.');
        }
        if ($registered->isRetired()) {
            throw new SigningUnavailable('retired', 'The key ' . $parsed['kid'] . ' is retired.');
        }
        $public = Base64Url::encode(sodium_crypto_sign_publickey_from_secretkey($parsed['secret']));
        if (!hash_equals($registered->publicKey, $public)) {
            throw new SigningUnavailable('mismatch', 'The signing key file does not match the public key registered for ' . $parsed['kid'] . '.');
        }
        return $parsed;
    }
}
