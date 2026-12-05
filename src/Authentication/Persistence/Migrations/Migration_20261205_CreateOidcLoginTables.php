<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence\Migrations;

use Jolutions\PhpUtils\Migration\Persistence\MigrationInterface;
use PDO;

/**
 * Creates the tables of PdoOidcLoginRequestRepository. Register it in the MigrationManager of the application.
 */
class Migration_20261205_CreateOidcLoginTables implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE `sys_oidc_login_requests` (
                `state` VARCHAR(100) NOT NULL COLLATE 'utf8mb4_bin',
                `nonce` VARCHAR(100) NOT NULL COLLATE 'utf8mb4_bin',
                `codeVerifier` VARCHAR(128) NULL DEFAULT NULL COLLATE 'utf8mb4_bin',
                `returnUrl` VARCHAR(500) NULL DEFAULT NULL COLLATE 'utf8mb4_general_ci',
                `validUntil` DATETIME NOT NULL,
                PRIMARY KEY (`state`) USING BTREE,
                INDEX `validUntil` (`validUntil`) USING BTREE
            )
            COLLATE='utf8mb4_general_ci'
            ENGINE=InnoDB;"
        );
        $pdo->exec(
            "CREATE TABLE `sys_oidc_login_codes` (
                `codeHash` CHAR(64) NOT NULL COLLATE 'ascii_bin',
                `userId` BIGINT(20) UNSIGNED NOT NULL,
                `validUntil` DATETIME NOT NULL,
                PRIMARY KEY (`codeHash`) USING BTREE,
                INDEX `validUntil` (`validUntil`) USING BTREE
            )
            COLLATE='utf8mb4_general_ci'
            ENGINE=InnoDB;"
        );
    }
}
