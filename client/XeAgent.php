<?php

namespace XeAgent\Client;

use Phpxe\Desktop\DesktopException;
use Phpxe\Desktop\LocalApi;

/**
 * xe-agent's client for PHP apps: copy this file into your app (it needs only acidtumbleweed/phpxe-desktop, which
 * every phpxe-desktop app has).
 *
 *     $ai = XeAgent::Connect('com.example.notes', 'Notes', [
 *         ['name' => 'summarize', 'label' => 'Summarize a note', 'effort' => 'low'],
 *         ['name' => 'rewrite', 'label' => 'Rewrite in another tone', 'effort' => 'high'],
 *     ], Desktop::DataDir() . '/xe-agent.key');
 *     if ($ai === null) { … xe-agent isn't running: hide the AI buttons … }
 *     $r = $ai->Ask('summarize', $noteText, ['system' => 'Summarize in two sentences.']);
 *     echo $r['text'];
 *
 * A task may say what it `needs` (abilities: 'vision' to send pictures, 'schema' for a set answer format, 'search' to search the web) and that it's
 * `costly`: then the person approves each request in xe-agent's own window, choosing its effort, and Ask() waits for
 * them (up to 5 minutes). Say what the request will do in `summary`: it's what they read there.
 *
 * The drive vault: VaultSave()/VaultLoad() keep things (a backup of the app's settings, say) in the encrypted vault on
 * the person's removable drive, shared by every xe app; the person types its password in xe-agent's window each time.
 * The app sees only its own items, never a password.
 *
 * Errors come as XeAgentError with the `type` programs act on: pending (the person hasn't allowed the app yet),
 * blocked, rejected (the person said no to this request), not_confirmed (nobody answered in time), app_limit /
 * no_capacity (try tomorrow: resets_at), bad_request, provider_error, unavailable; the vault's also not_found, no_drive,
 * drive_error, too_large.
 */
final class XeAgent
{
    public const ID = 'com.acidtumbleweed.xeagent';

    private function __construct(private LocalApi $api, private string $key, private array $hello, private string $keyFile)
    {
    }

    /**
     * Says hello (every start: it keeps the tasks current) and returns the connection, or null when xe-agent isn't
     * running. The key xe-agent gives the app is kept in $keyFile (0600). $group = a group the app suggests (once per
     * app; the person decides and supplies the key): {name, description?, limit_usd?, agents: [{model, effort, budget_usd}]}.
     */
    public static function Connect(string $app, string $name, array $tasks, string $keyFile, string $description = '', ?array $group = null): ?self
    {
        $api = LocalApi::Find(self::ID);
        if ($api === null)
            return null;
        $key = is_file($keyFile) ? trim((string)file_get_contents($keyFile)) : '';
        $hello = self::Call($api, 'POST', '/v1/hello', ['app' => $app, 'name' => $name, 'description' => $description, 'tasks' => $tasks] + ($group ? ['group' => $group] : []), $key);
        if (isset($hello['key']))
        {
            $key = $hello['key'];
            @mkdir(dirname($keyFile), 0700, true);
            file_put_contents($keyFile, $key);
            @chmod($keyFile, 0600);
        }
        return new self($api, $key, $hello, $keyFile);
    }

    /** allowed | pending | blocked, as of the hello. */
    public function Status(): string
    {
        return (string)$this->hello['status'];
    }

    /** Now: status, limit_reached, tasks (with the effort each runs at), levels (which have room), abilities, resets_at. */
    public function Check(): array
    {
        return self::Call($this->api, 'GET', '/v1/status', null, $this->key);
    }

