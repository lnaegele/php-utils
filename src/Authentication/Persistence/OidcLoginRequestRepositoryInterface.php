<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence;

use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcLoginRequest;

/**
 * Stores the started OpenID Connect logins and the one-time login codes handed to the frontend.
 * PdoOidcLoginRequestRepository is a ready-to-use implementation (with Migration_20261205_CreateOidcLoginTables).
 */
interface OidcLoginRequestRepositoryInterface
{
    public function insertLoginRequest(OidcLoginRequest $loginRequest): void;

    /**
     * Returns the login request and deletes it, so it can be used only once.
     * @return ?OidcLoginRequest null if it does not exist (anymore) or is expired
     */
    public function takeLoginRequest(string $state): ?OidcLoginRequest;

    /**
     * @param string $loginCodeHash SHA-256 hash of the one-time login code (the code itself is not stored)
     */
    public function insertLoginCode(string $loginCodeHash, int $userId, \DateTime $validUntil): void;

    /**
     * Returns the user id of the login code and deletes it, so it can be used only once.
     * @return ?int null if it does not exist (anymore) or is expired
     */
    public function takeLoginCode(string $loginCodeHash): ?int;

    /**
     * Removes expired login requests and login codes (e.g. of logins that were never completed).
     */
    public function deleteExpired(): void;
}
