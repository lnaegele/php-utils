<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Application;

class OidcLoginStartDto
{
    public function __construct(
        /** URL of the provider's login, the frontend redirects the browser to it */
        public string $authorizationUrl,
        /** must be stored by the frontend (e.g. sessionStorage) and compared with the state of the redirect back */
        public string $state,
    ) {}
}
