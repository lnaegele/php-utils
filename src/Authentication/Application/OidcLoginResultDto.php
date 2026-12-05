<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Application;

class OidcLoginResultDto
{
    public function __construct(
        /** session token, like the result of AuthApplicationService::login() */
        public string $token,
        /** relative URL of the frontend given at start(), null if none */
        public ?string $returnUrl,
    ) {}
}
