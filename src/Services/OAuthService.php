<?php

declare(strict_types=1);

namespace Enkap\OAuth\Services;

use Camoo\Cache\Cache;
use Camoo\Cache\CacheConfig;
use Camoo\Cache\Exception\AppCacheException;
use Enkap\OAuth\Enum\GrantType;
use Enkap\OAuth\Enum\HttpStatus;
use Enkap\OAuth\Exception\EnKapAccessTokenException;
use Enkap\OAuth\Http\Client;
use Enkap\OAuth\Http\ClientFactory;
use Enkap\OAuth\Interfaces\ModelInterface;
use Enkap\OAuth\Model\Token;
use Throwable;

final class OAuthService
{
    private const DEFAULT_GRANT_TYPE = GrantType::CLIENT_CREDENTIALS->value;

    private const DEFAULT_TYPE = 'Token';

    private const TOKEN_EXPIRY_BUFFER = 60;

    private ?Cache $cache = null;

    /** @var array<string, array{token: string, expires_at: int}> */
    private array $memoryTokenCache = [];

    public function __construct(
        private readonly string $consumerKey,
        private readonly string $consumerSecret,
        private readonly bool $sandbox = false,
        private readonly bool $clientDebug = false,
        ?Cache $cache = null,
        private readonly ?Client $httpClient = null
    ) {
        if ($cache !== null) {
            $this->cache = $cache;

            return;
        }

        $cryptoSalt = $_ENV['CRYPTO_SALT'] ?? null;
        if (is_string($cryptoSalt) && $cryptoSalt !== '') {
            $this->cache = new Cache(CacheConfig::fromArray([
                'crypto_salt' => $cryptoSalt,
                'encrypt' => true,
                'serialize' => false,
                'allow_serialized_classes' => false,
            ]));
        }
    }

