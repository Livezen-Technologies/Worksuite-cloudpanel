<?php

namespace App\Support\WorkSuite;

/** Who a OneAuth token or API Manager assertion says the caller is, before mapping to a local user. */
final class Principal
{
    /**
     * @param  string  $source  'oneauth' | 'gateway'
     * @param  string[]  $scopes
     */
    public function __construct(
        public readonly string $source,
        public readonly string $subject,
        public readonly string $tenant,
        public readonly array $scopes,
        public readonly ?string $clientId = null,
        public readonly bool $isClient = false,
        public readonly ?string $sessionId = null,
        public readonly ?string $issuer = null,
        public readonly ?string $token = null,
        /** OneAuth acr urn:worksuite:acr:mfa (or a second factor in amr). */
        public readonly bool $mfa = false,
    ) {}
}
