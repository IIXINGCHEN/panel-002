<?php

namespace App\Sso;

use App\Sso\Models\WorkspaceSsoConnection;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use stdClass;
use Throwable;

final class OidcClient
{
    public const array ALGORITHMS = ['RS256', 'RS384', 'RS512', 'PS256', 'ES256', 'ES384'];

    private const int CACHE_SECONDS = 86400;

    /** OAuth's token endpoint error codes (RFC 6749, 5.2): the only part of a refusal that's shown. */
    private const array TOKEN_ERRORS = ['invalid_request', 'invalid_client', 'invalid_grant', 'unauthorized_client', 'unsupported_grant_type', 'invalid_scope'];

    private const int KEY_REFRESH_SECONDS = 60;

    private const int LOGOUT_TOKEN_MAX_AGE = 600;

    public const string BACKCHANNEL_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    /** @return array<string, mixed> */
    public function discovery(WorkspaceSsoConnection $connection, bool $refresh = false): array
    {
        $cached = $connection->discovery;
        if (! $refresh && is_array($cached) && $connection->discovery_fetched_at?->gt(now()->subSeconds(self::CACHE_SECONDS))) {
            return $cached;
        }

        $document = $this->fetchDiscovery((string) $connection->issuer);
        $connection->forceFill(['discovery' => $document, 'discovery_fetched_at' => now()]);
        if ($connection->exists) {
            $connection->save();
        }

        return $document;
    }

    /** @return array<string, mixed> */
    public function fetchDiscovery(string $issuer): array
    {
        $url = rtrim($issuer, '/').'/.well-known/openid-configuration';
        $document = $this->getJson($url, 'We couldn’t read the provider’s OpenID configuration at :url.');

        if (! is_string($document['issuer'] ?? null) || rtrim($document['issuer'], '/') !== rtrim($issuer, '/')) {
            throw new SsoException(
                'The provider says its issuer is something else. Check the issuer URL.',
                'Expected issuer '.$issuer.', the document says '.(is_string($document['issuer'] ?? null) ? $document['issuer'] : 'nothing').'.',
            );
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $endpoint) {
            if (! is_string($document[$endpoint] ?? null) || SsoHttp::problemWith($document[$endpoint]) !== null) {
                throw new SsoException('The provider’s OpenID configuration is missing its '.$endpoint.'.');
            }
        }

        return $document;
    }

