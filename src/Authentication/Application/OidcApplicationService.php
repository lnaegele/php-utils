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
use Psr\Log\LoggerInterface;

/**
 * Login via OpenID Connect (authorization code flow, the tokens are fetched via the back channel):
 * 1. POST Auth/Oidc/Start {returnUrl}      returns the provider's login URL and the state; the frontend stores the state
 *                                          (e.g. in sessionStorage) and redirects the browser to the provider
 * 2. provider redirects to the frontend (redirectUri) with code and state; the frontend checks that the state is
 *    the one it stored — this binds the login to the browser that started it (protection against login CSRF)
 * 3. POST Auth/Oidc/Complete {code, state}  checks the state, exchanges the code, determines the user and returns
 *                                          the usual session token and the returnUrl given at start
 *
 *   $app->post('/Auth/Oidc/Start', [OidcApplicationService::class, 'start']);
 *   $app->post('/Auth/Oidc/Complete', [OidcApplicationService::class, 'complete']);
 */
class OidcApplicationService
{
    /** Seconds the user has to log in at the provider */
    private const LOGIN_REQUEST_TTL = 600;
    private const GENERIC_ERROR = 'Die Anmeldung über den externen Anmeldedienst ist fehlgeschlagen. Bitte versuchen Sie es erneut.';

    public function __construct(
        private OidcClient $oidcClient,
        private OidcUserService $oidcUserService,
        private OidcLoginRequestRepositoryInterface $loginRequestRepository,
        private TokenRepositoryInterface $tokenRepository,
        private LoggerInterface $logger,
    ) {}

    /**
     * Starts a login at the provider.
     * @param ?string $returnUrl relative URL of the frontend to return to after the login (other values are ignored)
     */
    public function start(?string $returnUrl): OidcLoginStartDto
    {
        try {
            $this->loginRequestRepository->deleteExpired();

            $codeVerifier = $this->oidcClient->isPkceSupported() ? OidcClient::createRandomToken(48) : null;
            $loginRequest = new OidcLoginRequest(
                OidcClient::createRandomToken(),
                OidcClient::createRandomToken(),
                $codeVerifier,
                self::sanitizeReturnUrl($returnUrl),
                (new \DateTime())->modify('+' . self::LOGIN_REQUEST_TTL . ' seconds'),
            );
            $this->loginRequestRepository->insertLoginRequest($loginRequest);

            $authorizationUrl = $this->oidcClient->createAuthorizationUrl($loginRequest->state, $loginRequest->nonce, $loginRequest->codeVerifier);
            return new OidcLoginStartDto($authorizationUrl, $loginRequest->state);
        } catch (\Throwable $e) {
            $this->logger->error('OIDC login could not be started: ' . $e->getMessage());
            throw new UserFriendlyException(self::GENERIC_ERROR, 503);
        }
    }

    /**
     * Completes the login with the code and state of the provider's redirect.
     * The frontend must have checked before that the state is the one it received from start() in this browser.
     */
    public function complete(string $code, string $state): OidcLoginResultDto
    {
        // the state is taken in any case, so it can never be used again
        $loginRequest = $state==='' ? null : $this->loginRequestRepository->takeLoginRequest($state);
        if ($loginRequest===null) throw new UserFriendlyException('Die Anmeldung ist abgelaufen oder ungültig. Bitte versuchen Sie es erneut.', 400);
        if ($code==='') throw new UserFriendlyException(self::GENERIC_ERROR, 400);

        try {
            $identity = $this->oidcClient->exchangeCodeForIdentity($code, $loginRequest->nonce, $loginRequest->codeVerifier);
            $user = $this->oidcUserService->getOrCreateUser($identity);
        } catch (UserFriendlyException $e) {
            $this->logger->warning('OIDC login refused: ' . $e->getMessage());
            throw $e;
        } catch (OidcException $e) {
            $this->logger->error('OIDC login failed: ' . $e->getMessage());
            throw new UserFriendlyException(self::GENERIC_ERROR, 502);
        } catch (\Throwable $e) {
            $this->logger->error('OIDC login failed unexpectedly: ' . $e->getMessage(), ['exception' => $e]);
            throw new UserFriendlyException(self::GENERIC_ERROR, 500);
        }

        return new OidcLoginResultDto($this->tokenRepository->createToken($user->getId()), $loginRequest->returnUrl);
    }

    /**
     * Only relative URLs of the same site are allowed (no open redirect via "//host", "/\host" or "https://host").
     */
    private static function sanitizeReturnUrl(?string $returnUrl): ?string
    {
        if ($returnUrl===null || $returnUrl==='' || strlen($returnUrl)>500) return null;
        if (!str_starts_with($returnUrl, '/') || str_starts_with($returnUrl, '//') || str_starts_with($returnUrl, '/\\')) return null;
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $returnUrl)===1) return null;
        return $returnUrl;
    }
}
