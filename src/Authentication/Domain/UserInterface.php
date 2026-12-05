<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain;

interface UserInterface
{
    public function getId(): int;
    
    public function getFullUserName(): ?string;

    public function getEmail(): string;
    public function setEmail(string $email): void;

    public function isEmailConfirmed(): bool;
    public function setEmailConfirmed(bool $isEmailConfirmed): void;

    public function getPasswordHash(): ?string;
    public function setPasswordHash(?string $passwordHash): void;

    public function getReplacementEmail(): ?string;
    public function setReplacementEmail(?string $replacementEmail): void;

    public function getConfirmationToken(): ?string;
    public function setConfirmationToken(?string $confirmationToken): void;

    public function getConfirmationTokenValidUntil(): ?\DateTime;
    public function setConfirmationTokenValidUntil(?\DateTime $confirmationTokenValidUntil): void;

    /**
     * Issuer of the OpenID Connect provider the user is linked to, or null for a local user (login with email and password).
     */
    public function getOidcIssuer(): ?string;

    /**
     * Subject ("sub" claim) of the user at the OpenID Connect provider, or null for a local user.
     */
    public function getOidcSubject(): ?string;

    /**
     * Links the user to an OpenID Connect identity (or makes it a local user again, if both are null).
     */
    public function setOidcIdentity(?string $oidcIssuer, ?string $oidcSubject): void;

    /**
     * Whether the user logs in via OpenID Connect. Such a user has no password and its email address is managed by the provider.
     */
    public function isOidcUser(): bool;
}