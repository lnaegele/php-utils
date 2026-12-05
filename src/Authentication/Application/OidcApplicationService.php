<?php
declare(strict_types=1);
namespace Jolutions\PhpUtils\Authentication\Application;

use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcClient;
use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcException;
use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcLoginRequest;
use Jolutions\PhpUtils\Authentication\Domain\Oidc\OidcUserService;
use Jolutions\PhpUtils\Authentication\Persistence\OidcLoginRequestRepositoryInterface;
use Jolutions\PhpUtils\Authentication\Persistence\TokenRepositoryInterface;
use Jolutions\PhpUtils\UserFriendlyError\Application\UserFriendlyException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Login via OpenID Connect (authorization code flow, the tokens are fetched via the back channel):
 * 1. GET  Auth/Oidc/Login?returnUrl=/path  redirects the browser to the provider
 * 2. GET  Auth/Oidc/Callback               provider redirects back; the code is exchanged, the user determined,
 *                                          and the browser is redirected to the frontend with a one-time login code
 * 3. POST Auth/Oidc/CompleteLogin {code}   the frontend exchanges the login code for the usual session token
 *
 * Register login and callback as plain Slim routes (they redirect and must accept any parameters of the provider):
 *   $app->get('/Auth/Oidc/Login', OidcApplicationService::class . ':login');
 *   $app->get('/Auth/Oidc/Callback', OidcApplicationService::class . ':callback');
 *   $app->post('/Auth/Oidc/CompleteLogin', [OidcApplicationService::class, 'completeLogin']);
 */
class OidcApplicationService
{
    /** Seconds the user has to log in at the provider */
    private const LOGIN_REQUEST_TTL = 600;
    /** Seconds the frontend has to exchange the login code */
    private const LOGIN_CODE_TTL = 60;
    private const GENERIC_ERROR = 'Die Anmeldung über den externen Anmeldedienst ist fehlgeschlagen. Bitte versuchen Sie es erneut.';

    public function __construct(
        private OidcClient $oidcClient,
        private OidcUserService $oidcUserService,
        private OidcLoginRequestRepositoryInterface $loginRequestRepository,
        private TokenRepositoryInterface $tokenRepository,
        private LoggerInterface $logger,
    ) {}

    /**
     * Slim route handler: starts the login and redirects the browser to the provider.
     * Optional query parameter "returnUrl": relative URL of the frontend to return to afterwards.
     */
    public function login(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        try {
            $this->loginRequestRepository->deleteExpired();

            $returnUrl = self::sanitizeReturnUrl($request->getQueryParams()['returnUrl'] ?? null);
            $codeVerifier = $this->oidcClient->isPkceSupported() ? OidcClient::createRandomToken(48) : null;
            $loginRequest = new OidcLoginRequest(
                OidcClient::createRandomToken(),
                OidcClient::createRandomToken(),
                $codeVerifier,
                $returnUrl,
                (new \DateTime())->modify('+' . self::LOGIN_REQUEST_TTL . ' seconds'),
            );
            $this->loginRequestRepository->insertLoginRequest($loginRequest);

            return self::redirect($response, $this->oidcClient->createAuthorizationUrl($loginRequest->state, $loginRequest->nonce, $loginRequest->codeVerifier));
        } catch (\Throwable $e) {
            $this->logger->error('OIDC login could not be started: ' . $e->getMessage());
            return $this->redirectToFrontendWithError($response, 'server_error', self::GENERIC_ERROR);
        }
    }

