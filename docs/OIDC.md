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

1. Frontend calls `POST /api/Auth/Oidc/Start {"returnUrl": "/some/page"}` and receives `authorizationUrl` and `state`
   (`returnUrl` must be relative, it is stored with the login request in the backend)
2. Frontend stores the `state` in the browser (e.g. `sessionStorage`) and redirects the browser to `authorizationUrl`
3. The provider redirects to the frontend page `redirectUri` with `code` and `state` (or `error`)
4. The frontend checks that `state` equals the stored one and removes it. **This check is mandatory**: it binds the
   login to the browser that started it, so nobody can complete a login started by someone else in another
   browser (login CSRF)
5. Frontend calls `POST /api/Auth/Oidc/Complete {"code": "...", "state": "..."}`; the backend checks the state
   (one-time, 10 minutes), exchanges the code, validates the id token, determines the user and returns
   `{"token": "...", "returnUrl": "/some/page"}`. Errors are returned as usual (`{"error": "..."}`, message for the user)

## Integration into an application

**Appsettings**

```json
"OidcConfiguration": {
    "issuer": "https://account.example.com/oauth2/",
    "clientId": "...",
    "clientSecret": "...",
    "redirectUri": "https://www.example.com/login",
    "scopes": "openid profile email groups"
}
```

`redirectUri` is the frontend page of step 3, registered at the provider. It may be the login page itself, which
completes the login when it is called with `state` (or `error`). Optional: `useUserinfoEndpoint` (default `false`),
`httpTimeout` (10) and `cacheTtl` (3600). The application may add own settings to the entry (e.g. `"adminGroups"`)
and read them with an own class named `OidcConfiguration`: `AppsettingsManager::getConfiguration()` only takes the
fields a class declares.

The discovery document and the signing keys are cached in the subdirectory `oidc` of the general appsetting
`cachePath` (without `cachePath` they are fetched for every login). A relative `cachePath` is relative to the
directory given to the `AppsettingsManager` (e.g. `BackEnd/`, so `"cachePath": "../cache/"` means `cache/oidc`
next to it).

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

and register `Migration_20261205_CreateOidcLoginTables` and `Migration_20261207_DropOidcLoginCodes`
(namespace `Jolutions\PhpUtils\Authentication\Persistence\Migrations`), in this order.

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

$app->post('/Auth/Oidc/Start', [OidcApplicationService::class, 'start']);
$app->post('/Auth/Oidc/Complete', [OidcApplicationService::class, 'complete']);
```

## Security

- `state` (one-time, 10 minutes, bound to the browser by the frontend's check) prevents login CSRF and replay,
  `nonce` prevents the injection of foreign id tokens
- the id token must be signed with RS256 by a key of the provider's JWKS (keys are reloaded once on an unknown `kid`);
  `iss`, `aud`/`azp`, `exp`, `iat` (60 seconds leeway) and `nonce` are checked
- the authorization code is useless without the client secret (and the PKCE verifier), both only known to the backend;
  the frontend should remove it from the browser history right away
- the session token never appears in a URL
- `returnUrl` must be a relative URL of the same site (no open redirect)

## Changes in 3.0

Version 2.1 redirected from the provider to the backend and from there with a one-time login code to the frontend.
Since 3.0 the provider redirects directly to the frontend: the routes `Auth/Oidc/Login`, `Auth/Oidc/Callback` and
`Auth/Oidc/CompleteLogin` are replaced by `Auth/Oidc/Start` and `Auth/Oidc/Complete`, the setting
`frontendCallbackUrl` is removed and `redirectUri` points to the frontend.
