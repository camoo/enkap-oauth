<?php

declare(strict_types=1);

namespace Enkap\OAuth\Test\TestCase\Compatibility;

use Camoo\Cache\Cache;
use Camoo\Cache\CacheConfig;
use Camoo\Http\Curl\Application\Query\CurlQueryInterface;
use Camoo\Http\Curl\Domain\Client\ClientInterface;
use Camoo\Http\Curl\Domain\Entity\Configuration;
use Camoo\Http\Curl\Infrastructure\Client as CamooClient;
use Camoo\Http\Curl\Infrastructure\Request;
use Defuse\Crypto\Key;
use Enkap\OAuth\Enum\GrantType;
use Enkap\OAuth\Http\Client;
use Enkap\OAuth\Http\ModelResponse;
use Enkap\OAuth\Lib\Helper;
use Enkap\OAuth\Model\ModelCollection;
use Enkap\OAuth\Model\Order;
use Enkap\OAuth\Model\Status;
use Enkap\OAuth\Services\OAuthService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DependencyCompatibilityTest extends TestCase
{
    public function testOAuthServicePersistsReadsAndInvalidatesEncryptedTokensWithCamooCache241(): void
    {
        $tmpDir = sys_get_temp_dir() . '/enkap_cache_test_' . bin2hex(random_bytes(8));
        mkdir($tmpDir, 0700, true);

        try {
            $salt = Key::createNewRandomKey()->saveToAsciiSafeString();
            $cacheConfig = CacheConfig::fromArray([
                'crypto_salt' => $salt,
                'encrypt' => true,
                'serialize' => false,
                'allow_serialized_classes' => false,
                'tmpPath' => $tmpDir,
                'dirname' => 'tokens',
            ]);
            $this->assertFalse($cacheConfig->allowsSerializedClasses());

            $calls = 0;
            $fakeHttpClient = $this->createTokenFakeClient($calls);

            // First OAuthService instance writes encrypted token to persistent cache
            $oauthWriter = new OAuthService(
                'consumer-key',
                'consumer-secret',
                true,
                false,
                new Cache($cacheConfig),
                $fakeHttpClient
            );
            $token1 = $oauthWriter->getAccessToken(GrantType::CLIENT_CREDENTIALS);
            $this->assertSame('token-1', $token1);
            $this->assertSame(1, $calls);

            // Second OAuthService instance has empty in-memory cache and must decrypt from camoo/cache 2.4.1
            $oauthReader = new OAuthService(
                'consumer-key',
                'consumer-secret',
                true,
                false,
                new Cache($cacheConfig),
                $fakeHttpClient
            );
            $token2 = $oauthReader->getAccessToken(GrantType::CLIENT_CREDENTIALS);
            $this->assertSame('token-1', $token2);
            $this->assertSame(1, $calls);

            // Invalidating removes from persistent cache so a fresh token is fetched
            $oauthReader->invalidateTokenCache(GrantType::CLIENT_CREDENTIALS);

            $oauthAfterInvalidate = new OAuthService(
                'consumer-key',
                'consumer-secret',
                true,
                false,
                new Cache($cacheConfig),
                $fakeHttpClient
            );
            $token3 = $oauthAfterInvalidate->getAccessToken(GrantType::CLIENT_CREDENTIALS);
            $this->assertSame('token-2', $token3);
            $this->assertSame(2, $calls);
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    public function testOAuthServiceRecoversFromRotatedCryptoSaltInCamooCache241(): void
    {
        $tmpDir = sys_get_temp_dir() . '/enkap_cache_rot_' . bin2hex(random_bytes(8));
        mkdir($tmpDir, 0700, true);

        try {
            $oldSalt = Key::createNewRandomKey()->saveToAsciiSafeString();
            $newSalt = Key::createNewRandomKey()->saveToAsciiSafeString();

            $oldCache = new Cache(CacheConfig::fromArray([
                'crypto_salt' => $oldSalt,
                'encrypt' => true,
                'serialize' => false,
                'allow_serialized_classes' => false,
                'tmpPath' => $tmpDir,
                'dirname' => 'tokens',
            ]));

            $newCache = new Cache(CacheConfig::fromArray([
                'crypto_salt' => $newSalt,
                'encrypt' => true,
                'serialize' => false,
                'allow_serialized_classes' => false,
                'tmpPath' => $tmpDir,
                'dirname' => 'tokens',
            ]));

            $calls = 0;
            $fakeHttpClient = $this->createTokenFakeClient($calls);

            $oauthOld = new OAuthService('consumer-key', 'consumer-secret', true, false, $oldCache, $fakeHttpClient);
            $this->assertSame('token-1', $oauthOld->getAccessToken(GrantType::CLIENT_CREDENTIALS));
            $this->assertSame(1, $calls);

            // New salt triggers AppCacheException on decrypt; OAuthService should delete and re-fetch cleanly
            $oauthNew = new OAuthService('consumer-key', 'consumer-secret', true, false, $newCache, $fakeHttpClient);
            $this->assertSame('token-2', $oauthNew->getAccessToken(GrantType::CLIENT_CREDENTIALS));
            $this->assertSame(2, $calls);

            // Subsequent instance with new salt reads re-encrypted token from persistent cache
            $oauthNewReader = new OAuthService(
                'consumer-key',
                'consumer-secret',
                true,
                false,
                new Cache(CacheConfig::fromArray([
                    'crypto_salt' => $newSalt,
                    'encrypt' => true,
                    'serialize' => false,
                    'allow_serialized_classes' => false,
                    'tmpPath' => $tmpDir,
                    'dirname' => 'tokens',
                ])),
                $fakeHttpClient
            );
            $this->assertSame('token-2', $oauthNewReader->getAccessToken(GrantType::CLIENT_CREDENTIALS));
            $this->assertSame(2, $calls);
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    public function testOAuthServiceEnvInitializationDisablesSerializedClasses(): void
    {
        $previousSalt = $_ENV['CRYPTO_SALT'] ?? null;
        $_ENV['CRYPTO_SALT'] = Key::createNewRandomKey()->saveToAsciiSafeString();

        try {
            $oauth = new OAuthService('env-key', 'env-secret', true);
            $cacheProp = new \ReflectionProperty(OAuthService::class, 'cache');
            $cache = $cacheProp->getValue($oauth);
            $this->assertInstanceOf(Cache::class, $cache);

            $configProp = new \ReflectionProperty(Cache::class, 'config');
            /** @var CacheConfig $config */
            $config = $configProp->getValue($cache);
            $this->assertTrue($config->withEncryption());
            $this->assertFalse($config->withSerialization());
            $this->assertFalse($config->allowsSerializedClasses());
        } finally {
            if ($previousSalt === null) {
                unset($_ENV['CRYPTO_SALT']);
            } else {
                $_ENV['CRYPTO_SALT'] = $previousSalt;
            }
        }
    }

    public function testCurlHttpClient123EndToEndPostFormJsonGetAndDelete(): void
    {
        $oauth = new OAuthService('key', 'secret', true);

        // 1. Form-urlencoded POST (/token)
        $tokenBody = (string)json_encode([
            'access_token' => 'live-tok',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'default',
        ]);
        $tokenQuery = $this->createFakeCurlQuery(200, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Trace-Id: trace-1\r\n\r\n", $tokenBody);
        $client = $this->createClientWithFakeCurlQuery($oauth, 'Token', $tokenQuery);

        $tokenResponse = $client->post(
            '/token',
            ['grant_type' => 'client_credentials'],
            [
                'Authorization' => 'Basic ' . base64_encode('key:secret'),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            new CamooClient(new Configuration(30), $tokenQuery)
        );

        $this->assertSame(200, $tokenResponse->getStatusCode());
        $this->assertSame(['application/json'], $tokenResponse->getHeaders()['Content-Type']);
        $this->assertSame(['trace-1'], $tokenResponse->getHeaders()['X-Trace-Id']);
        $this->assertSame('POST', $tokenQuery->options[CURLOPT_CUSTOMREQUEST]);
        $this->assertSame('grant_type=client_credentials', $tokenQuery->options[CURLOPT_POSTFIELDS]);
        $this->assertTrue($tokenQuery->options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $tokenQuery->options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertFalse($tokenQuery->options[CURLOPT_UNRESTRICTED_AUTH]);
        $this->assertSame(30, $tokenQuery->options[CURLOPT_TIMEOUT]);
        $this->assertSame(10, $tokenQuery->options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame('live-tok', $tokenResponse->getResult()->firstOrFail()->getAccessToken());
        $this->assertSame('Basic ' . base64_encode('key:secret'), $client->lastRequest?->getHeaderLine('Authorization'));

        // 2. JSON POST via Client::save() (Order)
        $tokenHttpClient = new class($tokenResponse) extends Client {
            public function __construct(private readonly ModelResponse $response)
            {
            }

            public function post(string $uri, array $data = [], array $headers = [], ?ClientInterface $client = null): ModelResponse
            {
                return $this->response;
            }
        };
        $previousSalt = $_ENV['CRYPTO_SALT'] ?? null;
        unset($_ENV['CRYPTO_SALT']);

        try {
            $authedOAuth = new OAuthService('key', 'secret', true, false, null, $tokenHttpClient);

            $orderBody = (string)json_encode([
                'merchantTransactionId' => 'm-123',
                'orderTransactionId' => 'tx-123',
                'redirectUrl' => 'https://checkout.enkap.cm/pay/tx-123',
            ]);
            $orderQuery = $this->createFakeCurlQuery(201, "HTTP/1.1 201 Created\r\nContent-Type: application/json\r\n\r\n", $orderBody);
            $orderClient = $this->createClientWithFakeCurlQuery($authedOAuth, 'Order', $orderQuery);

            $order = new Order();
            $order->fromStringArray([
                'currency' => 'XAF',
                'description' => 'Compat order',
                'merchantReference' => Helper::generateMerchantReference(),
                'totalAmount' => 1000,
            ]);

            $orderResp = $orderClient->save($order, false, new CamooClient(new Configuration(30), $orderQuery));
            $this->assertSame(201, $orderResp->getStatusCode());
            $this->assertSame('POST', $orderQuery->options[CURLOPT_CUSTOMREQUEST]);
            $this->assertJson((string)$orderQuery->options[CURLOPT_POSTFIELDS]);
            $this->assertSame('Bearer live-tok', $orderClient->lastRequest?->getHeaderLine('Authorization'));

            // 3. GET with query parameters via Client::get() (Status)
            $statusBody = (string)json_encode(['status' => 'CONFIRMED']);
            $statusQuery = $this->createFakeCurlQuery(200, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n", $statusBody);
            $statusClient = $this->createClientWithFakeCurlQuery($authedOAuth, 'Status', $statusQuery);

            $statusResp = $statusClient->get(
                new Status(),
                ['txid' => 'tx-123'],
                null,
                [],
                new CamooClient(new Configuration(30), $statusQuery)
            );
            $this->assertSame(200, $statusResp->getStatusCode());
            $this->assertSame('GET', $statusQuery->options[CURLOPT_CUSTOMREQUEST]);
            $this->assertStringContainsString('txid=tx-123', (string)$statusQuery->options[CURLOPT_URL]);
            $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $statusQuery->options);

            // 4. DELETE with empty response body via Client::save($order, true)
            $deleteQuery = $this->createFakeCurlQuery(200, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n", '');
            $deleteClient = $this->createClientWithFakeCurlQuery($authedOAuth, 'Order', $deleteQuery);
            $orderToDelete = new Order();
            $orderToDelete->setOrderTransactionId('tx-123');

            $deleteResp = $deleteClient->save($orderToDelete, true, new CamooClient(new Configuration(30), $deleteQuery));
            $this->assertSame(200, $deleteResp->getStatusCode());
            $this->assertSame('DELETE', $deleteQuery->options[CURLOPT_CUSTOMREQUEST]);
            $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $deleteQuery->options);
        } finally {
            if ($previousSalt !== null) {
                $_ENV['CRYPTO_SALT'] = $previousSalt;
            }
        }
    }

    private function createTokenFakeClient(int &$calls): Client
    {
        return new class($calls) extends Client {
            private int $counter;

            public function __construct(int &$calls)
            {
                $this->counter = &$calls;
            }

            public function post(
                string $uri,
                array $data = [],
                array $headers = [],
                ?ClientInterface $client = null
            ): ModelResponse {
                $this->counter++;

                return new ModelResponse(
                    ModelCollection::create([[
                        'access_token' => 'token-' . $this->counter,
                        'expires_in' => 3600,
                        'token_type' => 'Bearer',
                        'scope' => 'default',
                    ]], 'Token'),
                    200,
                    []
                );
            }
        };
    }

    private function createClientWithFakeCurlQuery(
        OAuthService $oauth,
        string $returnType,
        CurlQueryInterface $curlQuery
    ): Client {
        return new class($oauth, $returnType, $curlQuery) extends Client {
            public ?RequestInterface $lastRequest = null;

            public function __construct(
                OAuthService $authService,
                ?string $returnType,
                private readonly CurlQueryInterface $curlQuery
            ) {
                parent::__construct($authService, $returnType);
            }

            protected function getRequest(
                Configuration $configuration,
                string $type,
                string|UriInterface $uri,
                array $data = [],
                array $headers = []
            ): RequestInterface {
                $this->lastRequest = new Request(
                    $configuration,
                    $uri,
                    $headers,
                    $data,
                    $type,
                    null,
                    null,
                    $this->curlQuery
                );

                return $this->lastRequest;
            }
        };
    }

    private function createFakeCurlQuery(int $statusCode, string $rawHeaders, string $body): CurlQueryInterface
    {
        return new class($statusCode, $rawHeaders, $body) implements CurlQueryInterface {
            /** @var array<int, mixed> */
            public array $options = [];

            public bool $closed = false;

            public function __construct(
                private readonly int $statusCode,
                private readonly string $rawHeaders,
                private readonly string $body
            ) {
            }

            public function execute(): bool|string
            {
                return $this->rawHeaders . $this->body;
            }

            public function close(): void
            {
                $this->closed = true;
            }

            public function getInfo(?int $option = null): mixed
            {
                $info = [
                    'http_code' => $this->statusCode,
                    'header_size' => strlen($this->rawHeaders),
                ];

                return $option === null ? $info : ($info[$option] ?? null);
            }

            public function setOption(int $option, mixed $value): bool
            {
                $this->options[$option] = $value;

                return true;
            }

            public function getErrorNumber(): int
            {
                return 0;
            }

            public function getErrorMessage(): string
            {
                return '';
            }

            public function getContent(): bool|string
            {
                return $this->rawHeaders . $this->body;
            }

            public function getRawHandle(): mixed
            {
                return $this;
            }
        };
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
