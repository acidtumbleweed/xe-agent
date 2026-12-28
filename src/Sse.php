<?php

namespace XeAgent;

/** Puts a streamed Messages answer back together. */
final class Sse
{
    private ?string $event = null;
    private array $message = ['content' => [], 'stop_reason' => null, 'usage' => []];
    private array $json = [];
    private bool $done = false;

    public function Line(string $line): void
    {
        if ($line === '')
        {
            $this->event = null;
            return;
        }
        if (str_starts_with($line, 'event:'))
        {
            $this->event = trim(substr($line, 6));
            return;
        }
        if (!str_starts_with($line, 'data:'))
            return;
        $data = json_decode(trim(substr($line, 5)), true);
        if (!is_array($data))
            return;
        switch ($data['type'] ?? $this->event)
        {
            case 'message_start':
                $m = $data['message'] ?? [];
                $this->message['id'] = $m['id'] ?? null;
                $this->message['model'] = $m['model'] ?? null;
                $this->message['usage'] = $m['usage'] ?? [];
                break;
            case 'content_block_start':
                $this->message['content'][$data['index']] = $data['content_block'] ?? [];
                break;
            case 'content_block_delta':
                $i = $data['index'];
                $d = $data['delta'] ?? [];
                $block = &$this->message['content'][$i];
                match ($d['type'] ?? '') {
                    'text_delta' => $block['text'] = ($block['text'] ?? '') . ($d['text'] ?? ''),
                    'thinking_delta' => $block['thinking'] = ($block['thinking'] ?? '') . ($d['thinking'] ?? ''),
                    'signature_delta' => $block['signature'] = $d['signature'] ?? '',
                    'citations_delta' => $block['citations'][] = $d['citation'] ?? [],
                    'input_json_delta' => $this->json[$i] = ($this->json[$i] ?? '') . ($d['partial_json'] ?? ''),
                    default => null,
                };
                unset($block);
                break;
            case 'content_block_stop':
                $i = $data['index'];
                if (isset($this->json[$i]))
                    $this->message['content'][$i]['input'] = json_decode($this->json[$i], true) ?? [];
                break;
            case 'message_delta':
                $this->message['stop_reason'] = $data['delta']['stop_reason'] ?? $this->message['stop_reason'];
                foreach ($data['usage'] ?? [] as $k => $v)
                    if ($v !== null)
                        $this->message['usage'][$k] = $v;
                break;
            case 'message_stop':
                $this->done = true;
                break;
            case 'error':
                $e = $data['error'] ?? [];
                throw new ProviderError((string)($e['type'] ?? 'api_error'), (string)($e['message'] ?? 'The API stopped with an error.'), 0,
                    in_array($e['type'] ?? '', ['overloaded_error', 'api_error', 'rate_limit_error'], true));
        }
    }

    public function Finish(): array
    {
        if (!$this->done)
            throw new ProviderError('incomplete', 'The answer was cut short.', 0, true);
        ksort($this->message['content']);
        $this->message['content'] = array_values($this->message['content']);
        // Sent back as it came when a turn goes on (Claude::Turn): an empty input is {}, not [].
        foreach ($this->message['content'] as &$block)
            if (($block['input'] ?? null) === [])
                $block['input'] = new \stdClass();
        unset($block);
        return $this->message;
    }
}
