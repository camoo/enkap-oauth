<?php

declare(strict_types=1);

namespace Enkap\OAuth\Test\TestCase\Security;

use Camoo\Http\Curl\Domain\Client\ClientInterface;
use Camoo\Http\Curl\Domain\Entity\Stream;
use Camoo\Http\Curl\Domain\Request\RequestInterface;
use Camoo\Http\Curl\Domain\Response\ResponseInterface;
use Camoo\Http\Curl\Infrastructure\Request;
use DateTime;
use Defuse\Crypto\Key;
use Enkap\OAuth\Enum\GrantType;
use Enkap\OAuth\Enum\PaymentStatus;
use Enkap\OAuth\Exception\EnkapException;
use Enkap\OAuth\Http\Client;
use Enkap\OAuth\Http\ModelResponse;
use Enkap\OAuth\Lib\Helper;
use Enkap\OAuth\Model\BaseModel;
use Enkap\OAuth\Model\CallbackUrl;
use Enkap\OAuth\Model\ModelCollection;
use Enkap\OAuth\Model\Order;
use Enkap\OAuth\Model\Status;
use Enkap\OAuth\Services\OAuthService;
use Enkap\OAuth\Services\OrderService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use stdClass;

final class SecurityHardeningTest extends TestCase
{
    public function testOAuthCacheKeyIsolatesCredentialsScopeAndEnvironment(): void
    {
        $clientA = new OAuthService('keyA', 'secretA', false);
        $clientB = new OAuthService('keyB', 'secretB', false);
        $clientAWrongSecret = new OAuthService('keyA', 'wrongSecret', false);
        $clientASandbox = new OAuthService('keyA', 'secretA', true);

        $keyA = $clientA->getTokenCacheKey(GrantType::CLIENT_CREDENTIALS, ['scope' => 'read']);
        $keyB = $clientB->getTokenCacheKey(GrantType::CLIENT_CREDENTIALS, ['scope' => 'read']);
        $keyAWrongSecret = $clientAWrongSecret->getTokenCacheKey(GrantType::CLIENT_CREDENTIALS, ['scope' => 'read']);
        $keyASandbox = $clientASandbox->getTokenCacheKey(GrantType::CLIENT_CREDENTIALS, ['scope' => 'read']);
        $keyAWriteScope = $clientA->getTokenCacheKey(GrantType::CLIENT_CREDENTIALS, ['scope' => 'write']);

        $this->assertNotSame($keyA, $keyB);
        $this->assertNotSame($keyA, $keyAWrongSecret);
        $this->assertNotSame($keyA, $keyASandbox);
        $this->assertNotSame($keyA, $keyAWriteScope);
        $this->assertSame(64, strlen($keyA));
    }

