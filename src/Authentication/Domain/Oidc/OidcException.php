<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

/**
 * Technical error during the OpenID Connect login (provider not reachable, invalid response or token, ...).
 * The message is meant for the log, not for the user.
 */
class OidcException extends \Exception
{
}
