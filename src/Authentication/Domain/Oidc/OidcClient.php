<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Jolutions\PhpUtils\Appsettings\AppsettingsManager;

/**
 * Relying party side of the OpenID Connect authorization code flow (confidential client):
 * discovery, authorization request, token request via the back channel and validation of the id token.
 */
class OidcClient
{
    /** Signing algorithms accepted for id tokens (never "none" or symmetric algorithms) */
    private const ALLOWED_ALGORITHMS = ['RS256'];
    /** Seconds of tolerated clock difference to the provider */
    private const LEEWAY = 60;
    /** General appsetting of the cache directory; the discovery document and the signing keys are cached in its subdirectory "oidc" */
    private const APPSETTINGS_CACHE_PATH = 'cachePath';

    private OidcConfiguration $configuration;
    private OidcHttpClient $httpClient;
    private ?string $cacheDirectory;
    /** @var ?array<string, mixed> */
    private ?array $metadata = null;
    /** @var ?array<string, Key> */
    private ?array $keys = null;

    public function __construct(
        AppsettingsManager $appsettingsManager,
    ) {
        $this->configuration = OidcConfiguration::fromAppsettings($appsettingsManager);
        $this->httpClient = new OidcHttpClient($this->configuration->httpTimeout);
        $this->cacheDirectory = self::determineCacheDirectory($appsettingsManager);
    }

    public function getConfiguration(): OidcConfiguration
    {
        return $this->configuration;
    }

    /**
     * PKCE is only used if the provider announces S256 in its discovery document
     * (the code_challenge_method parameter must not be sent to providers that do not support it).
     */
    public function isPkceSupported(): bool
    {
        $methods = $this->getMetadata()['code_challenge_methods_supported'] ?? [];
        return is_array($methods) && in_array('S256', $methods, true);
    }

    /**
     * @param ?string $codeVerifier PKCE code verifier, null if PKCE is not used
     * @throws OidcException
     */
    public function createAuthorizationUrl(string $state, string $nonce, ?string $codeVerifier): string
    {
        $params = [
            'response_type' => 'code',
            'client_id' => $this->configuration->clientId,
            'redirect_uri' => $this->configuration->redirectUri,
            'scope' => trim(preg_replace('/\s+/', ' ', $this->configuration->scopes)),
            'state' => $state,
            'nonce' => $nonce,
        ];
        if ($codeVerifier!==null) {
            $params['code_challenge'] = self::createCodeChallenge($codeVerifier);
            $params['code_challenge_method'] = 'S256';
        }
        $endpoint = $this->getMetadata()['authorization_endpoint'];
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the authorization code at the token endpoint (back channel, authenticated with the client secret)
     * and validates the returned id token.
     * @throws OidcException
     */
    public function exchangeCodeForIdentity(string $code, string $nonce, ?string $codeVerifier): OidcIdentity
    {
        $fields = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->configuration->redirectUri,
            'client_id' => $this->configuration->clientId,
            'client_secret' => $this->configuration->clientSecret,
        ];
        if ($codeVerifier!==null) $fields['code_verifier'] = $codeVerifier;
        $tokenResponse = $this->httpClient->postFormJson($this->getMetadata()['token_endpoint'], $fields);

        $idToken = $tokenResponse['id_token'] ?? null;
        if (!is_string($idToken) || $idToken==='') throw new OidcException('The token response contains no id_token.');
        $claims = $this->validateIdToken($idToken, $nonce);

        if ($this->configuration->useUserinfoEndpoint) {
            $accessToken = $tokenResponse['access_token'] ?? null;
            if (!is_string($accessToken) || $accessToken==='') throw new OidcException('The token response contains no access_token for the userinfo endpoint.');
            $claims = $this->mergeUserinfoClaims($claims, $accessToken);
        }

        return new OidcIdentity($claims['iss'], $claims['sub'], $claims);
    }

    public static function createRandomToken(int $bytes = 32): string
    {
        return self::base64UrlEncode(random_bytes($bytes));
    }

    public static function createCodeChallenge(string $codeVerifier): string
    {
        return self::base64UrlEncode(hash('sha256', $codeVerifier, true));
    }

