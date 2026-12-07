<?php
declare(strict_types=1);

namespace GembaTicket;

/** An error answer of the Catalog API (code = the API's error code, e.g. invalid_key, rate_limited). */
final class GembaTicketException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, $status);
    }
}
