<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

/**
 * A user authenticated by the OpenID Connect provider: the validated claims of the id token
 * (plus the claims of the userinfo endpoint, if enabled).
 */
class OidcIdentity
{
    /**
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public readonly string $issuer,
        public readonly string $subject,
        public readonly array $claims,
    ) {}

    public function getClaim(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->claims) ? $this->claims[$name] : $default;
    }

    public function getEmail(): ?string
    {
        return $this->getStringClaim('email');
    }

    public function isEmailVerified(): bool
    {
        return $this->getClaim('email_verified') === true;
    }

    public function getGivenName(): ?string
    {
        return $this->getStringClaim('given_name');
    }

    public function getFamilyName(): ?string
    {
        return $this->getStringClaim('family_name');
    }

    public function getName(): ?string
    {
        return $this->getStringClaim('name');
    }

    /**
     * @return string[] values of a claim that contains a list (e.g. "groups"), empty if the claim is missing
     */
    public function getListClaim(string $name): array
    {
        $value = $this->getClaim($name);
        if (is_string($value)) return [$value];
        if (!is_array($value)) return [];
        return array_values(array_filter($value, 'is_string'));
    }

    private function getStringClaim(string $name): ?string
    {
        $value = $this->getClaim($name);
        return is_string($value) && trim($value)!=='' ? trim($value) : null;
    }
}
