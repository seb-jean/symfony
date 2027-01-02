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

/**
 * Tells the push service which messages can wait, so that it doesn't wake up a device for nothing.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc8030#section-5.3
 */
enum Urgency: string
{
    case VeryLow = 'very-low';
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
}
