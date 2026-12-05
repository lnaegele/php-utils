<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence;

use Jolutions\PhpUtils\Authentication\Domain\UserInterface;

/**
 * User repository of applications that allow the login via OpenID Connect.
 * @template T of UserInterface
 * @extends UserRepositoryInterface<T>
 */
interface OidcUserRepositoryInterface extends UserRepositoryInterface
{
    /**
     * @return ?T the user linked to this OpenID Connect identity
     */
    public function getUserByOidcSubjectOrNull(string $oidcIssuer, string $oidcSubject): ?UserInterface;
}