    public function testOAuthSendsCredentialsInPostBodyNotQueryStringAndDoesNotCachePasswordGrant(): void
    {
        $capturedCalls = [];
        $fakeClient = new class($capturedCalls) extends Client {
            /** @var array<int, array{uri: string, data: array<string, mixed>, headers: array<string, string>}> */
            public array $calls;

            private int $counter = 0;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function post(
                string $uri,
                array $data = [],
                array $headers = [],
                ?ClientInterface $client = null
            ): ModelResponse {
                $this->counter++;
                $this->calls[] = ['uri' => $uri, 'data' => $data, 'headers' => $headers];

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

        $previousSalt = $_ENV['CRYPTO_SALT'] ?? null;
        unset($_ENV['CRYPTO_SALT']);

        try {
            $oauth = new OAuthService('consumer-key', 'consumer-secret', true, false, null, $fakeClient);

            // Password grant must never leak credentials in query string and must never be cached
            $token1 = $oauth->getAccessToken(GrantType::PASSWORD, [
                'username' => 'alice',
                'password' => 'correct-password',
            ]);
            $token2 = $oauth->getAccessToken(GrantType::PASSWORD, [
                'username' => 'alice',
                'password' => 'wrong-password',
            ]);

            $this->assertSame('token-1', $token1);
            $this->assertSame('token-2', $token2);
            $this->assertCount(2, $capturedCalls);
            $this->assertSame('/token', $capturedCalls[0]['uri']);
            $this->assertStringNotContainsString('?', $capturedCalls[0]['uri']);
            $this->assertSame('password', $capturedCalls[0]['data']['grant_type']);
            $this->assertSame('alice', $capturedCalls[0]['data']['username']);
            $this->assertSame('correct-password', $capturedCalls[0]['data']['password']);

            // Client credentials grant should be cached in memory and invalidated cleanly
            $ccToken1 = $oauth->getAccessToken(GrantType::CLIENT_CREDENTIALS);
            $ccToken2 = $oauth->getAccessToken(GrantType::CLIENT_CREDENTIALS);
            $this->assertSame($ccToken1, $ccToken2);
            $this->assertCount(3, $capturedCalls);
            $this->assertSame('/token', $capturedCalls[2]['uri']);
            $this->assertSame(['grant_type' => 'client_credentials'], $capturedCalls[2]['data']);

            $oauth->invalidateTokenCache(GrantType::CLIENT_CREDENTIALS);
            $ccToken3 = $oauth->getAccessToken(GrantType::CLIENT_CREDENTIALS);
            $this->assertNotSame($ccToken1, $ccToken3);
            $this->assertCount(4, $capturedCalls);
        } finally {
            if ($previousSalt !== null) {
                $_ENV['CRYPTO_SALT'] = $previousSalt;
            }
        }
    }

    public function testClientDoesNotLeakStickyHeadersAcrossRequestsAndBlocksPhpOutputDebug(): void
    {
        $oauth = new OAuthService('key', 'secret', true);
        $client = new Client($oauth, 'Token');

        $capturedAuthHeaders = [];
        $mockResponse = $this->createMock(ResponseInterface::class);
        $mockResponse->method('getStatusCode')->willReturn(200);
        $mockResponse->method('getHeaders')->willReturn([]);
        $mockResponse->method('getBody')->willReturn(new Stream((string)json_encode([
            'access_token' => 'tok',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'default',
        ])));

        $mockTransport = $this->createMock(ClientInterface::class);
        $mockTransport->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$capturedAuthHeaders, $mockResponse): ResponseInterface {
                $reflection = new ReflectionProperty(Request::class, 'headers');
                $headers = $reflection->getValue($request);
                $capturedAuthHeaders[] = $headers['Authorization'] ?? '';

                return $mockResponse;
            }
        );

        $client->post('/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Bearer first-token'], $mockTransport);
        $client->post('/token', ['grant_type' => 'client_credentials'], ['Authorization' => 'Bearer second-token'], $mockTransport);

        $this->assertSame(['Bearer first-token', 'Bearer second-token'], $capturedAuthHeaders);

