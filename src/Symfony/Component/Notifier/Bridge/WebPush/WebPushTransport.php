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

use Psr\Clock\ClockInterface;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\LengthException;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @see https://datatracker.ietf.org/doc/html/rfc8030 The Web Push protocol
 * @see https://datatracker.ietf.org/doc/html/rfc8291 The encryption of the messages
 * @see https://datatracker.ietf.org/doc/html/rfc8292 The signature of the requests (VAPID)
 * @see https://www.w3.org/TR/push-api/#declarative-push-message The format of the messages
 */
final class WebPushTransport extends AbstractTransport
{
    protected const HOST = 'default';

    private const DEFAULT_TTL = 2419200;
    private const MAX_PAYLOAD_LENGTH = 3993;
    private const TOKEN_LIFETIME = 43200;
    private const MAX_TOKENS = 100;

    /** @var array<string, array{string, int}> */
    private array $authorizations = [];

    public function __construct(
        private readonly string $publicKey,
        #[\SensitiveParameter] private readonly string $privateKey,
        private readonly string $subject,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?ClockInterface $clock = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('webpush://%s?subject=%s', $this->getEndpoint(), $this->subject);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof PushMessage && (null === $message->getOptions() || $message->getOptions() instanceof WebPushOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof PushMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, PushMessage::class, $message);
        }

        if (null === $options = $message->getOptions()) {
            throw new LogicException(\sprintf('The "%s" transport requires the push subscription of the recipient, pass it with an instance of "%s".', __CLASS__, WebPushOptions::class));
        }

        if (!$options instanceof WebPushOptions) {
            throw new UnsupportedOptionsException(__CLASS__, WebPushOptions::class, $options);
        }

        $options = $options->toArray();
        $endpoint = $options['subscription']['endpoint'];
        $payload = json_encode([
            'web_push' => 8030,
            'notification' => [
                'title' => $message->getSubject(),
                'body' => $message->getContent(),
            ] + ($options['notification'] ?? []),
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        $headers = [
            'Authorization' => $this->getAuthorization(self::getOrigin($endpoint)),
            'Content-Encoding' => 'aes128gcm',
            'Content-Type' => 'application/octet-stream',
            'TTL' => $options['ttl'] ?? self::DEFAULT_TTL,
        ];

        if (isset($options['urgency'])) {
            $headers['Urgency'] = $options['urgency'];
        }

        if (isset($options['topic'])) {
            $headers['Topic'] = $options['topic'];
        }

        $body = self::encrypt($payload, $options['subscription']['keys']['p256dh'], $options['subscription']['keys']['auth']);
        $response = null;

        try {
            // Endpoints come from the browsers: they are not URI templates, and what they answer is not trusted
            $response = $this->client->request('POST', strtr($endpoint, ['{' => '%7B', '}' => '%7D']), [
                'headers' => $headers,
                'body' => $body,
                'max_redirects' => 0,
                'max_duration' => 30,
                'max_response_size' => 10000,
            ]);
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            $error = \sprintf('Could not reach the push service: %s', $e->getMessage());

            throw $response ? new TransportException($error, $response, 0, $e) : new RuntimeException($error, 0, $e);
        }

        if (300 <= $statusCode) {
            try {
                $error = trim($response->getContent(false));
            } catch (TransportExceptionInterface) {
                $error = '';
            }

            throw new TransportException(\sprintf('Unable to send the Web Push message: "%s" (code %d).', $error, $statusCode), $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);

        if (isset($response->getHeaders(false)['location'][0])) {
            $sentMessage->setMessageId($response->getHeaders(false)['location'][0]);
        }

        return $sentMessage;
    }

    private function getAuthorization(string $audience): string
    {
        $now = $this->clock?->now()->getTimestamp() ?? time();

        if (isset($this->authorizations[$audience]) && $now < $this->authorizations[$audience][1]) {
            return $this->authorizations[$audience][0];
        }

        $privateKey = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'd' => self::base64UrlDecode($this->privateKey)]]);

        // OpenSSL creates another key when the private key is invalid
        if (!$privateKey || self::getPublicKey($privateKey) !== self::base64UrlDecode($this->publicKey)) {
            throw new InvalidArgumentException('The VAPID keys are invalid or do not belong to the same pair.');
        }

        $token = self::base64UrlEncode('{"typ":"JWT","alg":"ES256"}').'.'.self::base64UrlEncode(json_encode([
            'aud' => $audience,
            'exp' => $now + self::TOKEN_LIFETIME,
            'sub' => $this->subject,
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));

        openssl_sign($token, $signature, $privateKey, \OPENSSL_ALGO_SHA256);

        // OpenSSL returns a DER sequence of two integers
        $length = \ord($signature[3]);
        $signature = self::pad(substr($signature, 4, $length)).self::pad(substr($signature, 6 + $length));

        if (self::MAX_TOKENS <= \count($this->authorizations)) {
            array_shift($this->authorizations);
        }

        $this->authorizations[$audience] = [
            \sprintf('vapid t=%s.%s, k=%s', $token, self::base64UrlEncode($signature), self::base64UrlEncode(self::getPublicKey($privateKey))),
            $now + self::TOKEN_LIFETIME - 3600,
        ];

        return $this->authorizations[$audience][0];
    }

    private static function getOrigin(string $endpoint): string
    {
        $url = parse_url($endpoint);

        if ('https' !== strtolower($url['scheme'] ?? '') || !isset($url['host']) || isset($url['user'])) {
            throw new InvalidArgumentException('The endpoint of the push subscription must be an absolute "https" URL.');
        }

        return 'https://'.strtolower($url['host']).(443 === ($url['port'] ?? 443) ? '' : ':'.$url['port']);
    }

    private static function encrypt(string $payload, string $p256dh, #[\SensitiveParameter] string $auth): string
    {
        if (self::MAX_PAYLOAD_LENGTH < \strlen($payload)) {
            throw new LengthException(\sprintf('The payload of a Web Push message must not exceed %d bytes, %d given.', self::MAX_PAYLOAD_LENGTH, \strlen($payload)));
        }

        $p256dh = self::base64UrlDecode($p256dh);
        $auth = self::base64UrlDecode($auth);

        if (65 !== \strlen($p256dh) || "\x04" !== $p256dh[0] || 16 !== \strlen($auth) || !$receiverKey = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1', 'x' => substr($p256dh, 1, 32), 'y' => substr($p256dh, 33)]])) {
            throw new InvalidArgumentException('The keys of the push subscription are invalid.');
        }

        $senderKey = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
        $senderPublicKey = self::getPublicKey($senderKey);
        $salt = random_bytes(16);

        $secret = hash_hkdf('sha256', openssl_pkey_derive($receiverKey, $senderKey), 32, "WebPush: info\0".$p256dh.$senderPublicKey, $auth);
        $key = hash_hkdf('sha256', $secret, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $secret, 12, "Content-Encoding: nonce\0", $salt);
        $record = openssl_encrypt($payload."\x02", 'aes-128-gcm', $key, \OPENSSL_RAW_DATA, $nonce, $tag).$tag;

        return $salt.pack('NC', 4096, 65).$senderPublicKey.$record;
    }

    private static function getPublicKey(\OpenSSLAsymmetricKey $key): string
    {
        ['x' => $x, 'y' => $y] = openssl_pkey_get_details($key)['ec'];

        return "\x04".self::pad($x).self::pad($y);
    }

    private static function pad(string $integer): string
    {
        return str_pad(ltrim($integer, "\0"), 32, "\0", \STR_PAD_LEFT);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/'), true) ?: '';
    }
}
