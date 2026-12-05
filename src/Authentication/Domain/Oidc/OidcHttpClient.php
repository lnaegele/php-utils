<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Domain\Oidc;

/**
 * Minimal HTTP client (cURL) for the requests to the OpenID Connect provider.
 * TLS certificates are always verified, redirects are not followed.
 */
class OidcHttpClient
{
    public function __construct(
        private int $timeout = 10,
    ) {}

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed> decoded JSON object
     * @throws OidcException
     */
    public function getJson(string $url, array $headers = []): array
    {
        return $this->request('GET', $url, null, $headers);
    }

    /**
     * Sends the fields as application/x-www-form-urlencoded body (as required for the token endpoint).
     * @param array<string, string> $fields
     * @return array<string, mixed> decoded JSON object
     * @throws OidcException
     */
    public function postFormJson(string $url, array $fields): array
    {
        return $this->request('POST', $url, http_build_query($fields, '', '&', PHP_QUERY_RFC1738), ['Content-Type' => 'application/x-www-form-urlencoded']);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     * @throws OidcException
     */
    private function request(string $method, string $url, ?string $body, array $headers): array
    {
        if (!function_exists('curl_init')) throw new OidcException('The PHP extension curl is required for the OpenID Connect login.');

        $headerLines = ['Accept: application/json', 'User-Agent: php-utils-oidc-client'];
        foreach ($headers as $name => $value) $headerLines[] = "$name: $value";

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body!==null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);

        $responseBody = curl_exec($curl);
        $error = curl_error($curl);
        $statusCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($responseBody===false) throw new OidcException("Request $method $url failed: $error");

        $json = json_decode((string)$responseBody, true);
        if ($statusCode<200 || $statusCode>=300) {
            $details = is_array($json) && isset($json['error'])
                ? $json['error'] . (isset($json['error_description']) ? ' (' . $json['error_description'] . ')' : '')
                : mb_substr((string)$responseBody, 0, 300);
            throw new OidcException("Request $method $url returned HTTP $statusCode: $details");
        }
        if (!is_array($json)) throw new OidcException("Request $method $url did not return a JSON object.");
        return $json;
    }
}
