<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

/**
 * A started login at the OpenID Connect provider, identified by its state. Can be used only once.
 */
class OidcLoginRequest
{
    public function __construct(
        public readonly string $state,
        public readonly string $nonce,
        /** PKCE code verifier, null if the provider does not support PKCE */
        public readonly ?string $codeVerifier,
        /** Relative URL of the frontend to return to after the login */
        public readonly ?string $returnUrl,
        public readonly \DateTime $validUntil,
    ) {}
}
