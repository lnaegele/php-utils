<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

use Jolutions\PhpUtils\Authentication\Domain\UserInterface;
use Jolutions\PhpUtils\Authentication\Persistence\OidcUserRepositoryInterface;
use Jolutions\PhpUtils\UserFriendlyError\Application\UserFriendlyException;

/**
 * Determines the user of an OpenID Connect identity. Users are only linked via issuer and subject, never via the email address:
 * - linked user exists: it is updated from the claims (OidcUserProvisionerInterface::updateUser)
 * - otherwise a new user is created (OidcUserProvisionerInterface::createUser),
 *   unless another user (local or linked) already has the email address. Then the login is refused.
 */
class OidcUserService
{
    public function __construct(
        private OidcUserRepositoryInterface $userRepository,
        private OidcUserProvisionerInterface $userProvisioner,
    ) {}

    /**
     * @throws UserFriendlyException if the user cannot be created or updated (message is meant for the user)
     */
    public function getOrCreateUser(OidcIdentity $identity): UserInterface
    {
        $email = $identity->getEmail() ?? throw new UserFriendlyException("Der Anmeldedienst hat keine Emailadresse übermittelt. Bitte prüfen Sie, ob die Freigabe der Emailadresse erlaubt ist.", 400);

        $user = $this->userRepository->getUserByOidcSubjectOrNull($identity->issuer, $identity->subject);
        if ($user!==null) {
            $this->checkEmailIsFree($email, $user);
            $this->userProvisioner->updateUser($user, $identity, $email);
            return $user;
        }

        if ($this->userRepository->getUserByEmailOrNull($email)!==null) {
            throw new UserFriendlyException("Es existiert bereits ein Benutzer mit der Emailadresse $email. Er kann sich nicht über den externen Anmeldedienst anmelden.", 409);
        }

        $user = $this->userProvisioner->createUser($identity, $email);
        if ($user->getOidcIssuer()!==$identity->issuer || $user->getOidcSubject()!==$identity->subject) {
            throw new \LogicException('OidcUserProvisionerInterface::createUser() must link the new user to the identity via setOidcIdentity().');
        }
        return $user;
    }

    private function checkEmailIsFree(string $email, UserInterface $user): void
    {
        if (mb_strtolower($email)===mb_strtolower($user->getEmail())) return;
        $otherUser = $this->userRepository->getUserByEmailOrNull($email);
        if ($otherUser!==null && $otherUser->getId()!==$user->getId()) {
            throw new UserFriendlyException("Die Emailadresse $email wird bereits von einem anderen Benutzer verwendet.", 409);
        }
    }
}
