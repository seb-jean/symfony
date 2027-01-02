<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\WebPush;

use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Message\MessageOptionsInterface;

final class WebPushOptions implements MessageOptionsInterface
{
    private array $options;

    /**
     * The arguments are the values of the "PushSubscription" object that the browser of the recipient created.
     */
    public function __construct(string $endpoint, string $p256dh, #[\SensitiveParameter] string $auth)
    {
        $this->options = [
            'subscription' => [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => $p256dh, 'auth' => $auth],
            ],
        ];
    }

    public function toArray(): array
    {
        return $this->options;
    }

    public function getRecipientId(): ?string
    {
        return $this->options['subscription']['endpoint'];
    }

    /**
     * Sets how long the push service keeps the message for a device that is offline.
     *
     * @return $this
     */
    public function ttl(int $seconds): static
    {
        if (0 > $seconds) {
            throw new InvalidArgumentException(\sprintf('The TTL of a Web Push message must be zero or more, "%d" given.', $seconds));
        }

        $this->options['ttl'] = $seconds;

        return $this;
    }

    /**
     * @return $this
     */
    public function urgency(Urgency $urgency): static
    {
        $this->options['urgency'] = $urgency->value;

        return $this;
    }

    /**
     * Replaces the previous message with the same topic if the device didn't receive it yet.
     *
     * @return $this
     */
    public function topic(string $topic): static
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,32}$/D', $topic)) {
            throw new InvalidArgumentException(\sprintf('The topic of a Web Push message must have 1 to 32 letters, digits, dashes or underscores, "%s" given.', $topic));
        }

        $this->options['topic'] = $topic;

        return $this;
    }

    /**
     * Sets the members of the notification, except its title and its body, which are the subject and the content of the message.
     *
     * @param array{
     *     navigate?: string,
     *     icon?: string,
     *     badge?: string,
     *     image?: string,
     *     tag?: string,
     *     lang?: string,
     *     dir?: 'auto'|'ltr'|'rtl',
     *     timestamp?: int,
     *     renotify?: bool,
     *     silent?: bool,
     *     requireInteraction?: bool,
     *     data?: mixed,
     *     actions?: list<array{action: string, title: string, navigate: string, icon?: string}>,
     * } $notification
     *
     * @return $this
     *
     * @see https://www.w3.org/TR/push-api/#members
     */
    public function notification(array $notification): static
    {
        $this->options['notification'] = $notification;

        return $this;
    }
}