    /**
     * Slim route handler: redirect target of the provider (redirectUri). Exchanges the code via the back channel,
     * determines the user and redirects the browser to the frontend with a one-time login code.
     */
    public function callback(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $query = $request->getQueryParams();
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $loginRequest = null;
        try {
            // the state is taken in any case, so it can never be used again
            $loginRequest = $state==='' ? null : $this->loginRequestRepository->takeLoginRequest($state);
            if ($loginRequest===null) {
                return $this->redirectToFrontendWithError($response, 'invalid_request', 'Die Anmeldung ist abgelaufen oder ungültig. Bitte versuchen Sie es erneut.');
            }

            $error = $query['error'] ?? null;
            if ($error!==null) {
                $this->logger->warning('OIDC login was refused by the provider: ' . self::toLogString($error) . ' ' . self::toLogString($query['error_description'] ?? ''));
                $message = $error==='access_denied' ? 'Die Anmeldung wurde abgebrochen oder ist für diese Anwendung nicht erlaubt.' : self::GENERIC_ERROR;
                return $this->redirectToFrontendWithError($response, 'access_denied', $message, $loginRequest->returnUrl);
            }

            $code = $query['code'] ?? null;
            if (!is_string($code) || $code==='') {
                return $this->redirectToFrontendWithError($response, 'invalid_request', self::GENERIC_ERROR, $loginRequest->returnUrl);
            }

            $identity = $this->oidcClient->exchangeCodeForIdentity($code, $loginRequest->nonce, $loginRequest->codeVerifier);
            $user = $this->oidcUserService->getOrCreateUser($identity);

            $loginCode = OidcClient::createRandomToken();
            $this->loginRequestRepository->insertLoginCode(hash('sha256', $loginCode), $user->getId(), (new \DateTime())->modify('+' . self::LOGIN_CODE_TTL . ' seconds'));

            return self::redirect($response, self::appendQuery($this->oidcClient->getConfiguration()->frontendCallbackUrl, array_filter([
                'code' => $loginCode,
                'returnUrl' => $loginRequest->returnUrl,
            ], fn ($value) => $value!==null)));
        } catch (UserFriendlyException $e) {
            $this->logger->warning('OIDC login refused: ' . $e->getMessage());
            return $this->redirectToFrontendWithError($response, 'access_denied', $e->getMessage(), $loginRequest?->returnUrl);
        } catch (OidcException $e) {
            $this->logger->error('OIDC login failed: ' . $e->getMessage());
            return $this->redirectToFrontendWithError($response, 'server_error', self::GENERIC_ERROR, $loginRequest?->returnUrl);
        } catch (\Throwable $e) {
            $this->logger->error('OIDC login failed unexpectedly: ' . $e->getMessage(), ['exception' => $e]);
            return $this->redirectToFrontendWithError($response, 'server_error', self::GENERIC_ERROR, $loginRequest?->returnUrl);
        }
    }

    /**
     * Exchanges the one-time login code (see callback) for a session token, like AuthApplicationService::login().
     */
    public function completeLogin(string $code): string
    {
        $userId = $this->loginRequestRepository->takeLoginCode(hash('sha256', $code));
        if ($userId===null) throw new UserFriendlyException('Der Anmeldecode ist ungültig oder abgelaufen. Bitte melden Sie sich erneut an.', 401);
        return $this->tokenRepository->createToken($userId);
    }

    private function redirectToFrontendWithError(ResponseInterface $response, string $error, string $description, ?string $returnUrl = null): ResponseInterface
    {
        $params = ['error' => $error, 'error_description' => $description];
        if ($returnUrl!==null) $params['returnUrl'] = $returnUrl;
        try {
            $frontendCallbackUrl = $this->oidcClient->getConfiguration()->frontendCallbackUrl;
        } catch (\Throwable $e) {
            $response->getBody()->write($description);
            return $response->withStatus(500)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        return self::redirect($response, self::appendQuery($frontendCallbackUrl, $params));
    }

    private static function redirect(ResponseInterface $response, string $url): ResponseInterface
    {
        return $response
            ->withStatus(302)
            ->withHeader('Location', $url)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * @param array<string, string> $params
     */
    private static function appendQuery(string $url, array $params): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Only relative URLs of the same site are allowed (no open redirect via "//host", "/\host" or "https://host").
     */
    private static function sanitizeReturnUrl(mixed $returnUrl): ?string
    {
        if (!is_string($returnUrl) || $returnUrl==='' || strlen($returnUrl)>500) return null;
        if (!str_starts_with($returnUrl, '/') || str_starts_with($returnUrl, '//') || str_starts_with($returnUrl, '/\\')) return null;
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $returnUrl)===1) return null;
        return $returnUrl;
    }

    private static function toLogString(mixed $value): string
    {
        return mb_substr(is_scalar($value) ? (string)$value : (string)json_encode($value), 0, 300);
    }
}