    /**
     * @return array<string, mixed> claims of the id token
     * @throws OidcException
     */
    private function validateIdToken(string $idToken, string $expectedNonce): array
    {
        // the algorithm is checked before the signature, so only asymmetric algorithms can ever be used
        $parts = explode('.', $idToken);
        if (count($parts)!==3) throw new OidcException('The id token is not a signed JWT.');
        $header = json_decode((string)JWT::urlsafeB64Decode($parts[0]), true);
        $algorithm = is_array($header) ? ($header['alg'] ?? null) : null;
        if (!in_array($algorithm, self::ALLOWED_ALGORITHMS, true)) throw new OidcException("The id token is signed with the unsupported algorithm '" . (is_string($algorithm) ? $algorithm : '') . "'.");

        try {
            $payload = $this->decodeIdToken($idToken, $header, false);
        } catch (OidcException $e) {
            throw $e;
        } catch (\UnexpectedValueException $e) {
            // unknown key id: the provider may have rotated its keys, so reload them once
            if (!str_contains($e->getMessage(), '"kid"')) throw new OidcException('The id token is invalid: ' . $e->getMessage(), 0, $e);
            try {
                $payload = $this->decodeIdToken($idToken, $header, true);
            } catch (OidcException $e2) {
                throw $e2;
            } catch (\Exception $e2) {
                throw new OidcException('The id token is invalid: ' . $e2->getMessage(), 0, $e2);
            }
        } catch (\Exception $e) {
            throw new OidcException('The id token is invalid: ' . $e->getMessage(), 0, $e);
        }

        $claims = json_decode((string)json_encode($payload), true);
        if (!is_array($claims)) throw new OidcException('The id token contains no claims.');

        if (($claims['iss'] ?? null) !== $this->configuration->issuer) throw new OidcException("The id token has an unexpected issuer '" . self::claimToString($claims['iss'] ?? null) . "'.");
        if (!is_string($claims['sub'] ?? null) || $claims['sub']==='') throw new OidcException('The id token has no subject.');
        if (!isset($claims['exp']) || !isset($claims['iat'])) throw new OidcException('The id token has no exp or iat claim.');

        $audiences = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        if (!in_array($this->configuration->clientId, $audiences, true)) throw new OidcException('The id token is not issued for this client (aud).');
        if (count($audiences)>1 && ($claims['azp'] ?? null) !== $this->configuration->clientId) throw new OidcException('The id token is not issued for this client (azp).');

        if (!is_string($claims['nonce'] ?? null) || !hash_equals($expectedNonce, $claims['nonce'])) throw new OidcException('The nonce of the id token does not match.');

        return $claims;
    }

