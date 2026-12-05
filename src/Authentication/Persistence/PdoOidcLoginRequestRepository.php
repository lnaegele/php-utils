<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence;

use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcLoginRequest;
use PDO;

/**
 * Stores OpenID Connect login requests and login codes in the tables of Migration_20261205_CreateOidcLoginTables.
 * Entries are taken with DELETE, so even concurrent requests can use each entry only once.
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
        $row = $this->takeRow('sys_oidc_login_requests', 'state', $state);
        if ($row===null) return null;
        return new OidcLoginRequest($row['state'], $row['nonce'], $row['codeVerifier'], $row['returnUrl'], $this->toDateTime($row['validUntil']));
    }

    public function insertLoginCode(string $loginCodeHash, int $userId, \DateTime $validUntil): void
    {
        $statement = $this->pdo->prepare("INSERT INTO `sys_oidc_login_codes` (`codeHash`, `userId`, `validUntil`) VALUES (:codeHash, :userId, :validUntil);");
        $statement->execute([
            'codeHash' => $loginCodeHash,
            'userId' => $userId,
            'validUntil' => $validUntil->format(self::DATE_FORMAT),
        ]);
        $statement->closeCursor();
    }

    public function takeLoginCode(string $loginCodeHash): ?int
    {
        $row = $this->takeRow('sys_oidc_login_codes', 'codeHash', $loginCodeHash);
        return $row===null ? null : (int)$row['userId'];
    }

    public function deleteExpired(): void
    {
        $now = (new \DateTime())->format(self::DATE_FORMAT);
        foreach (['sys_oidc_login_requests', 'sys_oidc_login_codes'] as $table) {
            $statement = $this->pdo->prepare("DELETE FROM `$table` WHERE `validUntil` < :now;");
            $statement->execute(['now' => $now]);
            $statement->closeCursor();
        }
    }

    /**
     * Reads and deletes a row. Returns null if it does not exist, another request deleted it first, or it is expired.
     * @return ?array<string, mixed>
     */
    private function takeRow(string $table, string $keyColumn, string $key): ?array
    {
        $statement = $this->pdo->prepare("SELECT * FROM `$table` WHERE `$keyColumn` = :keyValue;");
        $statement->execute(['keyValue' => $key]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if ($row===false) return null;

        $statement = $this->pdo->prepare("DELETE FROM `$table` WHERE `$keyColumn` = :keyValue;");
        $statement->execute(['keyValue' => $key]);
        $isDeleted = $statement->rowCount() > 0;
        $statement->closeCursor();
        if (!$isDeleted) return null;

        return $this->toDateTime($row['validUntil']) < new \DateTime() ? null : $row;
    }

    private function toDateTime(string $value): \DateTime
    {
        return \DateTime::createFromFormat(self::DATE_FORMAT, $value) ?: new \DateTime('@0');
    }
}
