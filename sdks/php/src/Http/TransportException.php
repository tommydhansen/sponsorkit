<?php

declare(strict_types=1);

namespace Sponsorkit\Http;

/** No HTTP response was received (connection refused, DNS failure, timeout, ...). */
final class TransportException extends \RuntimeException
{
}
