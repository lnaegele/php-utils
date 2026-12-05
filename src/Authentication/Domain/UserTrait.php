<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain;

trait UserTrait
{
    public string $email;
    public bool $isEmailConfirmed;
    public ?string $passwordHash;
    public ?string $replacementEmail;
    public ?string $confirmationToken;
    public ?\DateTime $confirmationTokenValidUntil;
    /**
     * OpenID Connect identity (null for local users). Declared with default values, so existing user classes keep working.
     * Do not declare them again (e.g. as promoted constructor parameters), but use setOidcIdentity().
     */
    public ?string $oidcIssuer = null;
    public ?string $oidcSubject = null;

    public abstract function getId(): int;

    public abstract function getFullUserName(): ?string;
    

    public function getEmail(): string {
        return $this->email;
    }

    public function setEmail(string $email): void {
        $this->email = $email;
    }

    public function isEmailConfirmed(): bool {
        return $this->isEmailConfirmed;
    }

    public function setEmailConfirmed(bool $isEmailConfirmed): void {
        $this->isEmailConfirmed = $isEmailConfirmed;
    }

    public function getPasswordHash(): ?string {
        return $this->passwordHash;
    }

    public function setPasswordHash(?string $passwordHash): void {
        $this->passwordHash = $passwordHash;
    }

    public function getReplacementEmail(): ?string {
        return $this->replacementEmail;
    }

    public function setReplacementEmail(?string $replacementEmail): void {
        $this->replacementEmail = $replacementEmail;
    }

    public function getConfirmationToken(): ?string {
        return $this->confirmationToken;
    }

    public function setConfirmationToken(?string $confirmationToken): void {
        $this->confirmationToken = $confirmationToken;
    }

    public function getConfirmationTokenValidUntil(): ?\DateTime {
        return $this->confirmationTokenValidUntil;
    }

    public function setConfirmationTokenValidUntil(?\DateTime $confirmationTokenValidUntil): void {
        $this->confirmationTokenValidUntil = $confirmationTokenValidUntil;
    }

    public function getOidcIssuer(): ?string {
        return $this->oidcIssuer;
    }

    public function getOidcSubject(): ?string {
        return $this->oidcSubject;
    }

    public function setOidcIdentity(?string $oidcIssuer, ?string $oidcSubject): void {
        if (($oidcIssuer===null) !== ($oidcSubject===null)) throw new \InvalidArgumentException('OIDC issuer and subject must either both be set or both be null.');
        $this->oidcIssuer = $oidcIssuer;
        $this->oidcSubject = $oidcSubject;
    }

    public function isOidcUser(): bool {
        return $this->oidcSubject !== null;
    }
}