    public function authorizationUrl(WorkspaceSsoConnection $connection, string $state, string $nonce, string $verifier, ?string $loginHint = null, ?string $redirectUri = null): string
    {
        $discovery = $this->discovery($connection);
        $endpoint = (string) $discovery['authorization_endpoint'];

        $query = http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $connection->client_id,
            'redirect_uri' => $redirectUri ?? $connection->currentRedirectUri(),
            'scope' => self::scopes($connection),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
            'login_hint' => $loginHint,
        ], fn ($value) => $value !== null && $value !== ''), '', '&', PHP_QUERY_RFC3986);

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    public function endSessionUrl(WorkspaceSsoConnection $connection, ?string $idToken, string $state): ?string
    {
        $endpoint = $connection->endSessionEndpoint();
        if ($endpoint === null || SsoHttp::problemWith($endpoint) !== null) {
            return null;
        }
        $query = http_build_query(array_filter([
            'id_token_hint' => $idToken,
            'client_id' => $connection->client_id,
            'post_logout_redirect_uri' => WorkspaceSsoConnection::postLogoutRedirectUri(),
            'state' => $state,
        ], fn ($value) => is_string($value) && $value !== ''), '', '&', PHP_QUERY_RFC3986);

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /** @return array{sid: string|null, sub: string|null} */
    public function verifyLogoutToken(WorkspaceSsoConnection $connection, string $token): array
    {
        $header = $this->header($token);
        $alg = $header['alg'] ?? null;
        if (! is_string($alg) || ! in_array($alg, self::ALGORITHMS, true)) {
            throw new SsoException('The logout token isn’t signed in a way ServerOS accepts.', 'alg '.(is_string($alg) ? $alg : 'missing').'.');
        }
        if (isset($header['typ']) && ! in_array(strtolower((string) $header['typ']), ['logout+jwt', 'jwt'], true)) {
            throw new SsoException('That isn’t a logout token.', 'typ is '.json_encode($header['typ']).'.');
        }
        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
        $jwks = $this->jwks($connection);
        if ($kid !== null && ! $this->hasKey($jwks, $kid)) {
            $jwks = $this->jwks($connection, refresh: true);
        }
        $claims = json_decode((string) json_encode($this->decode($token, $jwks, $alg, $kid)), true);
        if (! is_array($claims)) {
            throw new SsoException('The logout token couldn’t be read.');
        }

        if (($claims['iss'] ?? null) !== $connection->issuer) {
            throw new SsoException('The logout token came from a different issuer.');
        }
        $audiences = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        if (! in_array($connection->client_id, $audiences, true)) {
            throw new SsoException('The logout token was meant for a different app.');
        }
        $leeway = (int) config('sso.leeway', 60);
        $iat = $claims['iat'] ?? null;
        if (! is_numeric($iat) || (int) $iat > now()->getTimestamp() + $leeway || (int) $iat < now()->getTimestamp() - self::LOGOUT_TOKEN_MAX_AGE) {
            throw new SsoException('The logout token is too old, or from the future.');
        }
        $events = $claims['events'] ?? null;
        if (! is_array($events) || ! array_key_exists(self::BACKCHANNEL_EVENT, $events) || ! is_array($events[self::BACKCHANNEL_EVENT])) {
            throw new SsoException('The logout token doesn’t carry the logout event.');
        }
        if (array_key_exists('nonce', $claims)) {
            throw new SsoException('A logout token mustn’t have a nonce.');
        }
        $sid = is_string($claims['sid'] ?? null) && $claims['sid'] !== '' ? $claims['sid'] : null;
        $sub = is_string($claims['sub'] ?? null) && $claims['sub'] !== '' ? $claims['sub'] : null;
        if ($sid === null && $sub === null) {
            throw new SsoException('The logout token says neither sid nor sub.');
        }
        $jti = $claims['jti'] ?? null;
        if (! is_string($jti) || $jti === '') {
            throw new SsoException('The logout token has no jti.');
        }
        if (! Cache::add('sso:oidc:logout-jti:'.$connection->id.':'.hash('sha256', $jti), true, self::LOGOUT_TOKEN_MAX_AGE + $leeway)) {
            throw new SsoException('That logout token was used already.');
        }

        return ['sid' => $sid, 'sub' => $sub];
    }

    // RFC 9207: a provider that names itself in the response must name the one this sign-in was sent to.
    public function checkResponseIssuer(WorkspaceSsoConnection $connection, mixed $issuer): void
    {
        if (is_string($issuer) && $issuer !== '') {
            if ($issuer !== $connection->issuer) {
                throw new SsoException('That sign-in came back from a different identity provider. Start again.', 'iss is '.json_encode($issuer).', expected '.$connection->issuer.'.');
            }

            return;
        }
        if ($issuer !== null || ($this->discovery($connection)['authorization_response_iss_parameter_supported'] ?? false) === true) {
            throw new SsoException('That sign-in came back without saying which identity provider sent it. Start again.', 'The provider says it sends iss, and the response has none.');
        }
    }

    public function profile(WorkspaceSsoConnection $connection, string $code, string $verifier, string $nonce, ?string $redirectUri = null): SsoProfile
    {
        $claims = $this->claims($connection, $code, $verifier, $nonce, $redirectUri);

        return $this->toProfile($connection, $claims['id'], $claims['userinfo']);
    }

    /** @return array{id: array<string, mixed>, userinfo: array<string, mixed>, idToken: string} */
    public function claims(WorkspaceSsoConnection $connection, string $code, string $verifier, string $nonce, ?string $redirectUri = null): array
    {
        $discovery = $this->discovery($connection);
        $tokens = $this->exchange($connection, $discovery, $code, $verifier, $redirectUri ?? $connection->currentRedirectUri());

        $idToken = $tokens['id_token'] ?? null;
        if (! is_string($idToken) || $idToken === '') {
            throw new SsoException('The provider didn’t send an ID token. Is the openid scope on?');
        }
        $claims = $this->verify($connection, $idToken, $nonce);

        $userinfo = [];
        $email = $claims['email'] ?? null;
        $accessToken = $tokens['access_token'] ?? null;
        if ((! is_string($email) || $email === '') && is_string($accessToken) && is_string($discovery['userinfo_endpoint'] ?? null)) {
            $userinfo = $this->userinfo((string) $discovery['userinfo_endpoint'], $accessToken);
            if (($userinfo['sub'] ?? null) !== ($claims['sub'] ?? null)) {
                $userinfo = [];
            }
        }

        return ['id' => $claims, 'userinfo' => $userinfo, 'idToken' => $idToken];
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $userinfo
     */
    public function toProfile(WorkspaceSsoConnection $connection, array $claims, array $userinfo = []): SsoProfile
    {
        $all = $claims + $userinfo;
        $subject = $claims['sub'] ?? null;
        if (! is_string($subject) || $subject === '') {
            throw new SsoException('The provider didn’t say who signed in.', 'The ID token has no sub claim.');
        }

        $email = SsoProfile::normalizeEmail($all['email'] ?? null)
            ?? SsoProfile::normalizeEmail($all['preferred_username'] ?? null)
            ?? SsoProfile::normalizeEmail($all['upn'] ?? null);
        if ($email === null) {
            throw new SsoException('The provider didn’t send an email address. Add the email scope or claim.');
        }
        if (($all['email_verified'] ?? null) === false) {
            throw new SsoException('The provider says that email address isn’t verified.');
        }

        $name = $all['name'] ?? trim(((is_string($all['given_name'] ?? null) ? $all['given_name'] : '').' '.(is_string($all['family_name'] ?? null) ? $all['family_name'] : '')));

        return new SsoProfile(
            $subject,
            $email,
            is_string($name) && trim($name) !== '' ? trim($name) : null,
            SsoProfile::groupsFrom($all[$connection->group_attribute] ?? null),
        );
    }

    /** @return array<string, mixed> */
    public function verify(WorkspaceSsoConnection $connection, string $idToken, string $nonce): array
    {
        $header = $this->header($idToken);
        $alg = $header['alg'] ?? null;
        if (! is_string($alg) || ! in_array($alg, self::ALGORITHMS, true)) {
            throw new SsoException('The provider signed the sign-in in a way ServerOS doesn’t accept.', 'ID token algorithm '.(is_string($alg) ? $alg : 'missing').' isn’t allowed. Use RS256 or ES256.');
        }
        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;

        $jwks = $this->jwks($connection);
        if ($kid !== null && ! $this->hasKey($jwks, $kid)) {
            $jwks = $this->jwks($connection, refresh: true);
        }

        $payload = $this->decode($idToken, $jwks, $alg, $kid);
        $claims = json_decode((string) json_encode($payload), true);
        if (! is_array($claims)) {
            throw new SsoException('The sign-in couldn’t be read.');
        }

        if (($claims['iss'] ?? null) !== $connection->issuer) {
            throw new SsoException('The sign-in came from a different issuer.', 'iss is '.json_encode($claims['iss'] ?? null).', expected '.$connection->issuer.'.');
        }
        $audiences = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        if (! in_array($connection->client_id, $audiences, true)) {
            throw new SsoException('The sign-in was meant for a different app.', 'aud doesn’t include the client ID.');
        }
        if (count($audiences) > 1 && ($claims['azp'] ?? null) !== $connection->client_id) {
            throw new SsoException('The sign-in was meant for a different app.', 'Several audiences and azp isn’t the client ID.');
        }
        if (isset($claims['azp']) && $claims['azp'] !== $connection->client_id) {
            throw new SsoException('The sign-in was meant for a different app.', 'azp isn’t the client ID.');
        }
        if (! is_numeric($claims['exp'] ?? null) || ! is_numeric($claims['iat'] ?? null)) {
            throw new SsoException('The sign-in is missing its times.', 'The ID token needs exp and iat.');
        }
        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new SsoException('That sign-in doesn’t belong to this browser. Start again.', 'The nonce doesn’t match.');
        }

        return $claims;
    }

    /** @return array<string, mixed> */
    public function jwks(WorkspaceSsoConnection $connection, bool $refresh = false): array
    {
        $cached = $connection->jwks;
        $fetched = $connection->jwks_fetched_at;
        $fresh = is_array($cached) && $fetched?->gt(now()->subSeconds(self::CACHE_SECONDS));
        if ($fresh && (! $refresh || $fetched->gt(now()->subSeconds(self::KEY_REFRESH_SECONDS)))) {
            return $cached;
        }

        $discovery = $this->discovery($connection);
        $jwks = $this->getJson((string) $discovery['jwks_uri'], 'We couldn’t read the provider’s signing keys at :url.');
        if (! is_array($jwks['keys'] ?? null)) {
            throw new SsoException('The provider’s signing keys couldn’t be read.');
        }
        $connection->forceFill(['jwks' => $jwks, 'jwks_fetched_at' => now()]);
        if ($connection->exists) {
            $connection->save();
        }

        return $jwks;
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function scopes(WorkspaceSsoConnection $connection): string
    {
        $scopes = preg_split('/[\s,]+/', trim($connection->scopes)) ?: [];
        $scopes = array_values(array_unique(array_filter(['openid', ...$scopes])));

        return implode(' ', $scopes);
    }

    /**
     * @param  array<string, mixed>  $discovery
     * @return array<string, mixed>
     */
    private function exchange(WorkspaceSsoConnection $connection, array $discovery, string $code, string $verifier, string $redirectUri): array
    {
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ];
        try {
            $request = SsoHttp::client((string) $discovery['token_endpoint'])->asForm()->acceptJson();
        } catch (SsoException $e) {
            throw new SsoException('We couldn’t reach the provider to finish signing in. Try again?', $e->detail ?? $e->getMessage());
        }

        $methods = $discovery['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $secret = (string) $connection->client_secret;
        if ($secret === '') {
            $form['client_id'] = (string) $connection->client_id;
        } elseif (is_array($methods) && ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true)) {
            $form['client_id'] = (string) $connection->client_id;
            $form['client_secret'] = $secret;
        } else {
            $request = $request->withBasicAuth(rawurlencode((string) $connection->client_id), rawurlencode($secret));
        }

        try {
            $response = $request->post((string) $discovery['token_endpoint'], $form);
        } catch (HttpClientException $e) {
            throw new SsoException('We couldn’t reach the provider to finish signing in. Try again?', $e->getMessage());
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            // Only a standard error code: the provider's own description can repeat the client secret it was sent.
            $error = is_array($body) && in_array($body['error'] ?? null, self::TOKEN_ERRORS, true) ? $body['error'] : '';

            throw new SsoException('The provider turned down the sign-in. Check the client ID and secret.', 'Token endpoint answered '.$response->status().($error !== '' ? ': '.$error : '').'.');
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function userinfo(string $endpoint, string $accessToken): array
    {
        try {
            $response = SsoHttp::client($endpoint)->acceptJson()->withToken($accessToken)->get($endpoint);
        } catch (HttpClientException|SsoException) {
            return [];
        }
        $body = $response->successful() ? $response->json() : null;

        return is_array($body) ? $body : [];
    }

    /** @return array<string, mixed> */
    private function header(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new SsoException('The sign-in couldn’t be read.', 'The ID token isn’t a JWT.');
        }
        $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true);

        return is_array($header) ? $header : [];
    }

    /** @param  array<string, mixed>  $jwks */
    private function hasKey(array $jwks, string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $jwks */
    private function decode(string $idToken, array $jwks, string $alg, ?string $kid): stdClass
    {
        $usable = array_values(array_filter($jwks['keys'] ?? [], fn ($key) => is_array($key)
            && ($key['use'] ?? 'sig') === 'sig'
            && (! isset($key['alg']) || $key['alg'] === $alg)));

        $leeway = JWT::$leeway;
        $timestamp = JWT::$timestamp;
        JWT::$leeway = (int) config('sso.leeway', 60);
        JWT::$timestamp = now()->getTimestamp();

        try {
            if ($kid === null) {
                if (count($usable) !== 1) {
                    throw new SsoException('The sign-in couldn’t be checked.', 'The ID token has no kid and the provider has more than one key.');
                }
                $key = JWK::parseKey($usable[0], $alg);
                if (! $key instanceof Key) {
                    throw new SsoException('The sign-in couldn’t be checked.', 'The provider’s key couldn’t be read.');
                }

                return JWT::decode($idToken, $key);
            }

            $keys = JWK::parseKeySet(['keys' => $usable], $alg);
            if (! isset($keys[$kid])) {
                throw new SsoException('The sign-in was signed with a key the provider doesn’t list.', 'No key '.$kid.' in the JWKS.');
            }

            return JWT::decode($idToken, $keys);
        } catch (SsoException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new SsoException('The sign-in didn’t check out. Try again, or ask your admin to check the connection.', $e->getMessage());
        } finally {
            JWT::$leeway = $leeway;
            JWT::$timestamp = $timestamp;
        }
    }

    /** @return array<string, mixed> */
    private function getJson(string $url, string $failure): array
    {
        $failure = str_replace(':url', $url, $failure);
        try {
            $response = SsoHttp::get($url, fn (PendingRequest $request) => $request->acceptJson());
        } catch (SsoException $e) {
            throw new SsoException($failure, $e->detail ?? $e->getMessage());
        } catch (HttpClientException $e) {
            throw new SsoException($failure, $e->getMessage());
        }
        $body = $response->successful() ? $response->json() : null;
        if (! is_array($body)) {
            throw new SsoException($failure, 'It answered '.$response->status().'.');
        }

        return $body;
    }
}
