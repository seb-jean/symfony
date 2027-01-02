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
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushOptions;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushTransportFactory;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;
use Symfony\Component\Notifier\Transport\Dsn;

final class WebPushTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    private const DSN = 'webpush://BABKr8SVDiUCXTu4wcev-CMNHsMayiL0CEdfb54vdikRAPPFxI4j1sjwYbl1ZM1lXMhCNkoECp30g9LTFzlVJl4:i7oY8DI9eVxyS8VVhjh6fyZqcykBDNKQ15OBtM8jxGQ@default?subject=mailto:push@example.com';

    public function createFactory(): WebPushTransportFactory
    {
        return new WebPushTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield ['webpush://default?subject=mailto:push@example.com', 'webpush://publicKey:privateKey@default?subject=mailto:push@example.com'];
        yield ['webpush://default?subject=https://example.com/contact', 'webpush://publicKey:privateKey@default?subject=https://example.com/contact'];
        yield ['webpush://default?subject=mailto:push@example.com', 'webpush://publicKey:privateKey@default?subject=mailto%3Apush%40example.com&allow_list=10.0.0.1'];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'webpush://publicKey:privateKey@default?subject=mailto:push@example.com'];
        yield [false, 'somethingElse://publicKey:privateKey@default?subject=mailto:push@example.com'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield 'missing public key' => ['webpush://default?subject=mailto:push@example.com'];
        yield 'missing private key' => ['webpush://publicKey@default?subject=mailto:push@example.com'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield 'missing subject' => ['webpush://publicKey:privateKey@default'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://publicKey:privateKey@default?subject=mailto:push@example.com'];
    }

    #[DataProvider('invalidSubjectProvider')]
    public function testInvalidSubject(string $subject)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "subject" option must be a "mailto:" or an "https:" URL.');

        $this->createFactory()->create(new Dsn('webpush://publicKey:privateKey@default?subject='.$subject));
    }

    public static function invalidSubjectProvider(): iterable
    {
        yield 'address without scheme' => ['push@example.com'];
        yield 'domain without scheme' => ['example.com'];
        yield 'other scheme' => ['http://example.com'];
    }

    #[DataProvider('privateEndpointProvider')]
    public function testPrivateNetworksAreBlocked(string $endpoint)
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 201]));
        $transport = (new WebPushTransportFactory(null, $client))->create(new Dsn(self::DSN));

        try {
            $transport->send(self::createMessage($endpoint));
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Could not reach the push service: ', $e->getMessage());
            $this->assertStringContainsString('is blocked for', $e->getMessage());
        }

        $this->assertSame(0, $client->getRequestsCount());
    }

    public static function privateEndpointProvider(): iterable
    {
        yield 'private network' => ['https://10.0.0.1/push/abc'];
        yield 'local host' => ['https://127.0.0.1/push/abc'];
        yield 'metadata of a cloud provider' => ['https://169.254.169.254/latest/meta-data/'];
        yield 'IPv6' => ['https://[::1]/push/abc'];
    }

    #[DataProvider('allowListProvider')]
    public function testAllowList(string $query)
    {
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 201]));
        $transport = (new WebPushTransportFactory(null, $client))->create(new Dsn(self::DSN.$query));

        $transport->send(self::createMessage('https://10.0.0.1/push/abc'));

        $this->assertSame(1, $client->getRequestsCount());
    }

    public static function allowListProvider(): iterable
    {
        yield 'IP' => ['&allow_list=10.0.0.1'];
        yield 'subnet' => ['&allow_list=10.0.0.0/8'];
        yield 'list' => ['&allow_list[]=192.168.0.0/16&allow_list[]=10.0.0.0/8'];
    }

    private static function createMessage(string $endpoint): PushMessage
    {
        return new PushMessage('Hello', 'World', new WebPushOptions($endpoint, 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'BTBZMqHH6r4Tts7J_aSIgg'));
    }
}
