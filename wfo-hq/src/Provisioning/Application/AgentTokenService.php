<?php

namespace WfoHq\Provisioning\Application;

use WfoHq\Platform\Audit\Audit;
use WfoHq\Platform\Audit\RequestContext;
use WfoHq\Platform\Clock\Clock;
use WfoHq\Platform\Db\Dates;
use WfoHq\Platform\Db\Transaction;
use WfoHq\Platform\Errors\DomainError;
use WfoHq\Platform\Security\Random;
use WfoHq\Platform\Support\Reason;
use WfoHq\Provisioning\Domain\AgentToken;
use WfoHq\Provisioning\Domain\AgentTokenKey;

/** Agent tokens: made in HQ, shown once, kept as a hash; revoking cannot be undone. */
final class AgentTokenService
{
    public function __construct(
        private readonly AgentTokenRepository $tokens,
        private readonly JobRepository $jobs,
        private readonly Transaction $transaction,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Random $random,
        private readonly RequestContext $context,
    ) {
    }

    /** @return array{id: int, token: string} the token in plain text, to show once */
    public function create(string $name, string $serverCode, string $allowedIp, string $baseDomain): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainError('agent.name_invalid', 'Give the agent a name of up to 100 characters.');
        }
        $serverCode = trim($serverCode);
        if ($serverCode !== '' && !preg_match('/^[a-z0-9_-]{1,32}$/D', $serverCode)) {
            throw new DomainError('agent.server_invalid', 'The server code is up to 32 lowercase letters, digits, _ or -.');
        }
        $allowedIp = self::normaliseIp(trim($allowedIp));
        $baseDomain = strtolower(trim($baseDomain));
        if ($baseDomain !== '' && !preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $baseDomain)) {
            throw new DomainError('agent.domain_invalid', 'The base domain is not a valid domain name.');
        }
        return $this->transaction->run(function () use ($name, $serverCode, $allowedIp, $baseDomain): array {
            $key = AgentTokenKey::fromBytes($this->random->bytes(AgentTokenKey::BYTES));
            $id = $this->tokens->insert([
                'name' => $name, 'token_hash' => $key->hash(), 'token_prefix' => $key->prefix(), 'server_code' => $serverCode,
                'allowed_ip' => $allowedIp, 'base_domain' => $baseDomain, 'created_at' => Dates::toDb($this->clock->now()),
                'created_by' => max(0, $this->context->actorUserId()),
            ]);
            $this->audit->record('agent.created', 'agent', $id, ['name' => $name, 'prefix' => $key->prefix(), 'server_code' => $serverCode, 'allowed_ip' => $allowedIp, 'base_domain' => $baseDomain]);
            return ['id' => $id, 'token' => $key->plain()];
        });
    }

    /** $evenIfBusy: revoke although the agent holds jobs (they then go to review when their claim runs out). */
    public function revoke(int $id, string $expectedPrefix, string $reason, bool $evenIfBusy = false): void
    {
        $reason = Reason::check($reason);
        $held = $this->jobs->heldBy($id);
        if ($held > 0 && !$evenIfBusy) {
            throw new DomainError('agent.busy', sprintf('This agent is working on %d job(s) now. Wait until they finish, or tick "revoke anyway" (for example if the server was broken into): those jobs then go to review.', $held));
        }
        $this->transaction->run(function () use ($id, $expectedPrefix, $reason, $held): void {
            $token = $this->tokens->find($id, true);
            if ($token === null || !$token->isActive()) {
                throw new DomainError('agent.not_found', 'That agent token does not exist or is already revoked.');
            }
            if (!hash_equals($token->prefix, $expectedPrefix)) {
                throw new DomainError('agent.changed_meanwhile', 'This token changed since the page was opened. Nothing was done.');
            }
            $this->tokens->revoke($id, max(0, $this->context->actorUserId()), $reason, $this->clock->now());
            $this->audit->record('agent.revoked', 'agent', $id, ['prefix' => $token->prefix, 'reason' => $reason, 'jobs_held' => $held]);
        });
    }

    /** The active agent for an Authorization header, or null (unknown, revoked or from another address). */
    public function authenticate(string $header, string $ip): ?AgentToken
    {
        $key = AgentTokenKey::parseBearer($header);
        if ($key === null) {
            return null;
        }
        $token = $this->tokens->findByHash($key->hash());
        if ($token === null || !$token->isActive() || ($token->allowedIp !== '' && $token->allowedIp !== $ip)) {
            return null;
        }
        return $token;
    }

    public function touch(AgentToken $token, string $ip, string $version): void
    {
        $now = $this->clock->now();
        if ($token->lastUsedAt !== null && $token->lastUsedAt > $now->modify('-1 minute') && $token->lastIp === $ip && $token->lastAgentVersion === $version) {
            return;
        }
        $this->tokens->touch($token->id, $ip, $version, $now);
    }

    /** The address in the form the request's address comes in (compressed IPv6, mapped IPv4 as IPv4). */
    private static function normaliseIp(string $ip): string
    {
        if ($ip === '') {
            return '';
        }
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            throw new DomainError('agent.ip_invalid', 'The server IP is not a valid address.');
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }
        return (string) inet_ntop($packed);
    }

    /** @return list<AgentToken> */
    public function all(): array
    {
        return $this->tokens->all();
    }
}
