<?php

namespace App\Exceptions;

use Exception;

class GeocodingException extends Exception
{
    public function __construct(string $message, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
