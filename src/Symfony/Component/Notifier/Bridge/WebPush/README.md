Web Push Notifier
=================

Provides [Web Push](https://developer.mozilla.org/en-US/docs/Web/API/Push_API) integration for Symfony Notifier.
It sends push notifications to browsers, without an account on a third-party service.

DSN example
-----------

```
WEB_PUSH_DSN=webpush://PUBLIC_KEY:PRIVATE_KEY@default?subject=SUBJECT
```

where:
 - `PUBLIC_KEY` and `PRIVATE_KEY` are the VAPID keys that identify your application
 - `SUBJECT` is a `mailto:` or an `https:` URL where the push services can contact you

Run this script once to create the keys.
A subscription only works with the keys it was created with, so don't change them later.

```php
<?php

$key = openssl_pkey_get_details(openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]))['ec'];
$pad = fn (string $value): string => str_pad($value, 32, "\0", STR_PAD_LEFT);
$encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

echo 'PUBLIC_KEY: '.$encode("\x04".$pad($key['x']).$pad($key['y'])).PHP_EOL;
echo 'PRIVATE_KEY: '.$encode($pad($key['d'])).PHP_EOL;
```

Subscribing a Browser
---------------------

Ask the browser for a subscription when the user clicks on a button, then store it in your application:

```js
navigator.serviceWorker.register('/service-worker.js');

button.addEventListener('click', async () => {
    const registration = await navigator.serviceWorker.ready;
    const subscription = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: 'PUBLIC_KEY',
    });

    // {"endpoint": "https://...", "expirationTime": null, "keys": {"p256dh": "...", "auth": "..."}}
    await fetch('/push-subscriptions', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(subscription),
    });
});
```

Sending a Message
-----------------

Pass the subscription to the `WebPushOptions` class.
The subject and the content of the message are the title and the body of the notification.

```php
use Symfony\Component\Notifier\Bridge\WebPush\Urgency;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushOptions;
use Symfony\Component\Notifier\Message\PushMessage;

$message = new PushMessage('Your order was shipped', 'It arrives tomorrow.');

$options = (new WebPushOptions($endpoint, $p256dh, $auth))
    // How long to keep the message for a device that is offline, in seconds (default: 28 days)
    ->ttl(3600)
    // Whether a message can wait to save the battery of the device (default: Urgency::Normal)
    ->urgency(Urgency::High)
    // Replaces the previous message with the same topic if the device didn't receive it yet
    ->topic('order-42')
    ->notification([
        'navigate' => 'https://example.com/orders/42',
        'icon' => 'https://example.com/icon.png',
    ])
;

$message->options($options);

$texter->send($message);
```

The `notification()` method accepts all the other [members of the standard](https://www.w3.org/TR/push-api/#members).
The JSON document sent to the browser must not exceed 3993 bytes.

Displaying the Notification
---------------------------

Messages with a `navigate` member are [declarative push messages](https://www.w3.org/TR/push-api/#declarative-push-message).
The browsers that support them display the notification and open the URL on their own.
The other browsers need a service worker:

```js
// service-worker.js
self.addEventListener('push', (event) => {
    const { notification: { title, navigate, ...options } } = event.data.json();
    options.data = { ...options.data, navigate };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    event.waitUntil(clients.openWindow(event.notification.data.navigate));
});
```

To run your service worker in all the browsers, leave out `navigate` and pass the URL in the `data` member instead.

Removing Expired Subscriptions
------------------------------

The push service answers with the status code 404 or 410 when a subscription no longer exists.
Listen to the `FailedMessageEvent` to remove it from your application:

```php
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Notifier\Bridge\WebPush\WebPushOptions;
use Symfony\Component\Notifier\Event\FailedMessageEvent;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;

final class ExpiredSubscriptionListener
{
    #[AsEventListener]
    public function onFailedMessage(FailedMessageEvent $event): void
    {
        $message = $event->getMessage();
        $error = $event->getError();

        if (!$message->getOptions() instanceof WebPushOptions || !$error instanceof TransportExceptionInterface) {
            return;
        }

        if (in_array($error->getResponse()->getStatusCode(), [404, 410], true)) {
            $endpoint = $message->getRecipientId();
            // ...
        }
    }
}
```

Private Networks
----------------

Subscriptions come from the browsers, so an attacker can send the URL of one of your internal services as an endpoint.
For this reason, the transport never connects to a private network.
If your application uses an HTTP proxy with a private IP, allow this IP with the `allow_list` option of the DSN.
It accepts an IP, a subnet, or several of them with `allow_list[]=IP1&allow_list[]=IP2`.

Sponsor
-------

This package is looking for a [backer][1].

Help Symfony by [sponsoring][3] its development!

Resources
---------

 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)

[1]: https://symfony.com/backers
[3]: https://symfony.com/sponsor
