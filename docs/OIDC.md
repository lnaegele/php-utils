# Login via OpenID Connect

Besides local users (email + password, `AuthApplicationService`), users can log in via one OpenID Connect provider.
Supported is the **authorization code flow** for a confidential client: the code is exchanged at the token endpoint
via the back channel, authenticated with the client secret (`client_secret_post`). PKCE (S256) is used additionally
if the provider announces it in its discovery document (`code_challenge_methods_supported`).

A user is either local (`oidcSubject` is null, has a password) or linked to an OpenID Connect identity
(`oidcIssuer` + `oidcSubject`, no password). Linked users cannot log in with a password, reset a password or change
their email address locally. Users are linked only via issuer and subject, never via the email address:

- first login of an identity: a new user is created (`OidcUserProvisionerInterface::createUser`),
  unless another user already has the email address — then the login is refused
- every further login: the user is updated from the claims (`OidcUserProvisionerInterface::updateUser`),
  e.g. name, email address and rights (e.g. from the `groups` claim)

After the login at the provider, the application issues its usual session token (`TokenRepositoryInterface`),
so `TokenBasedBearerAuthMiddleware`, `UserSession` and all protected routes work unchanged.

## Flow

1. Frontend navigates the browser to `GET /api/Auth/Oidc/Login?returnUrl=/some/page` (`returnUrl` must be relative)
2. The backend redirects to the provider; the user logs in there
3. The provider redirects to `GET /api/Auth/Oidc/Callback` (= `redirectUri`); the backend exchanges the code,
   validates the id token and determines the user
4. The backend redirects to `frontendCallbackUrl?code=...&returnUrl=...` with a one-time login code
   (valid for 60 seconds), or to `frontendCallbackUrl?error=...&error_description=...` (message for the user)
5. The frontend calls `POST /api/Auth/Oidc/CompleteLogin {"code": "..."}` and receives the session token,
   exactly like `POST /api/Auth/Login`

## Integration into an application

**Appsettings**

```json
"OidcConfiguration": {
    "issuer": "https://account.example.com/oauth2/",
    "clientId": "...",
    "clientSecret": "...",
    "redirectUri": "https://www.example.com/api/Auth/Oidc/Callback",
    "frontendCallbackUrl": "https://www.example.com/login/oidc",
    "scopes": "openid profile email groups",
    "cacheDirectory": "../../cache/oidc"
}
```

Optional: `useUserinfoEndpoint` (default `false`), `httpTimeout` (10), `cacheDirectory` (null = no cache,
relative to the appsettings directory), `cacheTtl` (3600).

**User class** — the `UserTrait` already contains `oidcIssuer` and `oidcSubject` (do not declare them again):

```php
$user = new User(...);
$user->setOidcIdentity($values['oidcIssuer'], $values['oidcSubject']);
```

**Database** — add to the users table:

```sql
ALTER TABLE `users`
    ADD COLUMN `oidcIssuer` VARCHAR(255) NULL DEFAULT NULL,
    ADD COLUMN `oidcSubject` VARCHAR(255) NULL DEFAULT NULL COLLATE 'utf8mb4_bin',
    ADD UNIQUE INDEX `oidcIdentity` (`oidcIssuer`, `oidcSubject`);
```

and register `Jolutions\PhpUtils\Authentication\Persistence\Migrations\Migration_20261205_CreateOidcLoginTables`.

**User repository** implements `OidcUserRepositoryInterface` (instead of `UserRepositoryInterface`):

```php
public function getUserByOidcSubjectOrNull(string $oidcIssuer, string $oidcSubject): ?UserInterface {
    return $this->getSingleOrNull(['oidcIssuer=:issuer', 'oidcSubject=:subject'], ['issuer' => $oidcIssuer, 'subject' => $oidcSubject]);
}
```

**Provisioner** implements `OidcUserProvisionerInterface` (create/update the user, map claims to rights).
It may throw a `UserFriendlyException` to refuse the login (e.g. if a required group is missing).

**Dependency injection and routes**

```php
$container->set(UserRepositoryInterface::class, $container->get(UserRepository::class));
$container->set(OidcUserRepositoryInterface::class, $container->get(UserRepository::class));
$container->set(OidcUserProvisionerInterface::class, $container->get(AppOidcUserProvisioner::class));
$container->set(OidcLoginRequestRepositoryInterface::class, $container->get(PdoOidcLoginRequestRepository::class));

$app->get('/Auth/Oidc/Login', OidcApplicationService::class . ':login');       // plain Slim routes: they redirect
$app->get('/Auth/Oidc/Callback', OidcApplicationService::class . ':callback'); // and accept any provider parameters
$app->post('/Auth/Oidc/CompleteLogin', [OidcApplicationService::class, 'completeLogin']);
```

## Security

- `state` (one-time, 10 minutes), `nonce` and the one-time login code (stored hashed, 60 seconds) prevent replay and CSRF
- the id token must be signed with RS256 by a key of the provider's JWKS (keys are reloaded once on an unknown `kid`);
  `iss`, `aud`/`azp`, `exp`, `iat` (60 seconds leeway) and `nonce` are checked
- the session token never appears in a URL; only the short-lived one-time login code does
- `returnUrl` must be a relative URL of the same site (no open redirect)
