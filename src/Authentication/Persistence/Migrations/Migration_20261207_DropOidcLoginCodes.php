<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Persistence\Migrations;

use Jolutions\PhpUtils\Migration\Persistence\MigrationInterface;
use PDO;

/**
 * Since version 3.0 the provider redirects to the frontend, which completes the login directly with code and state,
 * so the one-time login codes of version 2.1 are not needed anymore. Register it after Migration_20261205_CreateOidcLoginTables.
 */
class Migration_20261207_DropOidcLoginCodes implements MigrationInterface
{
    public function up(PDO $pdo): void
    {
        $pdo->exec("DROP TABLE IF EXISTS `sys_oidc_login_codes`;");
    }
}
