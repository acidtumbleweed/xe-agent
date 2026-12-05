<?php

namespace XeAgent;

/**
 * Calls to the Claude API (Messages, raw HTTP: no Composer SDK in a desktop app). Always streamed, so long answers at
 * high effort never hit a request timeout; the stream is put back together into the finished message.
 *
 * Tests set $transport = fn(array $body, string $key): array{0: int, 1: string} (status, raw response: the SSE text
 * for a 200, else the JSON error).
 */
final class Claude
{
    public const URL = 'https://api.anthropic.com/v1/messages';
    public const VERSION = '2023-06-01';
    public static ?\Closure $transport = null;

    /**
     * Sends $body (without model/stream) as $model. @return array the finished message: content, stop_reason, usage.
     * Throws ProviderError with the API's answer when it fails.
     */
    public static function Send(string $key, string $model, array $body): array
    {
        $body = ['model' => $model] + $body + ['stream' => true];
        $body['stream'] = true;
        $sse = new Sse();
        if (self::$transport !== null)
        {
            [$status, $text] = (self::$transport)($body, $key);
            if ($status !== 200)
                throw ProviderError::FromResponse($status, $text);
            foreach (preg_split('/\r?\n/', $text) as $line)
                $sse->Line($line);
            return $sse->Finish();
        }

        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", [
                'Content-Type: application/json',
                'x-api-key: ' . $key,
                'anthropic-version: ' . self::VERSION,
                'User-Agent: xe-agent',
            ]),
            'content' => $json,
            'timeout' => 300, // between bytes: the stream sends pings while the model thinks
            'ignore_errors' => true,
        ]]);
        $f = @fopen(self::URL, 'rb', false, $context);
        if ($f === false)
            throw new ProviderError('connection', 'Can\'t reach api.anthropic.com (no connection?).', 0, true);
        $status = 0;
        foreach (stream_get_meta_data($f)['wrapper_data'] ?? [] as $h)
            if (is_string($h) && preg_match('~^HTTP/\S+ (\d{3})~', $h, $m))
                $status = (int)$m[1];
        if ($status !== 200)
        {
            $text = (string)stream_get_contents($f, 65536);
            fclose($f);
            throw ProviderError::FromResponse($status, $text);
        }
        while (($line = fgets($f)) !== false)
            $sse->Line(rtrim($line, "\r\n"));
        $timedOut = stream_get_meta_data($f)['timed_out'] ?? false;
        fclose($f);
        if ($timedOut)
            throw new ProviderError('timeout', 'The answer stopped coming (timed out).', 0, true);
        return $sse->Finish();
    }

    /** Checks a key without spending anything (the models list). null = fine, else why not. */
    public static function CheckKey(string $key): ?string
    {
        if (self::$transport !== null)
            return str_starts_with($key, 'sk-ant-') ? null : 'The key was refused.';
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "x-api-key: $key\r\nanthropic-version: " . self::VERSION . "\r\nUser-Agent: xe-agent",
            'timeout' => 20,
            'ignore_errors' => true,
        ]]);
        $text = @file_get_contents('https://api.anthropic.com/v1/models?limit=1', false, $context);
        if ($text === false)
            return 'Can\'t reach api.anthropic.com.';
        $status = 0;
        foreach ($http_response_header ?? [] as $h)
            if (preg_match('~^HTTP/\S+ (\d{3})~', $h, $m))
                $status = (int)$m[1];
        if ($status === 200)
            return null;
        return ProviderError::FromResponse($status, $text)->getMessage();
    }
}
