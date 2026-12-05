<?php

namespace XeAgent;

/**
 * Effort levels, lowest first. Every agent works at one level (its lane); a request asks for a level and, unless it's
 * strict, may be answered one or more levels lower when no agent at its own level has room.
 */
final class Effort
{
    public const LEVELS = ['low', 'medium', 'high', 'xhigh', 'max'];
    public const LABELS = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'xhigh' => 'Extra high', 'max' => 'Max'];
    public const DEFAULT = 'medium';
    /** max_tokens when an app doesn't say: room for thinking and the answer at that level. */
    public const MAX_TOKENS = ['low' => 4096, 'medium' => 8192, 'high' => 16000, 'xhigh' => 32000, 'max' => 64000];

    public static function Valid(mixed $e): bool
    {
        return is_string($e) && in_array($e, self::LEVELS, true);
    }

    public static function Rank(string $e): int
    {
        return (int)array_search($e, self::LEVELS, true);
    }

    /** $from and the levels below it, highest first; only $from when strict. @return list<string> */
    public static function Ladder(string $from, bool $strict): array
    {
        if ($strict)
            return [$from];
        return array_reverse(array_slice(self::LEVELS, 0, self::Rank($from) + 1));
    }
}
