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

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\Dsn;

final class WebPushTransportFactory extends AbstractTransportFactory
{
    public function create(#[\SensitiveParameter] Dsn $dsn): WebPushTransport
    {
        if ('webpush' !== $dsn->getScheme()) {
            throw new UnsupportedSchemeException($dsn, 'webpush', $this->getSupportedSchemes());
        }

        $publicKey = $this->getUser($dsn);
        $privateKey = $this->getPassword($dsn);

        if (!preg_match('/^(?:mailto|https):/', $subject = $dsn->getRequiredOption('subject'))) {
            throw new InvalidArgumentException('The "subject" option must be a "mailto:" or an "https:" URL.');
        }

        // The endpoints come from the browsers, so they must not give access to the private network
        $client = new NoPrivateNetworkHttpClient($this->client ?? HttpClient::create(), null, $dsn->getOption('allow_list', []));

        return new WebPushTransport($publicKey, $privateKey, $subject, $client, $this->dispatcher);
    }

    protected function getSupportedSchemes(): array
    {
        return ['webpush'];
    }
}
