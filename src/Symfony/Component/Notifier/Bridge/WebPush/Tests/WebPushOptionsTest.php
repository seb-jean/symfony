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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\WebPush\Urgency;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushOptions;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;

final class WebPushOptionsTest extends TestCase
{
    public function testToArray()
    {
        $options = (new WebPushOptions('https://push.example.net/push/abc', 'public key', 'secret'))
            ->ttl(3600)
            ->urgency(Urgency::VeryLow)
            ->topic('conversation-12')
            ->notification(['navigate' => 'https://example.com/', 'icon' => 'https://example.com/icon.png']);

        $this->assertSame([
            'subscription' => [
                'endpoint' => 'https://push.example.net/push/abc',
                'keys' => ['p256dh' => 'public key', 'auth' => 'secret'],
            ],
            'ttl' => 3600,
            'urgency' => 'very-low',
            'topic' => 'conversation-12',
            'notification' => ['navigate' => 'https://example.com/', 'icon' => 'https://example.com/icon.png'],
        ], $options->toArray());
        $this->assertSame('https://push.example.net/push/abc', $options->getRecipientId());
    }

    public function testNegativeTtl()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The TTL of a Web Push message must be zero or more, "-1" given.');

        self::createOptions()->ttl(-1);
    }

    #[DataProvider('validTopicProvider')]
    public function testValidTopic(string $topic)
    {
        $this->assertSame($topic, self::createOptions()->topic($topic)->toArray()['topic']);
    }

    public static function validTopicProvider(): iterable
    {
        yield ['a'];
        yield ['Conversation_12-b'];
        yield [str_repeat('a', 32)];
    }

    #[DataProvider('invalidTopicProvider')]
    public function testInvalidTopic(string $topic)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The topic of a Web Push message must have 1 to 32 letters, digits, dashes or underscores, "%s" given.', $topic));

        self::createOptions()->topic($topic);
    }

    public static function invalidTopicProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 33)];
        yield 'other characters' => ['conversation:12'];
        yield 'accents' => ['été'];
        yield 'new line' => ["conversation\n"];
    }

    private static function createOptions(): WebPushOptions
    {
        return new WebPushOptions('https://push.example.net/push/abc', 'public key', 'secret');
    }
}