    /**
     * @param array<string, mixed> $header
     */
    private function decodeIdToken(string $idToken, array $header, bool $reloadKeys): \stdClass
    {
        $keys = $this->getKeys($reloadKeys);
        // a token without key id can only be verified if the provider has exactly one key
        $keyOrKeys = !isset($header['kid']) && count($keys)===1 ? reset($keys) : $keys;

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;
        try {
            return JWT::decode($idToken, $keyOrKeys);
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    /**
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     * @throws OidcException
     */
    private function mergeUserinfoClaims(array $claims, string $accessToken): array
    {
        $endpoint = $this->getMetadata()['userinfo_endpoint'] ?? null;
        if (!is_string($endpoint) || $endpoint==='') throw new OidcException('The provider has no userinfo endpoint.');
        $userinfo = $this->httpClient->getJson($endpoint, ['Authorization' => 'Bearer ' . $accessToken]);
        if (($userinfo['sub'] ?? null) !== $claims['sub']) throw new OidcException('The subject of the userinfo response does not match the id token.');

        // claims of the id token that secure the login must not be overwritten
        foreach (['iss', 'sub', 'aud', 'azp', 'exp', 'iat', 'nbf', 'nonce', 'auth_time'] as $protectedClaim) unset($userinfo[$protectedClaim]);
        return array_merge($claims, $userinfo);
    }

    /**
     * @return array<string, mixed>
     * @throws OidcException
     */
    private function getMetadata(): array
    {
        if ($this->metadata!==null) return $this->metadata;

        $metadata = $this->readCache('metadata');
        if ($metadata===null) {
            $url = rtrim($this->configuration->issuer, '/') . '/.well-known/openid-configuration';
            $metadata = $this->httpClient->getJson($url);
            if (($metadata['issuer'] ?? null) !== $this->configuration->issuer) {
                throw new OidcException("The discovery document states the issuer '" . self::claimToString($metadata['issuer'] ?? null) . "' instead of the configured one.");
            }
            foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $name) {
                if (!is_string($metadata[$name] ?? null) || $metadata[$name]==='') throw new OidcException("The discovery document contains no '$name'.");
            }
            $this->writeCache('metadata', $metadata);
        }
        return $this->metadata = $metadata;
    }

    /**
     * @return array<string, Key>
     * @throws OidcException
     */
    private function getKeys(bool $reload): array
    {
        if ($this->keys!==null && !$reload) return $this->keys;

        $jwks = $reload ? null : $this->readCache('jwks');
        if ($jwks===null) {
            $jwks = $this->httpClient->getJson($this->getMetadata()['jwks_uri']);
            $this->writeCache('jwks', $jwks);
        }
        // only keys for signatures with an allowed algorithm are used
        $jwks['keys'] = array_values(array_filter($jwks['keys'] ?? [], function ($key) {
            return is_array($key) && ($key['use'] ?? 'sig')==='sig' && in_array($key['alg'] ?? 'RS256', self::ALLOWED_ALGORITHMS, true) && ($key['kty'] ?? null)==='RSA';
        }));
        if (count($jwks['keys'])===0) throw new OidcException('The provider offers no usable signing key.');
        try {
            return $this->keys = JWK::parseKeySet($jwks, 'RS256');
        } catch (\Exception $e) {
            throw new OidcException('The signing keys of the provider are invalid: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return ?array<string, mixed>
     */
    private function readCache(string $name): ?array
    {
        if ($this->cacheDirectory===null) return null;
        $file = $this->getCacheFile($name);
        if (!is_file($file) || filemtime($file) < time() - $this->configuration->cacheTtl) return null;
        $content = @file_get_contents($file);
        $data = $content===false ? null : json_decode($content, true);
        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeCache(string $name, array $data): void
    {
        if ($this->cacheDirectory===null) return;
        if (!is_dir($this->cacheDirectory)) @mkdir($this->cacheDirectory, 0777, true);
        $file = $this->getCacheFile($name);
        $tempFile = $file . '.' . uniqid() . '.tmp';
        if (@file_put_contents($tempFile, json_encode($data))===false || !@rename($tempFile, $file)) @unlink($tempFile);
    }

    private function getCacheFile(string $name): string
    {
        // one file per issuer, so changing the provider never uses stale data
        return $this->cacheDirectory . DIRECTORY_SEPARATOR . 'oidc-' . $name . '-' . substr(hash('sha256', $this->configuration->issuer), 0, 16) . '.json';
    }

    /**
     * The subdirectory "oidc" of the general appsetting "cachePath" (relative to the appsettings directory or absolute),
     * null if "cachePath" is not set (no cache).
     */
    private static function determineCacheDirectory(AppsettingsManager $appsettingsManager): ?string
    {
        if (!$appsettingsManager->has(self::APPSETTINGS_CACHE_PATH)) return null;
        $cachePath = $appsettingsManager->get(self::APPSETTINGS_CACHE_PATH);
        if (!is_string($cachePath) || trim($cachePath)==='') return null;

        $directory = rtrim($cachePath, '/\\') . DIRECTORY_SEPARATOR . 'oidc';
        $isAbsolute = str_starts_with($directory, '/') || str_starts_with($directory, '\\') || preg_match('/^[A-Za-z]:[\/\\\\]/', $directory) === 1;
        return $isAbsolute ? $directory : rtrim($appsettingsManager->getAppSettingsDirectory(), '/\\') . DIRECTORY_SEPARATOR . $directory;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function claimToString(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : (string)json_encode($value);
    }
}
