<?php

namespace XeAgent;

/**
 * An answer to an app that isn't a result: `type` is for programs (unknown_app, pending, blocked, bad_request,
 * app_limit, no_capacity, provider_error, …), the message is for people.
 */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message, public readonly int $status = 400, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
