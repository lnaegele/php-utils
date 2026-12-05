<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence;

use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcLoginRequest;

/**
 * Stores the started OpenID Connect logins.
 * PdoOidcLoginRequestRepository is a ready-to-use implementation (with Migration_20261205_CreateOidcLoginTables
 * and Migration_20261207_DropOidcLoginCodes).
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
     * Removes expired login requests (of logins that were never completed).
     */
    public function deleteExpired(): void;
}
