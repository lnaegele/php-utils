<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence;

use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcLoginRequest;
use PDO;

/**
 * Stores OpenID Connect login requests in the table of Migration_20261205_CreateOidcLoginTables.
 * Requests are taken with DELETE, so even concurrent requests can use each one only once.
 */
class PdoOidcLoginRequestRepository implements OidcLoginRequestRepositoryInterface
{
    private const DATE_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private PDO $pdo,
    ) {}

    public function insertLoginRequest(OidcLoginRequest $loginRequest): void
    {
        $statement = $this->pdo->prepare("INSERT INTO `sys_oidc_login_requests` (`state`, `nonce`, `codeVerifier`, `returnUrl`, `validUntil`) VALUES (:state, :nonce, :codeVerifier, :returnUrl, :validUntil);");
        $statement->execute([
            'state' => $loginRequest->state,
            'nonce' => $loginRequest->nonce,
            'codeVerifier' => $loginRequest->codeVerifier,
            'returnUrl' => $loginRequest->returnUrl,
            'validUntil' => $loginRequest->validUntil->format(self::DATE_FORMAT),
        ]);
        $statement->closeCursor();
    }

    public function takeLoginRequest(string $state): ?OidcLoginRequest
    {
        $statement = $this->pdo->prepare("SELECT * FROM `sys_oidc_login_requests` WHERE `state` = :state;");
        $statement->execute(['state' => $state]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if ($row===false) return null;

        // only the request that deletes the row may use it
        $statement = $this->pdo->prepare("DELETE FROM `sys_oidc_login_requests` WHERE `state` = :state;");
        $statement->execute(['state' => $state]);
        $isDeleted = $statement->rowCount() > 0;
        $statement->closeCursor();
        if (!$isDeleted) return null;

        $validUntil = \DateTime::createFromFormat(self::DATE_FORMAT, $row['validUntil']) ?: new \DateTime('@0');
        if ($validUntil < new \DateTime()) return null;
        return new OidcLoginRequest($row['state'], $row['nonce'], $row['codeVerifier'], $row['returnUrl'], $validUntil);
    }

    public function deleteExpired(): void
    {
        $statement = $this->pdo->prepare("DELETE FROM `sys_oidc_login_requests` WHERE `validUntil` < :now;");
        $statement->execute(['now' => (new \DateTime())->format(self::DATE_FORMAT)]);
        $statement->closeCursor();
    }
}
