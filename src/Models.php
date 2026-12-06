<?php

namespace XeAgent;

/**
 * The models an agent can use, with Anthropic's prices in US dollars per million tokens (from the Claude API's
 * pricing; update them there). Costs are kept in micro-dollars (1 USD = 1,000,000).
 * Cache reads cost `read`; 5-minute cache writes 1.25× input. Haiku has a second rate card for long prompts.
 */
final class Models
{
    public const CLAUDE = [
        'claude-opus-5-5' => ['label' => 'Claude Opus 5.5', 'in' => 4.0, 'out' => 20.0, 'read' => 0.20, 'max_out' => 128000, 'abilities' => ['vision', 'schema']],
        'claude-sonnet-5-5' => ['label' => 'Claude Sonnet 5.5', 'in' => 2.0, 'out' => 10.0, 'read' => 0.10, 'max_out' => 128000, 'abilities' => ['vision', 'schema']],
        'claude-haiku-5-5' => ['label' => 'Claude Haiku 5.5', 'in' => 0.10, 'out' => 0.50, 'read' => 0.01, 'max_out' => 128000, 'abilities' => ['vision', 'schema'],
            'long' => ['over' => 100000, 'in' => 0.50, 'out' => 2.50, 'read' => 0.05]],
        'claude-fable-5-2' => ['label' => 'Claude Fable 5.2', 'in' => 8.0, 'out' => 40.0, 'read' => 0.20, 'max_out' => 128000, 'abilities' => ['vision', 'schema']],
    ];
    public const DEFAULT = 'claude-opus-5-5';

    /**
     * What a model can do besides reading and writing text. A task (or a request) that needs one only goes to agents
     * whose model has it: a request with pictures needs `vision`, one with a `schema` needs `schema`.
     */
    public const ABILITIES = ['vision' => 'Sees pictures', 'schema' => 'Answers in a set format (JSON)'];

    /** Tests: abilities per model instead of the table's. */
    public static array $abilitiesFor = [];

    /** @return list<string> */
    public static function Abilities(string $model): array
    {
        return self::$abilitiesFor[$model] ?? self::CLAUDE[$model]['abilities'] ?? [];
    }

    public static function Known(string $model): bool
    {
        return isset(self::CLAUDE[$model]);
    }

    /** @return array{in: float, out: float, read: float} the rates for a prompt of $promptTokens */
    public static function Rates(string $model, int $promptTokens = 0): array
    {
        $m = self::CLAUDE[$model] ?? self::CLAUDE[self::DEFAULT];
        if (isset($m['long']) && $promptTokens > $m['long']['over'])
            return $m['long'];
        return ['in' => $m['in'], 'out' => $m['out'], 'read' => $m['read']];
    }

    /** What a finished call cost, in micro-dollars (rounded up). input excludes the cache tokens, as the API counts. */
    public static function Cost(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0): int
    {
        $r = self::Rates($model, $input + $cacheRead + $cacheWrite);
        $usd = $input * $r['in'] + $cacheWrite * $r['in'] * 1.25 + $cacheRead * $r['read'] + $output * $r['out'];
        return (int)ceil($usd); // per million tokens × tokens = micro-dollars
    }

    /** The most a call can cost: $prompt tokens in, at most $maxOut out. */
    public static function Worst(string $model, int $prompt, int $maxOut): int
    {
        return self::Cost($model, $prompt, $maxOut);
    }
}