    /**
     * Request an access token for the selected grant.
     *
     * @param array{
     *   scope?: string,
     *   // PASSWORD
     *   username?: string, password?: string,
     *   // REFRESH_TOKEN
     *   refresh_token?: string,
     *   // AUTH_CODE
     *   code?: string, redirect_uri?: string, code_verifier?: string,
     *   // JWT_BEARER
     *   assertion?: string,
     *   // SAML2_BEARER
     *   saml_assertion?: string,
     *   // TOKEN_EXCHANGE (RFC 8693)
     *   subject_token?: string, subject_token_type?: string,
     *   actor_token?: string, actor_token_type?: string,
     *   audience?: string, requested_token_type?: string
     * } $params
     */
    public function getAccessToken(?GrantType $grant = null, array $params = []): string
    {
        $grant ??= $this->getGrantType();
        $body = $this->buildBody($grant, $params);
        $isCacheable = $grant === GrantType::CLIENT_CREDENTIALS;
        $tokenCacheKey = $isCacheable ? $this->getTokenCacheKey($grant, $params) : null;

        if ($tokenCacheKey !== null) {
            $cached = $this->readCachedToken($tokenCacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            /** @var Token|null $response */
            $response = $this->apiCall($body);
        } catch (Throwable $exception) {
            throw new EnKapAccessTokenException($exception->getMessage(), (int)$exception->getCode(), $exception);
        }

        if ($response === null) {
            throw new EnKapAccessTokenException('Access Token cannot be retrieved. Please check your credentials');
        }

        $accessToken = $response->getAccessToken();
        if ($tokenCacheKey !== null) {
            $ttl = max(1, $response->getExpiresIn() - self::TOKEN_EXPIRY_BUFFER);
            $this->writeCachedToken($tokenCacheKey, $accessToken, $ttl);
        }

        return $accessToken;
    }

    /**
     * Build a client-, environment-, grant-, and scope-isolated cache key.
     *
     * @param array<string, mixed> $params
     */
    public function getTokenCacheKey(?GrantType $grant = null, array $params = []): string
    {
        $grant ??= $this->getGrantType();
        $cacheSuffix = $this->sandbox ? '_dev' : '_pro';
        $scope = (string)preg_replace('/\s+/', ' ', trim((string)($params['scope'] ?? '')));
        $credentialFingerprint = hash_hmac('sha256', $this->consumerKey, $this->consumerSecret);

        return hash('sha256', implode('|', [
            'Enkap\\OAuth\\token',
            $cacheSuffix,
            $grant->value,
            $credentialFingerprint,
            $scope,
        ]));
    }

    /**
     * Invalidate cached access tokens for this client and grant/scope.
     *
     * @param array<string, mixed> $params
     */
    public function invalidateTokenCache(?GrantType $grant = null, array $params = []): void
    {
        $tokenCacheKey = $this->getTokenCacheKey($grant, $params);
        unset($this->memoryTokenCache[$tokenCacheKey]);
        $this->cache?->delete($tokenCacheKey);
    }

    private function readCachedToken(string $tokenCacheKey): ?string
    {
        if (isset($this->memoryTokenCache[$tokenCacheKey])) {
            $entry = $this->memoryTokenCache[$tokenCacheKey];
            if ($entry['expires_at'] > time()) {
                return $entry['token'];
            }
            unset($this->memoryTokenCache[$tokenCacheKey]);
        }

        if ($this->cache !== null) {
            try {
                $cached = $this->cache->read($tokenCacheKey);
            } catch (AppCacheException) {
                try {
                    $this->cache->delete($tokenCacheKey);
                } catch (Throwable) {
                }

                return null;
            }

            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        return null;
    }

    private function writeCachedToken(string $tokenCacheKey, string $accessToken, int $ttl): void
    {
        $this->memoryTokenCache[$tokenCacheKey] = [
            'token' => $accessToken,
            'expires_at' => time() + $ttl,
        ];

        $this->cache?->write($tokenCacheKey, $accessToken, $ttl);
    }

    private function getGrantType(): GrantType
    {
        $grantType = $_ENV['GRANT_TYPE'] ?? self::DEFAULT_GRANT_TYPE;
        try {
            return GrantType::fromName($grantType);
        } catch (Throwable $exception) {
            throw new EnKapAccessTokenException(sprintf('Invalid grant type: %s', $grantType), 0, $exception);
        }
    }

    private function getClient(): Client
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        $client = ClientFactory::create($this, self::DEFAULT_TYPE);
        $client->setSandbox($this->sandbox);
        $client->setDebug($this->clientDebug);

        return $client;
    }

    /** @param array<string, string> $body */
    private function apiCall(array $body): ?ModelInterface
    {
        $header = [
            'Authorization' => 'Basic ' . base64_encode(sprintf('%s:%s', $this->consumerKey, $this->consumerSecret)),
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        $response = $this->getClient()->post('/token', $body, $header);

        if ($response->getStatusCode() !== HttpStatus::OK->value) {
            return null;
        }

        return $response->getResult()->firstOrFail();
    }

    /**
     * Build the request body based on the grant type and parameters.
     *
     * @param array<string,mixed> $params
     *
     * @return array<string,string>
     */
    private function buildBody(GrantType $grant, array $params): array
    {
        // Common base
        $body = ['grant_type' => $grant->value];

        // Optional shared param
        if (!empty($params['scope'])) {
            $body['scope'] = (string)$params['scope'];
        }

        // Grant-specific requirements
        return match ($grant) {
            GrantType::CLIENT_CREDENTIALS, GrantType::IWA_NTLM => $body,

            GrantType::PASSWORD => $this->requireParams($body, $params, ['username', 'password']),

            GrantType::REFRESH_TOKEN => $this->requireParams($body, $params, ['refresh_token']),

            GrantType::AUTH_CODE => $this->requireParams(
                $body + ['redirect_uri' => (string)($params['redirect_uri'] ?? '')],
                $params,
                ['code', 'redirect_uri'],
                optional: ['code_verifier']
            ),

            GrantType::JWT_BEARER => $this->requireParams($body, $params, ['assertion']),

            GrantType::SAML2_BEARER => $this->requireParams($body, $params, ['saml_assertion']),

            GrantType::TOKEN_EXCHANGE => $this->requireParams(
                $body,
                $params,
                ['subject_token', 'subject_token_type'],
                optional: ['actor_token', 'actor_token_type', 'audience', 'requested_token_type']
            ),
        };
    }

    /**
     * @param array<string,string> $base
     * @param array<string,mixed>  $params
     * @param string[]             $required
     * @param string[]             $optional
     *
     * @return array<string,string>
     */
    private function requireParams(array $base, array $params, array $required, array $optional = []): array
    {
        foreach ($required as $key) {
            if (!isset($params[$key]) || $params[$key] === '') {
                throw new EnKapAccessTokenException(sprintf('Missing required parameter: %s', $key));
            }
            $base[$key] = (string)$params[$key];
        }
        foreach ($optional as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                $base[$key] = (string)$params[$key];
            }
        }

        return $base;
    }
}
