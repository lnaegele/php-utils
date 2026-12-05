<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

use Jolutions\PhpUtils\Authentication\Domain\UserInterface;

/**
 * Implemented by the application: creates and updates users that log in via OpenID Connect.
 * This is the place to map claims (e.g. "groups") to the application's own fields and rights.
 */
interface OidcUserProvisionerInterface
{
    /**
     * Called on the first login of an identity. Must create and persist a new user, linked via
     * $user->setOidcIdentity($identity->issuer, $identity->subject), with $email as email address
     * (and usually isEmailConfirmed = true and no password).
     * It is already checked that no other user has this email address.
     */
    public function createUser(OidcIdentity $identity, string $email): UserInterface;

    /**
     * Called on every further login. Must update and persist the user from the current claims
     * (e.g. name, email address and rights), so changes at the provider are taken over.
     * It is already checked that no other user has this email address.
     */
    public function updateUser(UserInterface $user, OidcIdentity $identity, string $email): void;
}
