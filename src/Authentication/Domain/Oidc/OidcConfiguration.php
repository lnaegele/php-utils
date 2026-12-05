<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

use Jolutions\PhpUtils\Appsettings\AppsettingsManager;

/**
 * Configuration of the login via an OpenID Connect provider (authorization code flow, confidential client),
 * read from the appsettings key "OidcConfiguration".
 */
class OidcConfiguration
{
    /** Issuer exactly as stated in the provider's discovery document, e.g. "https://account.example.com/oauth2/" */
    public string $issuer;

    public string $clientId;

    public string $clientSecret;

    /** Absolute URL of the callback route (GET .../Auth/Oidc/Callback), as registered at the provider */
    public string $redirectUri;

    /**
     * Absolute URL of the frontend page that completes the login. It receives the query parameters
     * "code" and "returnUrl" on success, or "error" and "error_description" on failure.
     */
    public string $frontendCallbackUrl;

    /** Space separated scopes, must contain "openid" */
    public string $scopes = 'openid profile email';

    /** Additionally load the claims from the userinfo endpoint (if the provider does not put all claims into the id token) */
    public bool $useUserinfoEndpoint = false;

    /** Seconds to wait for each request to the provider */
    public int $httpTimeout = 10;

    /**
     * Directory to cache the discovery document and the signing keys (relative to the appsettings directory or absolute).
     * Null: they are fetched for every login.
     */
    public ?string $cacheDirectory = null;

    /** Seconds the discovery document and the signing keys are cached */
    public int $cacheTtl = 3600;

    public static function fromAppsettings(AppsettingsManager $appsettingsManager): self
    {
        /** @var OidcConfiguration $configuration */
        $configuration = $appsettingsManager->getConfiguration(self::class);
        $configuration->validate();
        return $configuration;
    }

    /**
     * @throws \Exception if a required setting is missing or invalid
     */
    public function validate(): void
    {
        foreach (['issuer', 'clientId', 'clientSecret', 'redirectUri', 'frontendCallbackUrl'] as $name) {
            if (!(new \ReflectionProperty($this, $name))->isInitialized($this) || trim($this->$name)==='') {
                throw new \Exception("OidcConfiguration: setting '$name' is missing.");
            }
        }
        if (!in_array('openid', preg_split('/\s+/', trim($this->scopes)), true)) {
            throw new \Exception("OidcConfiguration: 'scopes' must contain 'openid'.");
        }
        foreach (['issuer', 'redirectUri', 'frontendCallbackUrl'] as $name) {
            $scheme = parse_url($this->$name, PHP_URL_SCHEME);
            if ($scheme!=='https' && $scheme!=='http') throw new \Exception("OidcConfiguration: '$name' must be an absolute URL.");
        }
    }
}
