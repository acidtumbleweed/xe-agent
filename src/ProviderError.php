<?php

namespace XeAgent;

/** The provider said no. $retry = worth trying another agent (overloaded, rate limited, its side failed, no connection). */
final class ProviderError extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message, public readonly int $status = 0, public readonly bool $retry = false)
    {
        parent::__construct($message);
    }

    public static function FromResponse(int $status, string $text): self
    {
        $j = json_decode($text, true);
        $type = (string)($j['error']['type'] ?? 'http_' . $status);
        $message = (string)($j['error']['message'] ?? "The API answered $status.");
        $retry = $status === 429 || $status >= 500 || $status === 0;
        // A bad or revoked key, or no credit: this agent can't work, others may.
        $agentProblem = in_array($status, [401, 403], true) || ($status === 400 && stripos($message, 'credit balance') !== false);
        return new self($agentProblem ? 'agent_' . $type : $type, $message, $status, $retry || $agentProblem);
    }
}