        $this->expectException(EnkapException::class);
        $client->setDebugFile('php://output');
    }

    public function testLoadModelRejectsNonModelClassesBeforeInstantiation(): void
    {
        $service = new OrderService('key', 'secret', true);
        $this->expectException(EnkapException::class);
        $service->loadModel(stdClass::class);
    }

    public function testModelCollectionAndBaseModelRejectArbitraryClasses(): void
    {
        try {
            ModelCollection::create([[]], '..\\Lib\\Helper');
            $this->fail('Expected EnkapException for invalid returnType');
        } catch (EnkapException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(EnkapException::class);
        BaseModel::castFromString(BaseModel::PROPERTY_TYPE_OBJECT, [], DateTime::class);
    }

    public function testOrderRejectsPathTraversalAndNonPositiveAmounts(): void
    {
        $order = new Order();

        try {
            $order->setOrderTransactionId('../setup');
            $this->fail('Expected EnkapException for path traversal in orderTransactionId');
        } catch (EnkapException) {
            $this->addToAssertionCount(1);
        }

        $order->fromStringArray([
            'currency' => 'XAF',
            'description' => 'Test',
            'merchantReference' => Helper::generateMerchantReference(),
            'totalAmount' => -500,
        ]);

        $this->expectException(EnkapException::class);
        $order->validate();
    }

    public function testCallbackUrlEnforcesHttps(): void
    {
        $callback = new CallbackUrl();
        $callback->notification_url = 'http://example.com/notify';
        $callback->return_url = 'https://example.com/return';

        try {
            $callback->validate();
            $this->fail('Expected EnkapException for non-HTTPS callback URL');
        } catch (EnkapException) {
            $this->addToAssertionCount(1);
        }

        $callback->notification_url = 'https://example.com/notify';
        $this->assertTrue($callback->validate());
    }

    public function testHelperRedirectValidationBlocksOpenRedirectsAndUnsafeSchemes(): void
    {
        $this->assertSame(
            'https://checkout.enkap.cm/pay/123',
            Helper::validateRedirectDestination('https://checkout.enkap.cm/pay/123')
        );
        $this->assertSame(
            '/checkout/complete',
            Helper::validateRedirectDestination('/checkout/complete')
        );

        foreach ([
            'https://evil.example/phish',
            'http://checkout.enkap.cm/pay/123',
            'javascript:alert(1)',
            '//evil.example/phish',
            "https://checkout.enkap.cm/pay\r\nX-Injected: 1",
        ] as $badDestination) {
            try {
                Helper::validateRedirectDestination($badDestination);
                $this->fail('Expected EnkapException for destination: ' . $badDestination);
            } catch (EnkapException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testHelperMerchantIdExtractionAndEnvCreationPermissions(): void
    {
        $this->assertSame(
            '550e8400-e29b-41d4-a716-446655440000',
            Helper::getOderMerchantIdFromUrl('/action/notify/550e8400-e29b-41d4-a716-446655440000?foo=bar')
        );
        $this->assertSame('', Helper::getOderMerchantIdFromUrl(''));
        $this->assertSame('', Helper::getOderMerchantIdFromUrl('/action/notify/<script>'));

        $uuid = Helper::generateMerchantReference();
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid
        );

        $tmpEnv = sys_get_temp_dir() . '/enkap_test_' . bin2hex(random_bytes(8)) . '.env';
        try {
            Helper::createEnvFile($tmpEnv);
            $this->assertFileExists($tmpEnv);
            $perms = fileperms($tmpEnv) & 0777;
            $this->assertSame(0600, $perms);

            try {
                Helper::createEnvFile($tmpEnv);
                $this->fail('Expected EnkapException when overwriting existing .env without $overwrite = true');
            } catch (EnkapException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            @unlink($tmpEnv);
        }
    }

    public function testHelperEncryptDecryptRequiresConfiguredCryptoSalt(): void
    {
        $previousSalt = $_ENV['CRYPTO_SALT'] ?? null;
        unset($_ENV['CRYPTO_SALT']);

        try {
            try {
                Helper::encrypt('secret');
                $this->fail('Expected EnkapException when CRYPTO_SALT is missing');
            } catch (EnkapException) {
                $this->addToAssertionCount(1);
            }

            $_ENV['CRYPTO_SALT'] = Key::createNewRandomKey()->saveToAsciiSafeString();
            $ciphertext = Helper::encrypt('sensitive-payload');
            $this->assertSame('sensitive-payload', Helper::decrypt($ciphertext));
        } finally {
            if ($previousSalt === null) {
                unset($_ENV['CRYPTO_SALT']);
            } else {
                $_ENV['CRYPTO_SALT'] = $previousSalt;
            }
        }
    }

    public function testClientRedactsSensitiveDebugLogsAndRejectsStreamWrappers(): void
    {
        $redacted = Client::redactSensitiveValues([
            'Authorization' => 'Bearer secret-token',
            'password' => 'hunter2',
            'nested' => ['refresh_token' => 'rt-123', 'safe' => 'ok'],
            'User-Agent' => 'Enkap/Test',
        ]);

        $this->assertSame('[REDACTED]', $redacted['Authorization']);
        $this->assertSame('[REDACTED]', $redacted['password']);
        $this->assertSame('[REDACTED]', $redacted['nested']['refresh_token']);
        $this->assertSame('ok', $redacted['nested']['safe']);
        $this->assertSame('Enkap/Test', $redacted['User-Agent']);

        $oauth = new OAuthService('key', 'secret', true);
        $client = new Client($oauth, 'Token');
        $client->setDebug(true);

        $loggedContext = null;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->willReturnCallback(function (string $message, array $context) use (&$loggedContext): void {
                $loggedContext = $context;
            });
        $client->setLogger($logger);

        $mockResponse = $this->createMock(ResponseInterface::class);
        $mockResponse->method('getStatusCode')->willReturn(200);
        $mockResponse->method('getHeaders')->willReturn([]);
        $mockResponse->method('getBody')->willReturn(new Stream((string)json_encode([
            'access_token' => 'tok',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'default',
        ])));
        $mockTransport = $this->createMock(ClientInterface::class);
        $mockTransport->method('sendRequest')->willReturn($mockResponse);

        $client->post(
            '/token',
            ['grant_type' => 'password', 'username' => 'alice', 'password' => 'super-secret'],
            ['Authorization' => 'Basic abc123'],
            $mockTransport
        );

        $this->assertSame('[REDACTED]', $loggedContext['headers']['Authorization']);
        $this->assertSame('[REDACTED]', $loggedContext['data']['password']);
        $this->assertSame('alice', $loggedContext['data']['username']);

        $this->expectException(EnkapException::class);
        $client->setDebugFile('phar:///tmp/evil.phar');
    }

    public function testOrderValidatesLineItemSubtotalConsistency(): void
    {
        $mismatchedOrder = new Order();
        $mismatchedOrder->fromStringArray([
            'currency' => 'XAF',
            'description' => 'Mismatch test',
            'merchantReference' => Helper::generateMerchantReference(),
            'totalAmount' => 5000,
            'items' => [
                ['itemId' => '1', 'particulars' => 'Item A', 'unitCost' => 100, 'quantity' => 10, 'subTotal' => 1000],
            ],
        ]);

        try {
            $mismatchedOrder->validate();
            $this->fail('Expected EnkapException for mismatched line-item subtotal sum');
        } catch (EnkapException) {
            $this->addToAssertionCount(1);
        }

        $validOrder = new Order();
        $validOrder->fromStringArray([
            'currency' => 'XAF',
            'description' => 'Valid order',
            'merchantReference' => Helper::generateMerchantReference(),
            'totalAmount' => 6400,
            'items' => [
                ['itemId' => '1', 'particulars' => 'Item A', 'unitCost' => 100, 'quantity' => 50, 'subTotal' => 5000],
                ['itemId' => '2', 'particulars' => 'Item B', 'unitCost' => 700, 'quantity' => 2, 'subTotal' => 1400],
            ],
        ]);

        $this->assertTrue($validOrder->validate());
    }

    public function testHelperEscapeHtmlAndStatusHandlesControlCharactersSafely(): void
    {
        $escaped = Helper::escapeHtml('<script>"alert(\'1\')"</script>');
        $this->assertSame('&lt;script&gt;&quot;alert(&#039;1&#039;)&quot;&lt;/script&gt;', $escaped);
        $this->assertSame('100%20safe', Helper::satanise('100%20safe'));

        $status = new Status();
        $status->fromStringArray(['status' => "INVALID\r\n[FAKE LOG ENTRY]"]);
        $this->assertSame(PaymentStatus::UNKNOWN_STATUS, $status->getCurrent());
    }
}