    /**
     * Asks for $task. $prompt = the user's message (text), or a whole conversation (a list of {role, content}).
     * $opts: system, schema (a JSON schema: the answer comes back parsed in `data`), max_tokens, effort, strict, agent,
     * images (a list of file paths or ['media_type' => …, 'data' => base64] sent before the text), confirm (ask the
     * person first even if the task isn't costly), summary (what the person reads when asked: say what it will do),
     * cache (true: the same long system prompt comes again soon, as in a look-up loop or a chat: it's cached, and later
     * calls pay a tenth for it; a one-off pays a quarter more, so leave it off then), search (true, or the most
     * searches it may make, up to 10: the agent may look things up on the web; the pages come back in `sources`).
     * Pages and titles are other people's text: show them as text, and show the sources with the answer.
     * @return array text, data, sources (with search: [{url, title, age, cited}]), searches, stop (end | max_tokens | refusal), effort, stepped_down, agent, usage, cost_usd
     */
    public function Ask(string $task, string|array $prompt, array $opts = []): array
    {
        if (is_string($prompt))
        {
            $content = [];
            foreach ($opts['images'] ?? [] as $img)
                $content[] = self::Image($img);
            $content[] = ['type' => 'text', 'text' => $prompt];
            $messages = [['role' => 'user', 'content' => $content]];
        }
        else
            $messages = $prompt;
        unset($opts['images']);
        return self::Call($this->api, 'POST', '/v1/chat', ['task' => $task, 'messages' => $messages] + $opts, $this->key);
    }

    // region the drive vault

    /** The drives plugged in: [{path, name, writable, vault}]. */
    public function VaultDrives(): array
    {
        return self::Call($this->api, 'GET', '/v1/vault/drives', null, $this->key)['drives'] ?? [];
    }

    /** This app's items in the vaults plugged in (or on one drive): [{drive, drive_name, name, label, saved, bytes, locked}]. */
    public function VaultList(?string $drive = null): array
    {
        return self::Call($this->api, 'POST', '/v1/vault/list', $drive === null ? [] : ['drive' => $drive], $this->key)['items'] ?? [];
    }

    /**
     * Saves $data as this app's item $name (letters, digits, . _ -) in the vault on a drive. It waits while the person
     * picks the drive and types the vault's password in xe-agent's window (up to 5 minutes). $opts: label (what the
     * person reads), drive (a path from VaultDrives), protect (ask for a password of its own too).
     * @return array {drive, name, label, saved, bytes, locked}
     */
    public function VaultSave(string $name, string $data, array $opts = []): array
    {
        return self::Call($this->api, 'POST', '/v1/vault/save', ['name' => $name, 'data' => base64_encode($data)] + $opts, $this->key)['saved'];
    }

    /** Loads this app's item $name (the person opens the vault in xe-agent's window): {data, name, label, saved, bytes, locked, drive}. */
    public function VaultLoad(string $name, ?string $drive = null): array
    {
        $r = self::Call($this->api, 'POST', '/v1/vault/load', ['name' => $name] + ($drive === null ? [] : ['drive' => $drive]), $this->key);
        $r['data'] = base64_decode((string)($r['data'] ?? ''), true);
        if ($r['data'] === false)
            throw new XeAgentError('unavailable', 'xe-agent sent back something that isn\'t base64.');
        return $r;
    }

    // endregion

    private static function Image(string|array $img): array
    {
        if (is_array($img))
            return ['type' => 'image', 'media_type' => $img['media_type'], 'data' => $img['data']];
        $type = match (strtolower(pathinfo($img, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
            default => throw new XeAgentError('bad_request', 'Pictures are JPEG, PNG, GIF or WebP.'),
        };
        return ['type' => 'image', 'media_type' => $type, 'data' => base64_encode((string)file_get_contents($img))];
    }

    private static function Call(LocalApi $api, string $method, string $path, ?array $body, string $key): array
    {
        try
        {
            $data = $api->Request($method, $path, $body, 1800, ["X-Xe-Agent-Key: $key"]);
        }
        catch (DesktopException $e)
        {
            $err = is_array($e->answer) ? ($e->answer['error'] ?? null) : null;
            if (!is_array($err))
                throw new XeAgentError('unavailable', 'xe-agent didn\'t answer (is it still running?): ' . $e->getMessage());
            throw new XeAgentError((string)($err['type'] ?? 'error'), (string)($err['message'] ?? 'It failed.'), $err['resets_at'] ?? null);
        }
        if (!is_array($data))
            throw new XeAgentError('unavailable', 'xe-agent gave an answer that isn\'t JSON.');
        return $data;
    }
}

final class XeAgentError extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message, public readonly ?string $resetsAt = null)
    {
        parent::__construct($message);
    }
}
