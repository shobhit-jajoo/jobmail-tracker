<?php
declare(strict_types=1);

namespace App;

/**
 * Exception that is turned into a JSON error response with the given status code.
 * $extra is merged into the JSON body, e.g. ['code' => 'session_revoked'] so the frontend knows why.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
