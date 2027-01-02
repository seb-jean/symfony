<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\WebPush\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\UriTemplateHttpClient;
use Symfony\Component\Notifier\Bridge\WebPush\Urgency;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushOptions;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\LengthException;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class WebPushTransportTest extends TransportTestCase
{
    // OpenSSL returns both coordinates of this public key without their first byte, which is zero
    private const PUBLIC_KEY = 'BABKr8SVDiUCXTu4wcev-CMNHsMayiL0CEdfb54vdikRAPPFxI4j1sjwYbl1ZM1lXMhCNkoECp30g9LTFzlVJl4';
    private const PRIVATE_KEY = 'i7oY8DI9eVxyS8VVhjh6fyZqcykBDNKQ15OBtM8jxGQ';

    // The receiver of the example of RFC 8291
    private const ENDPOINT = 'https://push.example.net/push/JzLQ3raZJfFBR0aqvOMsLrt54w4rJUsV';
    private const P256DH = 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4';
    private const AUTH = 'BTBZMqHH6r4Tts7J_aSIgg';
    private const RECEIVER_PRIVATE_KEY = 'q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94';

    public static function createTransport(?HttpClientInterface $client = null, ?ClockInterface $clock = null, string $publicKey = self::PUBLIC_KEY, string $privateKey = self::PRIVATE_KEY): WebPushTransport
    {
        return new WebPushTransport($publicKey, $privateKey, 'mailto:push@example.com', $client ?? new MockHttpClient(), null, $clock);
    }

    public static function toStringProvider(): iterable
    {
        yield ['webpush://default?subject=mailto:push@example.com', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new PushMessage('Hello', 'World')];
        yield [new PushMessage('Hello', 'World', self::createOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello')];
        yield [new ChatMessage('Hello')];
        yield [new DummyMessage()];
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame(self::ENDPOINT, $url);
            $this->assertContains('Content-Encoding: aes128gcm', $options['headers']);
            $this->assertContains('TTL: 2419200', $options['headers']);
            $this->assertArrayNotHasKey('urgency', $options['normalized_headers']);
            $this->assertArrayNotHasKey('topic', $options['normalized_headers']);
            $this->assertSame(0, $options['max_redirects']);
            $this->assertSame(30.0, $options['max_duration']);
            $this->assertSame('{"web_push":8030,"notification":{"title":"Ada emailed ‘London’","body":"Did you hear about the tube strikes?"}}', self::decrypt($options['body']));

            return new MockResponse('', ['http_code' => 201, 'response_headers' => ['Location' => 'https://push.example.net/message/qDIYHNcfAIPP_5ITvURr-d6BGt']]);
        });

        $sentMessage = self::createTransport($client)->send(new PushMessage('Ada emailed ‘London’', 'Did you hear about the tube strikes?', self::createOptions()));

        $this->assertSame('https://push.example.net/message/qDIYHNcfAIPP_5ITvURr-d6BGt', $sentMessage->getMessageId());
        $this->assertSame('webpush://default?subject=mailto:push@example.com', $sentMessage->getTransport());
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testSendWithOptions()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertContains('TTL: 0', $options['headers']);
            $this->assertContains('Urgency: high', $options['headers']);
            $this->assertContains('Topic: conversation-12', $options['headers']);
            $this->assertSame([
                'web_push' => 8030,
                'notification' => [
                    'title' => 'Hello',
                    'body' => 'World',
                    'navigate' => 'https://example.com/conversations/12',
                    'data' => ['conversation' => 12],
                ],
            ], json_decode(self::decrypt($options['body']), true, 512, \JSON_THROW_ON_ERROR));

            return new MockResponse('', ['http_code' => 201]);
        });

        $options = self::createOptions()
            ->ttl(0)
            ->urgency(Urgency::High)
            ->topic('conversation-12')
            ->notification(['navigate' => 'https://example.com/conversations/12', 'data' => ['conversation' => 12]]);

        $sentMessage = self::createTransport($client)->send(new PushMessage('Hello', 'World', $options));

        $this->assertNull($sentMessage->getMessageId());
        $this->assertSame(1, $client->getRequestsCount());
    }

    public function testMessagesAreEncryptedLikeTheExampleOfTheSpecification()
    {
        $this->assertSame('When I grow up, I want to be a watermelon', self::decrypt(self::base64UrlDecode('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN')));

        $bodies = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$bodies): MockResponse {
            $bodies[] = $options['body'];

            return new MockResponse('', ['http_code' => 201]);
        });
        $transport = self::createTransport($client);

        $transport->send(new PushMessage('Hello', 'World', self::createOptions()));
        $transport->send(new PushMessage('Hello', 'World', self::createOptions()));

        $this->assertSame('{"web_push":8030,"notification":{"title":"Hello","body":"World"}}', self::decrypt($bodies[0]));
        $this->assertSame('{"web_push":8030,"notification":{"title":"Hello","body":"World"}}', self::decrypt($bodies[1]));
        $this->assertNotSame(substr($bodies[0], 0, 16), substr($bodies[1], 0, 16));
        $this->assertNotSame(substr($bodies[0], 21, 65), substr($bodies[1], 21, 65));
    }

    public function testRequestsAreSignedLikeTheExampleOfTheSpecification()
    {
        $this->assertSame(
            ['aud' => 'https://push.example.net', 'exp' => 1453523768, 'sub' => 'mailto:push@example.com'],
            self::verify('vapid t=eyJ0eXAiOiJKV1QiLCJhbGciOiJFUzI1NiJ9.eyJhdWQiOiJodHRwczovL3B1c2guZXhhbXBsZS5uZXQiLCJleHAiOjE0NTM1MjM3NjgsInN1YiI6Im1haWx0bzpwdXNoQGV4YW1wbGUuY29tIn0.i3CYb7t4xfxCDquptFOepC9GAu_HLGkMlMuCGSK2rpiUfnK9ojFwDXb1JrErtmysazNjjvW2L9OkSSHzvoD1oA, k=BA1Hxzyi1RUM1b5wjxsn7nGxAszw2u61m164i3MrAIxHF6YK5h4SDYic-dRuU_RCPCfA5aq9ojSwk5Y2EmClBPs', 'BA1Hxzyi1RUM1b5wjxsn7nGxAszw2u61m164i3MrAIxHF6YK5h4SDYic-dRuU_RCPCfA5aq9ojSwk5Y2EmClBPs')
        );

        $authorizations = [];
        $transport = self::createTransport(self::createClient($authorizations), new MockClock('@1453480568'));

        for ($i = 0; $i < 500; ++$i) {
            $transport->send(new PushMessage('Hello', 'World', self::createOptions('https://push'.$i.'.example.net/push/abc')));
        }

        $this->assertCount(500, $authorizations);

        foreach ($authorizations as $i => $authorization) {
            $this->assertSame(['aud' => 'https://push'.$i.'.example.net', 'exp' => 1453523768, 'sub' => 'mailto:push@example.com'], self::verify($authorization, self::PUBLIC_KEY));
        }
    }

    #[DataProvider('audienceProvider')]
    public function testAudienceIsTheOriginOfTheEndpoint(string $audience, string $endpoint)
    {
        $authorizations = [];
        self::createTransport(self::createClient($authorizations))->send(new PushMessage('Hello', 'World', self::createOptions($endpoint)));

        $this->assertSame($audience, self::verify($authorizations[0], self::PUBLIC_KEY)['aud']);
    }

    public static function audienceProvider(): iterable
    {
        yield 'path and query' => ['https://push.example.net', 'https://push.example.net/push/abc?def=ghi'];
        yield 'port' => ['https://push.example.net:8443', 'https://push.example.net:8443/push/abc'];
        yield 'default port' => ['https://push.example.net', 'https://push.example.net:443/push/abc'];
        yield 'upper case' => ['https://push.example.net', 'HTTPS://PUSH.example.net/push/abc'];
    }

    public function testTokensAreReusedUntilOneHourBeforeTheyExpire()
    {
        $authorizations = [];
        $clock = new MockClock('@1453480568');
        $transport = self::createTransport(self::createClient($authorizations), $clock);
        $message = new PushMessage('Hello', 'World', self::createOptions());

        $transport->send($message);
        $clock->sleep(39599);
        $transport->send($message);
        $clock->sleep(1);
        $transport->send($message);

        $this->assertSame($authorizations[0], $authorizations[1]);
        $this->assertSame(1453523768, self::verify($authorizations[1], self::PUBLIC_KEY)['exp']);
        $this->assertSame(1453563368, self::verify($authorizations[2], self::PUBLIC_KEY)['exp']);
    }

    public function testNumberOfTokensInMemoryIsLimited()
    {
        $authorizations = [];
        $transport = self::createTransport(self::createClient($authorizations), new MockClock());

        foreach ([...range(0, 100), 1, 0] as $i) {
            $transport->send(new PushMessage('Hello', 'World', self::createOptions('https://push'.$i.'.example.net/push/abc')));
        }

        $this->assertSame($authorizations[1], $authorizations[101]);
        $this->assertNotSame($authorizations[0], $authorizations[102]);
    }

    public function testSubscriptionKeysCanUseTheStandardBase64Alphabet()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame('{"web_push":8030,"notification":{"title":"Hello","body":"World"}}', self::decrypt($options['body']));

            return new MockResponse('', ['http_code' => 201]);
        });

        self::createTransport($client)->send(new PushMessage('Hello', 'World', new WebPushOptions(self::ENDPOINT, base64_encode(self::base64UrlDecode(self::P256DH)), base64_encode(self::base64UrlDecode(self::AUTH)))));
    }

    public function testEndpointsAreNotUriTemplates()
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->assertSame('https://push.example.net/push/%7Bsecret%7D', $url);

            return new MockResponse('', ['http_code' => 201]);
        });
        $client = new UriTemplateHttpClient($client, static fn (string $url, array $vars): string => str_replace('{secret}', $vars['secret'], $url), ['secret' => 's3cr3t']);

        self::createTransport($client)->send(new PushMessage('Hello', 'World', self::createOptions('https://push.example.net/push/{secret}')));
    }

    #[DataProvider('errorProvider')]
    public function testErrorsOfThePushService(string $expectedMessage, MockResponse $response)
    {
        $client = new MockHttpClient($response);

        try {
            self::createTransport($client)->send(new PushMessage('Hello', 'World', self::createOptions()));
            $this->fail('An exception should have been thrown.');
        } catch (TransportException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
            $this->assertSame($response->getStatusCode(), $e->getResponse()->getStatusCode());
        }

        $this->assertSame(1, $client->getRequestsCount());
    }

    public static function errorProvider(): iterable
    {
        yield 'expired subscription' => ['Unable to send the Web Push message: "push subscription has unsubscribed or expired." (code 410).', new MockResponse("push subscription has unsubscribed or expired.\n", ['http_code' => 410])];
        yield 'no content' => ['Unable to send the Web Push message: "" (code 503).', new MockResponse('', ['http_code' => 503])];
        yield 'redirection' => ['Unable to send the Web Push message: "" (code 307).', new MockResponse('', ['http_code' => 307, 'response_headers' => ['Location' => 'https://example.com/']])];
        yield 'content that is too long' => ['Unable to send the Web Push message: "" (code 400).', new MockResponse(array_fill(0, 1000, str_repeat('a', 1000)), ['http_code' => 400])];
    }

    public function testUnreachablePushService()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not reach the push service: host unreachable');

        self::createTransport(new MockHttpClient(new MockResponse('', ['error' => 'host unreachable'])))->send(new PushMessage('Hello', 'World', self::createOptions()));
    }

    public function testMalformedEndpoint()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not reach the push service: Malformed URL');

        self::createTransport()->send(new PushMessage('Hello', 'World', self::createOptions('https://push.example.net/push\\abc')));
    }

    public function testSendWithoutSubscription()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "Symfony\Component\Notifier\Bridge\WebPush\WebPushTransport" transport requires the push subscription of the recipient, pass it with an instance of "Symfony\Component\Notifier\Bridge\WebPush\WebPushOptions".');

        self::createTransport()->send(new PushMessage('Hello', 'World'));
    }

    public function testSendWithOptionsOfAnotherTransport()
    {
        $this->expectException(UnsupportedOptionsException::class);

        self::createTransport()->send(new PushMessage('Hello', 'World', $this->createStub(MessageOptionsInterface::class)));
    }

    #[DataProvider('invalidEndpointProvider')]
    public function testInvalidEndpoint(string $endpoint)
    {
        $client = new MockHttpClient();

        try {
            self::createTransport($client)->send(new PushMessage('Hello', 'World', self::createOptions($endpoint)));
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The endpoint of the push subscription must be an absolute "https" URL.', $e->getMessage());
        }

        $this->assertSame(0, $client->getRequestsCount());
    }

    public static function invalidEndpointProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'path' => ['/push/abc'];
        yield 'no scheme' => ['//push.example.net/push/abc'];
        yield 'no host' => ['https:push.example.net/push/abc'];
        yield 'no encryption' => ['http://push.example.net/push/abc'];
        yield 'credentials' => ['https://user:password@push.example.net/push/abc'];
        yield 'other scheme' => ['file:///etc/passwd'];
    }

    #[DataProvider('invalidSubscriptionKeysProvider')]
    public function testInvalidSubscriptionKeys(string $p256dh, string $auth)
    {
        $client = new MockHttpClient();

        try {
            self::createTransport($client)->send(new PushMessage('Hello', 'World', new WebPushOptions(self::ENDPOINT, $p256dh, $auth)));
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The keys of the push subscription are invalid.', $e->getMessage());
        }

        $this->assertSame(0, $client->getRequestsCount());
    }

    public static function invalidSubscriptionKeysProvider(): iterable
    {
        yield 'empty public key' => ['', self::AUTH];
        yield 'public key that is not encoded' => ['***', self::AUTH];
        yield 'public key that is too short' => [substr(self::P256DH, 0, -2), self::AUTH];
        yield 'public key that is too long' => [self::P256DH.'AAAA', self::AUTH];
        yield 'public key with another prefix' => ['C'.substr(self::P256DH, 1), self::AUTH];
        yield 'public key that is not on the curve' => [substr(self::P256DH, 0, -4).'AAAA', self::AUTH];
        yield 'empty secret' => [self::P256DH, ''];
        yield 'secret that is too short' => [self::P256DH, substr(self::AUTH, 0, -2)];
    }

    #[DataProvider('invalidVapidKeysProvider')]
    public function testInvalidVapidKeys(string $publicKey, string $privateKey)
    {
        $client = new MockHttpClient();

        try {
            self::createTransport($client, null, $publicKey, $privateKey)->send(new PushMessage('Hello', 'World', self::createOptions()));
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The VAPID keys are invalid or do not belong to the same pair.', $e->getMessage());
        }

        $this->assertSame(0, $client->getRequestsCount());
    }

    public static function invalidVapidKeysProvider(): iterable
    {
        yield 'swapped keys' => [self::PRIVATE_KEY, self::PUBLIC_KEY];
        yield 'keys of two pairs' => [self::P256DH, self::PRIVATE_KEY];
        yield 'private key that is not encoded' => [self::PUBLIC_KEY, '***'];
        yield 'private key that is zero' => [self::PUBLIC_KEY, str_repeat('A', 43)];
    }

    public function testLongestPayload()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->assertSame(4096, \strlen($options['body']));
            $this->assertSame(3993, \strlen(self::decrypt($options['body'])));

            return new MockResponse('', ['http_code' => 201]);
        });

        self::createTransport($client)->send(new PushMessage('', str_repeat('a', 3938), self::createOptions()));

        $this->expectException(LengthException::class);
        $this->expectExceptionMessage('The payload of a Web Push message must not exceed 3993 bytes, 3994 given.');

        self::createTransport($client)->send(new PushMessage('', str_repeat('a', 3939), self::createOptions()));
    }

    private static function createOptions(string $endpoint = self::ENDPOINT): WebPushOptions
    {
        return new WebPushOptions($endpoint, self::P256DH, self::AUTH);
    }

    private static function createClient(array &$authorizations): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$authorizations): MockResponse {
            $authorizations[] = substr($options['normalized_headers']['authorization'][0], \strlen('Authorization: '));

            return new MockResponse('', ['http_code' => 201]);
        });
    }

    private static function decrypt(string $body): string
    {
        $salt = substr($body, 0, 16);
        ['record' => $recordSize, 'key' => $keyLength] = unpack('Nrecord/Ckey', $body, 16);
        $senderKey = substr($body, 21, $keyLength);
        $record = substr($body, 21 + $keyLength);

        self::assertLessThanOrEqual($recordSize, \strlen($record));

        $secret = openssl_pkey_derive(
            openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'x' => substr($senderKey, 1, 32), 'y' => substr($senderKey, 33)]]),
            openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => self::base64UrlDecode(self::RECEIVER_PRIVATE_KEY)]])
        );
        $secret = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".self::base64UrlDecode(self::P256DH).$senderKey, self::base64UrlDecode(self::AUTH));
        $key = hash_hkdf('sha256', $secret, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $secret, 12, "Content-Encoding: nonce\0", $salt);

        $payload = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $key, \OPENSSL_RAW_DATA, $nonce, substr($record, -16));

        self::assertStringEndsWith("\x02", $payload);

        return substr($payload, 0, -1);
    }

    private static function verify(string $authorization, string $publicKey): array
    {
        self::assertSame(1, preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]{86}), k=([\w-]{87})$/D', $authorization, $matches));
        [, $header, $claims, $signature, $key] = $matches;

        self::assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode(self::base64UrlDecode($header), true, 512, \JSON_THROW_ON_ERROR));
        self::assertSame($publicKey, $key);

        $signature = array_map(static function (string $integer): string {
            $integer = ltrim($integer, "\0");
            $integer = (0x7F < \ord($integer[0]) ? "\0" : '').$integer;

            return "\x02".\chr(\strlen($integer)).$integer;
        }, str_split(self::base64UrlDecode($signature), 32));
        $signature = "\x30".\chr(\strlen($signature[0].$signature[1])).$signature[0].$signature[1];
        $key = self::base64UrlDecode($key);
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'x' => substr($key, 1, 32), 'y' => substr($key, 33)]]);

        self::assertSame(1, openssl_verify($header.'.'.$claims, $signature, $key, \OPENSSL_ALGO_SHA256));

        return json_decode(self::base64UrlDecode($claims), true, 512, \JSON_THROW_ON_ERROR);
    }

    private static function base64UrlDecode(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'));
    }
}
