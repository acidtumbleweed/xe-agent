<?php

/*
 * xe-agent's tests: the real database in a temp folder, Claude answered by Claude::$transport. php tests/run.php
 */

use XeAgent\Agents;
use XeAgent\ApiError;
use XeAgent\Apps;
use XeAgent\Approvals;
use XeAgent\Claude;
use XeAgent\Clock;
use XeAgent\Db;
use XeAgent\Effort;
use XeAgent\Gateway;
use XeAgent\Models;
use XeAgent\Sse;
use XeAgent\Usage;
use XeAgent\Vault;
use XeAgent\VaultDesk;

require __DIR__ . '/../vendor/autoload.php';

// Forward slashes on Windows too: the fake /proc/mounts text below is split on spaces and reads \123 as an octal escape.
$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/xe-agent-test-' . getmypid();
@mkdir($tmp, 0700, true);
function rm_rf(string $path): void
{
    if (is_dir($path) && !is_link($path))
    {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $f)
            rm_rf("$path/$f");
        @rmdir($path);
    }
    else
        @unlink($path);
}
register_shutdown_function(fn() => rm_rf($tmp));
Clock::$zone = 'America/New_York';
Clock::$now = strtotime('2026-12-05 15:00:00 UTC');

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try
    {
        $fn();
        $passed++;
        echo "ok   $name\n";
    }
    catch (\Throwable $e)
    {
        $failed++;
        echo "FAIL $name\n     " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
function ok(bool $v, string $what = ''): void
{
    if (!$v)
        throw new \RuntimeException("not true: $what");
}
function same(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got)
        throw new \RuntimeException("$what\n     want " . json_encode($want) . "\n     got  " . json_encode($got));
}
function rejected(callable $fn, string $words): void
{
    try { $fn(); } catch (Throwable $e) { if (stripos($e->getMessage(), $words) !== false) { return; } throw new RuntimeException("Wrong error: " . $e->getMessage()); }
    throw new RuntimeException("Expected an error about $words");
}

function refused(callable $fn, string $type): ApiError
{
    try
    {
        $fn();
    }
    catch (ApiError $e)
    {
        same($type, $e->type, 'error type: ' . $e->getMessage());
        return $e;
    }
    throw new \RuntimeException("not refused (wanted $type)");
}

/** A fresh world: database, keys, gateway. */
function world(): Gateway
{
    global $tmp;
    static $n = 0;
    $n++;
    $db = new Db("$tmp/w$n/agent.sqlite");
    // Asking first by cost is off here: the tests of asking first switch it on.
    $db->SetSetting('confirm_over_micros', -1);
    return new Gateway($db, new Apps($db), new Agents($db, "$tmp/w$n/keys.json"), new Usage($db));
}

/** Claude's streamed answer for $text with these token counts. */
function sse(string $text, int $in = 100, int $out = 50, string $stop = 'end_turn'): string
{
    $e = fn($type, $data) => "event: $type\ndata: " . json_encode(['type' => $type] + $data) . "\n\n";
    return $e('message_start', ['message' => ['id' => 'msg_1', 'model' => 'x', 'usage' => ['input_tokens' => $in, 'output_tokens' => 1]]])
        . $e('content_block_start', ['index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']])
        . $e('content_block_delta', ['index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'hmm']])
        . $e('content_block_stop', ['index' => 0])
        . "event: ping\ndata: {\"type\": \"ping\"}\n\n"
        . $e('content_block_start', ['index' => 1, 'content_block' => ['type' => 'text', 'text' => '']])
        . $e('content_block_delta', ['index' => 1, 'delta' => ['type' => 'text_delta', 'text' => substr($text, 0, 3)]])
        . $e('content_block_delta', ['index' => 1, 'delta' => ['type' => 'text_delta', 'text' => substr($text, 3)]])
        . $e('content_block_stop', ['index' => 1])
        . $e('message_delta', ['delta' => ['stop_reason' => $stop], 'usage' => ['output_tokens' => $out]])
        . $e('message_stop', []);
}

/** Every call Claude got: [key, body]. */
$calls = [];
/** What Claude answers, per key: a callable(body) => [status, text], else a plain answer. */
$answers = [];
Claude::$transport = function (array $body, string $key) use (&$calls, &$answers) {
    $calls[] = [$key, $body];
    $a = $answers[$key] ?? null;
    return $a ? $a($body) : [200, sse('Hello there')];
};

function agent(Gateway $g, string $name, string $effort, float $budget, int $priority = 10, string $model = 'claude-opus-5-5', ?string $key = null): array
{
    return $g->agents->Save(['name' => $name, 'model' => $model, 'effort' => $effort, 'budget_usd' => $budget, 'priority' => $priority,
        'key' => $key ?? 'sk-ant-' . str_pad(strtolower(preg_replace('/\W/', '', $name)), 30, 'x')]);
}

/** An allowed app. */
function app(Gateway $g, string $slug = 'com.example.notes', array $tasks = []): array
{
    $hello = $g->Hello(['app' => $slug, 'name' => 'Notes', 'tasks' => $tasks], null);
    $app = $g->apps->ByKey($hello['key']);
    $g->apps->SetStatus($app['id'], 'allowed');
    return $g->apps->Get($app['id']) + ['key' => $hello['key']];
}

$ask = fn(string $text = 'Hi') => ['messages' => [['role' => 'user', 'content' => $text]]];

test('effort levels: the ladder steps down, strict stays', function () {
    same(['high', 'medium', 'low'], Effort::Ladder('high', false));
    same(['high'], Effort::Ladder('high', true));
    same(['low'], Effort::Ladder('low', false));
});

test('costs: per million tokens, cache reads and writes, Haiku\'s long prompts', function () {
    same(4_000_000 + 20_000_000, Models::Cost('claude-opus-5-5', 1_000_000, 1_000_000), 'Opus $4 + $20');
    same(200_000 + 5_000_000, Models::Cost('claude-opus-5-5', 0, 0, 1_000_000, 1_000_000), 'cache read $0.20, write 1.25 × $4');
    same(10 + 50, Models::Cost('claude-haiku-5-5', 100, 100), 'Haiku short');
    same((int)ceil(200_000 * 0.5 + 100 * 2.5), Models::Cost('claude-haiku-5-5', 200_000, 100), 'Haiku long rate card');
});

test('the stream is put back together', function () {
    $s = new Sse();
    foreach (explode("\n", sse('Hello there', 120, 60)) as $line)
        $s->Line($line);
    $m = $s->Finish();
    same('Hello there', $m['content'][1]['text']);
    same('hmm', $m['content'][0]['thinking']);
    same(['input_tokens' => 120, 'output_tokens' => 60], $m['usage']);
    same('end_turn', $m['stop_reason']);
    $cut = new Sse();
    foreach (array_slice(explode("\n", sse('x')), 0, 10) as $line)
        $cut->Line($line);
    try { $cut->Finish(); $threw = false; } catch (\XeAgent\ProviderError $e) { $threw = $e->retry; }
    ok($threw, 'a cut stream is an error worth retrying');
});

test('hello: a new app waits, gets a key, and its tasks are kept', function () use ($ask) {
    $g = world();
    agent($g, 'Opus high', 'high', 5);
    $h = $g->Hello(['app' => 'com.example.notes', 'name' => 'Notes', 'tasks' => [['name' => 'summarize', 'effort' => 'low'], ['name' => 'rewrite', 'effort' => 'high', 'strict' => true]]], null);
    same('pending', $h['status']);
    ok(str_starts_with($h['key'], 'xa_') && $h['new'], 'a key');
    same([['name' => 'rewrite', 'effort' => 'high', 'strict' => true, 'changed' => false], ['name' => 'summarize', 'effort' => 'low', 'strict' => false, 'changed' => false]], $h['tasks']);
    $app = $g->apps->ByKey($h['key']);
    refused(fn() => $g->Chat($app, ['task' => 'summarize'] + $ask()), 'pending');
    $again = $g->Hello(['app' => 'com.example.notes', 'name' => 'Notes 2'], $h['key']);
    ok(!isset($again['key']) && !$again['new'], 'with its key: no new key');
    same('Notes 2', $g->apps->Get($app['id'])['name']);
    $g->apps->SetStatus($app['id'], 'allowed');
    $taken = $g->Hello(['app' => 'com.example.notes', 'name' => 'Imposter'], null);
    ok(isset($taken['key']) && $taken['status'] === 'pending', 'without the key: a new key, and it waits again');
    same(null, $g->apps->ByKey($h['key']), 'the old key stops working');
    $g->apps->SetStatus($app['id'], 'blocked');
    same('blocked', $g->Hello(['app' => 'com.example.notes', 'name' => 'Notes'], null)['status'], 'a blocked app stays blocked');
    refused(fn() => $g->Hello(['app' => 'bad id!', 'name' => 'x'], null), 'bad_request');
});

test('chat: cache puts a breakpoint on the system prompt and caches the conversation; off by default', function () use (&$calls, $ask) {
    $g = world();
    $calls = [];
    agent($g, 'Opus', 'high', 5, 10, 'claude-opus-5-5', 'sk-ant-aaaaaaaaaaaaaaaaaaaaaaaaaaaa');
    $app = app($g, 'com.example.notes', [['name' => 'rewrite', 'effort' => 'high']]);
    $g->Chat($app, ['task' => 'rewrite', 'system' => 'Long rules.', 'cache' => true] + $ask());
    $body = $calls[0][1];
    same([['type' => 'text', 'text' => 'Long rules.', 'cache_control' => ['type' => 'ephemeral']]], $body['system']);
    same(['type' => 'ephemeral'], $body['cache_control']);
    $calls = [];
    $g->Chat($app, ['task' => 'rewrite', 'system' => 'Long rules.'] + $ask());
    same('Long rules.', $calls[0][1]['system']);
    ok(!isset($calls[0][1]['cache_control']));
});

test('chat: the request goes to the agent at its level, with its model and effort', function () use (&$calls, $ask) {
    $g = world();
    $calls = [];
    agent($g, 'Opus low', 'low', 5, 10, 'claude-opus-5-5', 'sk-ant-low-aaaaaaaaaaaaaaaaaaaaaaa');
    agent($g, 'Opus high', 'high', 5, 10, 'claude-opus-5-5', 'sk-ant-high-aaaaaaaaaaaaaaaaaaaaaa');
    $app = app($g, 'com.example.notes', [['name' => 'rewrite', 'effort' => 'high']]);
    $r = $g->Chat($app, ['task' => 'rewrite', 'system' => 'Be brief.'] + $ask());
    same('Hello there', $r['text']);
    same('end', $r['stop']);
    same('Opus high', $r['agent']);
    same('high', $r['effort']);
    ok(!$r['stepped_down']);
    [$key, $body] = $calls[0];
    same('sk-ant-high-aaaaaaaaaaaaaaaaaaaaaa', $key);
    same('claude-opus-5-5', $body['model']);
    same(['effort' => 'high'], $body['output_config']);
    same(['type' => 'adaptive'], $body['thinking']);
    same(16000, $body['max_tokens'], 'the level\'s default room');
    same('Be brief.', $body['system']);
    same(true, $body['stream']);
    same(round(Models::Cost('claude-opus-5-5', 100, 50) / 1e6, 6), $r['cost_usd']);
    $row = $g->usage->Recent(1)[0];
    same(['ok', Models::Cost('claude-opus-5-5', 100, 50), 'rewrite', 'high'], [$row['status'], $row['cost_micros'], $row['task'], $row['effort']]);
});

test('effort: the person\'s choice beats the request, the request beats the app\'s default', function () use (&$calls, $ask) {
    $g = world();
    foreach (Effort::LEVELS as $level)
        agent($g, "Opus $level", $level, 5);
    $app = app($g, 'com.example.notes', [['name' => 'caption', 'effort' => 'medium']]);
    same('medium', $g->Chat($app, ['task' => 'caption'] + $ask())['effort'], 'the app\'s default');
    same('xhigh', $g->Chat($app, ['task' => 'caption', 'effort' => 'xhigh'] + $ask())['effort'], 'the request\'s');
    $task = $g->apps->Task($app['id'], 'caption');
    $g->apps->SetTask($task['id'], 'low', null, null);
    same('low', $g->Chat($app, ['task' => 'caption', 'effort' => 'xhigh'] + $ask())['effort'], 'the person\'s');
    same('high', $g->Chat($app, ['task' => 'new-task', 'effort' => 'high'] + $ask())['effort'], 'an undeclared task is added');
    same('high', $g->apps->Task($app['id'], 'new-task')['app_effort']);
    refused(fn() => $g->Chat($app, ['task' => 'caption', 'effort' => 'huge'] + $ask()), 'bad_request');
});

test('lanes: priority first, then a level down; strict never steps down', function () use (&$answers, $ask) {
    $g = world();
    agent($g, 'High A', 'high', 0.40, 20);
    agent($g, 'High B', 'high', 0.40, 10);
    agent($g, 'Medium', 'medium', 5);
    $app = app($g);
    $g->apps->SetLimits($app['id'], 0, 0);
    $app = $g->apps->Get($app['id']);
    same('High B', $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask())['agent'], 'lower priority number first');
    // A high call can cost up to 16000 × $20/M = $0.32: B has $0.40 − one call's cost, so the next goes to A…
    $r = $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask());
    same('High B', $r['agent'], 'B still has room for the worst case');
    // Spend B's budget down.
    $g->db->Exec("UPDATE requests SET cost_micros = 300000 WHERE agent_name = 'High B'");
    same('High A', $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask())['agent'], 'B is full: A');
    $g->db->Exec("UPDATE requests SET cost_micros = 300000 WHERE agent_name = 'High A'");
    $r = $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask());
    same(['Medium', 'medium', true], [$r['agent'], $r['effort'], $r['stepped_down']], 'both full: a level down');
    $e = refused(fn() => $g->Chat($app, ['task' => 't', 'effort' => 'high', 'strict' => true] + $ask()), 'no_capacity');
    ok(str_contains($e->getMessage(), 'High B has $0.'), 'says why: ' . $e->getMessage());
    same(503, $e->status);
    refused(fn() => $g->Chat($app, ['task' => 't', 'effort' => 'xhigh', 'strict' => true] + $ask()), 'no_capacity');
    same('Medium', $g->Chat($app, ['task' => 't', 'effort' => 'max'] + $ask())['agent'], 'max steps down past empty levels');
    // max_tokens decides the worst case: a small answer still fits A.
    same('High A', $g->Chat($app, ['task' => 't', 'effort' => 'high', 'max_tokens' => 2000] + $ask())['agent'], 'a smaller max_tokens fits');
});

test('pinned agents: the person\'s pin, or the request\'s agent by name', function () use ($ask) {
    $g = world();
    agent($g, 'Opus high', 'high', 5);
    $sonnet = agent($g, 'Sonnet low', 'low', 5, 10, 'claude-sonnet-5-5');
    $app = app($g);
    same('Sonnet low', $g->Chat($app, ['task' => 't', 'effort' => 'high', 'agent' => 'sonnet low'] + $ask())['agent'], 'by name');
    refused(fn() => $g->Chat($app, ['task' => 't', 'agent' => 'Nobody'] + $ask()), 'bad_request');
    $task = $g->apps->Task($app['id'], 't');
    $g->apps->SetTask($task['id'], null, null, $sonnet['id']);
    same('Sonnet low', $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask())['agent'], 'the pin');
    $g->agents->SetEnabled($sonnet['id'], false);
    refused(fn() => $g->Chat($app, ['task' => 't'] + $ask()), 'no_capacity');
});

test('app limits: spending and requests per day, refused before anything is sent', function () use (&$calls, $ask) {
    $g = world();
    agent($g, 'Haiku', 'low', 5, 10, 'claude-haiku-5-5');
    $app = app($g);
    $g->apps->SetLimits($app['id'], '0.01', 2);
    $app = $g->apps->Get($app['id']);
    $g->Chat($app, ['task' => 't', 'effort' => 'low'] + $ask());
    $g->Chat($app, ['task' => 't', 'effort' => 'low'] + $ask());
    $n = count($calls);
    $e = refused(fn() => $g->Chat($app, ['task' => 't', 'effort' => 'low'] + $ask()), 'app_limit');
    same(429, $e->status);
    same($n, count($calls), 'nothing sent');
    same('refused', $g->usage->Recent(1)[0]['status'], 'the refusal is in the activity');
    $g->apps->SetLimits($app['id'], '0.000001', 0);
    $app = $g->apps->Get($app['id']);
    refused(fn() => $g->Chat($app, ['task' => 't', 'effort' => 'low'] + $ask()), 'app_limit');
    $status = $g->Status($app);
    ok($status['limit_reached'], 'status says so');
    same(true, $status['levels']['low']);
    same(false, $status['levels']['high']);
});

test('a running call holds money: two at once can\'t overspend', function () use ($ask) {
    $g = world();
    $a = agent($g, 'Opus high', 'high', 0.50);
    $app = app($g);
    // A call that's out: it holds its worst case.
    $g->db->Exec("INSERT INTO requests (app_id, task, agent_id, agent_name, model, asked_effort, effort, status, reserved_micros, day, started_at) VALUES (?, 't', ?, 'Opus high', 'claude-opus-5-5', 'high', 'high', 'running', 320000, ?, ?)",
        [$app['id'], $a['id'], Clock::Today(), Clock::Stamp()]);
    refused(fn() => $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask()), 'no_capacity');
    // A worker that died hours ago stops holding it.
    $g->db->Exec("UPDATE requests SET started_at = ? WHERE status = 'running'", [Clock::Stamp(Clock::Now() - 3 * 3600)]);
    same('Opus high', $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask())['agent']);
});

test('budgets start again at local midnight', function () use ($ask) {
    $g = world();
    agent($g, 'Opus high', 'high', 0.50);
    $app = app($g);
    $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask());
    $g->db->Exec("UPDATE requests SET cost_micros = 490000");
    refused(fn() => $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask()), 'no_capacity');
    $save = Clock::$now;
    Clock::$now = Clock::Midnight() + 60;
    same('Opus high', $g->Chat($app, ['task' => 't', 'effort' => 'high'] + $ask())['agent']);
    same(2, count($g->usage->Days(2, 'app_id', $app['id'])));
    Clock::$now = $save;
});

test('failover: an overloaded or broken agent hands over; a bad request doesn\'t', function () use (&$answers, &$calls, $ask) {
    $g = world();
    $a = agent($g, 'First', 'medium', 5, 10, 'claude-opus-5-5', 'sk-ant-first-aaaaaaaaaaaaaaaaaaaaa');
    agent($g, 'Second', 'medium', 5, 20, 'claude-sonnet-5-5', 'sk-ant-second-aaaaaaaaaaaaaaaaaaaa');
    $app = app($g);
    $answers['sk-ant-first-aaaaaaaaaaaaaaaaaaaaa'] = fn() => [529, '{"type":"error","error":{"type":"overloaded_error","message":"Overloaded"}}'];
    same('Second', $g->Chat($app, ['task' => 't'] + $ask())['agent'], 'overloaded → the next');
    $answers['sk-ant-first-aaaaaaaaaaaaaaaaaaaaa'] = fn() => [401, '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'];
    same('Second', $g->Chat($app, ['task' => 't'] + $ask())['agent'], 'a bad key → the next');
    same('invalid x-api-key', $g->agents->Get($a['id'])['last_error'], 'the agent shows the problem');
    $answers['sk-ant-first-aaaaaaaaaaaaaaaaaaaaa'] = fn() => [400, '{"type":"error","error":{"type":"invalid_request_error","message":"bad image"}}'];
    $n = count($calls);
    $e = refused(fn() => $g->Chat($app, ['task' => 't'] + $ask()), 'bad_request');
    same($n + 1, count($calls), 'not tried twice');
    same(422, $e->status);
    $answers = [];
    $g->Chat($app, ['task' => 't'] + $ask());
    same(null, $g->agents->Get($a['id'])['last_error'], 'cleared once it works');
});

test('structured answers, refusals, pictures, and what apps must send', function () use (&$answers, &$calls, $ask) {
    $g = world();
    agent($g, 'Opus', 'medium', 5, 10, 'claude-opus-5-5', 'sk-ant-opus-aaaaaaaaaaaaaaaaaaaaaaa');
    $app = app($g);
    $answers['sk-ant-opus-aaaaaaaaaaaaaaaaaaaaaaa'] = fn() => [200, sse('{"title":"Hi"}')];
    $schema = ['type' => 'object', 'properties' => ['title' => ['type' => 'string']], 'required' => ['title'], 'additionalProperties' => false];
    $r = $g->Chat($app, ['task' => 't', 'schema' => $schema] + $ask());
    same(['title' => 'Hi'], $r['data']);
    same(['type' => 'json_schema', 'schema' => $schema], end($calls)[1]['output_config']['format']);
    $answers['sk-ant-opus-aaaaaaaaaaaaaaaaaaaaaaa'] = fn() => [200, sse('', 10, 0, 'refusal')];
    same(['', 'refusal'], [($r = $g->Chat($app, ['task' => 't'] + $ask()))['text'], $r['stop']]);
    $answers = [];
    $png = base64_encode(str_repeat('x', 300000));
    $g->Chat($app, ['task' => 't', 'messages' => [['role' => 'user', 'content' => [['type' => 'image', 'media_type' => 'image/png', 'data' => $png], ['type' => 'text', 'text' => 'What is this?']]]]]);
    same(['type' => 'base64', 'media_type' => 'image/png', 'data' => $png], end($calls)[1]['messages'][0]['content'][0]['source']);
    ok(Gateway::EstimateTokens(Gateway::Body(['messages' => [['role' => 'user', 'content' => [['type' => 'image', 'media_type' => 'image/png', 'data' => $png]]]]])) < 3000, 'a picture counts as ~2000 tokens, not its bytes');
    refused(fn() => $g->Chat($app, ['task' => 't', 'messages' => [['role' => 'assistant', 'content' => 'x']]]), 'bad_request');
    refused(fn() => $g->Chat($app, ['task' => 't', 'messages' => [['role' => 'user', 'content' => [['type' => 'image', 'media_type' => 'image/bmp', 'data' => 'AA==']]]]]), 'bad_request');
    refused(fn() => $g->Chat($app, ['task' => 'Bad Name'] + $ask()), 'bad_request');
    refused(fn() => $g->Chat($app, ['task' => 't', 'schema' => ['type' => 'string']] + $ask()), 'bad_request');
});

/** A streamed answer made of whole blocks (text streams as deltas, its citations too). */
function sseBlocks(array $blocks, array $usage, string $stop = 'end_turn'): string
{
    $e = fn($type, $data) => "event: $type\ndata: " . json_encode(['type' => $type] + $data) . "\n\n";
    $out = $e('message_start', ['message' => ['id' => 'msg_1', 'model' => 'x', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]]);
    foreach ($blocks as $i => $b)
    {
        $deltas = [];
        if ($b['type'] === 'text')
        {
            $deltas = [['type' => 'text_delta', 'text' => $b['text']], ...array_map(fn($c) => ['type' => 'citations_delta', 'citation' => $c], $b['citations'] ?? [])];
            $b = ['type' => 'text', 'text' => ''];
        }
        elseif ($b['type'] === 'server_tool_use' && $b['input'])
        {
            $deltas = [['type' => 'input_json_delta', 'partial_json' => json_encode($b['input'])]];
            $b['input'] = (object)[];
        }
        $out .= $e('content_block_start', ['index' => $i, 'content_block' => $b]);
        foreach ($deltas as $d)
            $out .= $e('content_block_delta', ['index' => $i, 'delta' => $d]);
        $out .= $e('content_block_stop', ['index' => $i]);
    }
    return $out . $e('message_delta', ['delta' => ['stop_reason' => $stop], 'usage' => $usage]) . $e('message_stop', []);
}
$use = fn(string $id, array $input = ['query' => 'q']) => ['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_search', 'input' => $input];
$found = fn(string $id, array $list) => ['type' => 'web_search_tool_result', 'tool_use_id' => $id, 'content' => $list];
$page = fn(string $url, string $title = 'T') => ['type' => 'web_search_result', 'url' => $url, 'title' => $title, 'encrypted_content' => 'e', 'page_age' => null];

test('web search: the tool is sent, sources come back (cited first, only web pages), searches cost money', function () use (&$answers, &$calls, $ask, $use, $found, $page) {
    $g = world();
    $a = agent($g, 'Search', 'medium', 5);
    $app = app($g);
    $key = $g->agents->Key($a['id']);
    $answers[$key] = fn() => [200, sseBlocks([['type' => 'text', 'text' => 'Let me look.'], $use('1'),
        $found('1', [$page('https://a.example/x', 'A'), $page('javascript:alert(1)'), $page('https://b.example/y', '<b>B</b>'), $page('https://a.example/x', 'A')]),
        $use('2'), ['type' => 'web_search_tool_result', 'tool_use_id' => '2', 'content' => ['type' => 'web_search_tool_result_error', 'error_code' => 'unavailable']],
        ['type' => 'text', 'text' => 'It is '], ['type' => 'text', 'text' => 'fine.', 'citations' => [['type' => 'web_search_result_location', 'url' => 'https://b.example/y', 'title' => 'B', 'cited_text' => 'c']]]],
        ['input_tokens' => 9000, 'output_tokens' => 300, 'server_tool_use' => ['web_search_requests' => 1]])];
    $r = $g->Chat($app, ['task' => 't', 'search' => true] + $ask());
    same([['type' => 'web_search_20260318', 'name' => 'web_search', 'max_uses' => 3, 'allowed_callers' => ['direct']]], end($calls)[1]['tools']);
    same('It is fine.', $r['text'], 'without the words before the search');
    same([['https://b.example/y', true], ['https://a.example/x', false]], array_map(fn($s) => [$s['url'], $s['cited']], $r['sources']));
    same([1, 0.052], [$r['searches'], $r['cost_usd']], '9,000 in + 300 out + one search');
    same([1, 52000], [$g->usage->Recent(1)[0]['searches'], $g->usage->Recent(1)[0]['cost_micros']]);
    $r = $g->Chat($app, ['task' => 't'] + $ask());
    ok(!isset(end($calls)[1]['tools']) && !isset($r['sources']), 'no search unless it\'s asked for');
    $g->Chat($app, ['task' => 't', 'search' => 4] + $ask());
    same(4, end($calls)[1]['tools'][0]['max_uses']);
    foreach ([11, -1, 'yes', ['max' => 2]] as $bad)
        refused(fn() => $g->Chat($app, ['task' => 't', 'search' => $bad] + $ask()), 'bad_request');
});

test('web search: with a schema the answer is the last text', function () use (&$answers, $ask, $use, $found, $page) {
    $g = world();
    $a = agent($g, 'Search JSON', 'medium', 5);
    $answers[$g->agents->Key($a['id'])] = fn() => [200, sseBlocks([['type' => 'text', 'text' => '{"title":'], $use('1'), $found('1', [$page('https://a.example/')]), ['type' => 'text', 'text' => 'So:'], ['type' => 'text', 'text' => '{"title":"x"}']],
        ['input_tokens' => 10, 'output_tokens' => 10, 'server_tool_use' => ['web_search_requests' => 1]])];
    $r = $g->Chat(app($g), ['task' => 't', 'search' => 1, 'schema' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]] + $ask());
    same([['title' => 'x'], 'https://a.example/'], [$r['data'], $r['sources'][0]['url']]);
});

test('web search: a paused turn goes on with what came, and every part is paid', function () use (&$answers, &$calls, $ask, $use, $found, $page) {
    $g = world();
    $a = agent($g, 'Pausing', 'medium', 5);
    $app = app($g);
    $key = $g->agents->Key($a['id']);
    $n = 0;
    $part = ['input_tokens' => 1000, 'output_tokens' => 100, 'server_tool_use' => ['web_search_requests' => 1]];
    $first = [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], $use('1'), $found('1', [$page('https://a.example/')]), $use('2', [])];
    $answers[$key] = function () use (&$n, $first, $part, $found, $page) {
        return [200, $n++ === 0 ? sseBlocks($first, $part, 'pause_turn') : sseBlocks([$found('2', [$page('https://b.example/')]), ['type' => 'text', 'text' => 'Done.']], $part)];
    };
    $r = $g->Chat($app, ['task' => 't', 'search' => true, 'max_tokens' => 2000] + $ask());
    same(['Done.', 'end', 2, 2, 0.032], [$r['text'], $r['stop'], $r['searches'], count($r['sources']), $r['cost_usd']]);
    $again = end($calls)[1];
    same([2, 'assistant', 1900], [count($again['messages']), $again['messages'][1]['role'], $again['max_tokens']]);
    same(json_encode(array_replace($first, [3 => ['input' => (object)[]] + $first[3]])[3]['input']), json_encode($again['messages'][1]['content'][3]['input']), 'an empty input stays {}');
    same(array_slice($first, 0, 3), array_slice($again['messages'][1]['content'], 0, 3), 'unchanged');

    // It never ends: given up after RESUMES, and what it cost is counted.
    $count = count($calls);
    $answers[$key] = fn() => [200, sseBlocks([$use('1')], $part, 'pause_turn')];
    same('max_tokens', $g->Chat($app, ['task' => 't', 'search' => true] + $ask())['stop']);
    same(Claude::RESUMES + 1, count($calls) - $count);

    // It breaks after a part that came: that part is paid all the same.
    $n = 0;
    $before = $g->usage->Today('agent_id', $a['id'])['spent'];
    $answers[$key] = function () use (&$n, $use, $part) {
        return $n++ === 0 ? [200, sseBlocks([$use('1')], $part, 'pause_turn')] : [400, '{"error":{"type":"invalid_request_error","message":"no"}}'];
    };
    refused(fn() => $g->Chat($app, ['task' => 't', 'search' => true] + $ask()), 'bad_request');
    same(16000, $g->usage->Today('agent_id', $a['id'])['spent'] - $before);
});

test('web search: held before it\'s sent, said in the approval, and another agent when a key can\'t search', function () use (&$answers, &$calls, $ask) {
    $prompt = 500;
    same(Models::Cost('claude-opus-5-5', 4 * $prompt + 60000, 1000) + 30000, Models::Worst('claude-opus-5-5', $prompt, 1000, 3));
    same(Models::Cost('claude-opus-5-5', $prompt, 1000), Models::Worst('claude-opus-5-5', $prompt, 1000));
    $g = world();
    $g->db->SetSetting('confirm_over_micros', 100000);
    $a = agent($g, 'No search', 'medium', 5, 1);
    $b = agent($g, 'Can search', 'medium', 5, 2);
    $app = app($g);
    $asked = [];
    $g->whileWaiting = function (int $id) use ($g, &$asked) {
        $asked[] = $g->approvals->Get($id)['searches'];
        $g->approvals->Decide($id, true, 'medium');
    };
    $answers[$g->agents->Key($a['id'])] = fn() => [400, '{"error":{"type":"invalid_request_error","message":"Web search is not enabled for this organization."}}'];
    $r = $g->Chat($app, ['task' => 't', 'search' => 2, 'max_tokens' => 1000] + $ask());
    same([[2], 'Can search'], [$asked, $r['agent']], 'asked by what searches could cost');
    $g->Chat($app, ['task' => 't', 'max_tokens' => 1000] + $ask());
    same(1, count($asked), 'the same without searches is under the limit');
    Models::$abilitiesFor = ['claude-opus-5-5' => ['schema']];
    try { ok(str_contains(refused(fn() => $g->Chat($app, ['task' => 't', 'search' => 1] + $ask()), 'no_capacity')->getMessage(), 'search the web')); }
    finally { Models::$abilitiesFor = []; }
});

test('agents: keys stay in a private file, never in the database or the list', function () {
    global $tmp;
    $g = world();
    $a = agent($g, 'Opus', 'high', 2, 10, 'claude-opus-5-5', 'sk-ant-secret-key-aaaaaaaaaaaaaaaaaa');
    same('aaaa', $a['key_hint']);
    ok(!str_contains(json_encode($g->agents->List()), 'secret'), 'not in the list');
    $files = glob("$tmp/w*/keys.json");
    $file = end($files);
    if (PHP_OS_FAMILY !== 'Windows') // there the profile folder's own permissions keep it private
        same('600', substr(sprintf('%o', fileperms($file)), -3));
    $g->agents->Save(['name' => 'Opus', 'model' => 'claude-opus-5-5', 'effort' => 'low', 'budget_usd' => '3.5'], $a['id']);
    same('sk-ant-secret-key-aaaaaaaaaaaaaaaaaa', $g->agents->Key($a['id']), 'kept when not given');
    same(3_500_000, $g->agents->Get($a['id'])['budget_micros']);
    foreach ([['name' => ''], ['model' => 'gpt'], ['effort' => 'turbo'], ['budget_usd' => '0'], ['name' => 'Opus', 'key' => 'nope']] as $bad)
    {
        try
        {
            $g->agents->Save($bad + ['name' => 'Other', 'model' => 'claude-opus-5-5', 'effort' => 'low', 'budget_usd' => 1, 'key' => 'sk-ant-aaaaaaaaaaaaaaaaaaaaaaaaaaaa']);
            throw new \RuntimeException('accepted ' . json_encode($bad));
        }
        catch (\InvalidArgumentException) { }
    }
    $b = agent($g, 'Second', 'low', 1);
    $c = agent($g, 'Third', 'low', 1);
    $g->agents->Move($c['id'], -1);
    same(['Third', 'Second'], array_column(array_values(array_filter($g->agents->List(), fn($x) => $x['effort'] === 'low' && $x['name'] !== 'Opus')), 'name'));
    $g->agents->Delete($a['id']);
    same(null, $g->agents->Key($a['id']));
});

test('abilities: a request goes only to agents that can do what it needs', function () use (&$calls, $ask) {
    $g = world();
    $calls = [];
    Models::$abilitiesFor = ['claude-haiku-5-5' => ['schema']];
    try
    {
        agent($g, 'Haiku', 'medium', 5, 1, 'claude-haiku-5-5');
        agent($g, 'Opus', 'medium', 5, 2);
        $app = app($g, 'com.example.photos', [['name' => 'look', 'needs' => ['vision']], ['name' => 'plain']]);
        same(['vision'], $g->apps->Task($app['id'], 'look')['needs']);
        $r = $g->Chat($app, ['task' => 'look'] + $ask());
        same('Opus', $r['agent'], 'the task needs vision: Haiku (without it here) is skipped');
        same('Haiku', $g->Chat($app, ['task' => 'plain'] + $ask())['agent'], 'first in the lane otherwise');
        $picture = ['messages' => [['role' => 'user', 'content' => [['type' => 'image', 'media_type' => 'image/png', 'data' => base64_encode('png')], ['type' => 'text', 'text' => 'What is it?']]]]];
        same('Opus', $g->Chat($app, ['task' => 'plain'] + $picture)['agent'], 'a picture needs vision too');
        $g->agents->SetEnabled($g->agents->ByName('Opus')['id'], false);
        $e = refused(fn() => $g->Chat($app, ['task' => 'look'] + $ask()), 'no_capacity');
        ok(str_contains($e->getMessage(), 'see pictures'), $e->getMessage());
        same(['schema'], $g->Status($app)['abilities'], 'what the working agents can do');
        refused(fn() => $g->Hello(['app' => 'com.example.photos', 'name' => 'P', 'tasks' => [['name' => 'x', 'needs' => ['telepathy']]]], $app['key']), 'bad_request');
    }
    finally
    {
        Models::$abilitiesFor = [];
    }
});

test('asking first: a costly task waits for the person, who picks the effort', function () use (&$calls, $ask) {
    $g = world();
    $calls = [];
    agent($g, 'Opus low', 'low', 5);
    agent($g, 'Opus high', 'high', 5);
    $app = app($g, 'com.example.photos', [['name' => 'batch', 'label' => 'Batch work', 'effort' => 'high', 'costly' => true], ['name' => 'quick', 'effort' => 'low']]);
    $seen = null;
    $g->onApproval = function (array $p) use (&$seen) { $seen = $p; };
    $g->whileWaiting = function (int $id) use ($g) { $g->approvals->Decide($id, true, 'low'); };
    $r = $g->Chat($app, ['task' => 'batch', 'summary' => 'Import 40 photos as JPEG'] + $ask());
    same('Notes', $seen['app_name']);
    same(['Batch work', 'Import 40 photos as JPEG', 'high', 'high'], [$seen['task_label'], $seen['summary'], $seen['asked_effort'], $seen['best']], 'what the person reads');
    $byLevel = array_column($seen['options'], null, 'level');
    ok($byLevel['high']['available'] && $byLevel['low']['available'] && !$byLevel['medium']['available'], 'levels with room');
    same('Opus high', $byLevel['high']['agent']);
    same(Models::Worst('claude-opus-5-5', Gateway::EstimateTokens(Gateway::Body($ask())), 16000), $byLevel['high']['worst'], 'the most it could cost there');
    same(['Opus low', 'low'], [$r['agent'], $r['effort']], 'the person\'s level answered');
    same(1, count($calls));
    $g->Chat($app, ['task' => 'quick'] + $ask());
    same(2, count($calls), 'a task that isn\'t costly isn\'t asked about (cost setting off)');

    $g->whileWaiting = function (int $id) use ($g) { $g->approvals->Decide($id, false); };
    refused(fn() => $g->Chat($app, ['task' => 'batch'] + $ask()), 'rejected');
    same(2, count($calls), 'nothing sent');
    same('refused', $g->usage->Recent(1)[0]['status']);

    $g->whileWaiting = null;
    $g->approvalWait = 0;
    refused(fn() => $g->Chat($app, ['task' => 'batch'] + $ask()), 'not_confirmed');
    $g->approvalWait = Approvals::WAIT;

    $g->whileWaiting = function (int $id) use ($g) {
        try { $g->approvals->Decide($id, true, 'medium'); throw new \RuntimeException('accepted a level with no room'); }
        catch (\InvalidArgumentException) { }
        $g->approvals->Decide($id, true, 'high', true);
    };
    same('Opus high', $g->Chat($app, ['task' => 'batch'] + $ask())['agent']);
    same('never', $g->apps->Task($app['id'], 'batch')['ask'], '"Don\'t ask again" sticks to the task');
    $g->whileWaiting = function () { throw new \RuntimeException('asked'); };
    $g->Chat($app, ['task' => 'batch'] + $ask());
    ok(!$g->approvals->Decide(1, true, 'low'), 'an answered one can\'t be answered again');
});

test('asking first: by cost, on request, and the best level with room', function () use (&$calls, $ask) {
    $g = world();
    $calls = [];
    agent($g, 'Opus medium', 'medium', 5);
    agent($g, 'Opus high', 'high', 0.05);
    $app = app($g, 'com.example.notes', [['name' => 'write', 'effort' => 'high']]);
    $asked = [];
    $g->whileWaiting = function (int $id) use ($g, &$asked) { $p = $g->approvals->Get($id); $asked[] = $p['best']; $g->approvals->Decide($id, true, $p['best']); };
    $g->Chat($app, ['task' => 'write'] + $ask());
    same([], $asked, 'cost setting off, task not costly: not asked');
    $g->Chat($app, ['task' => 'write', 'confirm' => true] + $ask());
    same(['medium'], $asked, 'the app asked for it: High\'s budget can\'t hold this one, so Medium is offered first');
    $g->db->SetSetting('confirm_over_micros', 1_000_000);
    $g->Chat($app, ['task' => 'write'] + $ask());
    same(1, count($asked), 'under $1: not asked');
    $g->db->SetSetting('confirm_over_micros', 0);
    $g->Chat($app, ['task' => 'write'] + $ask());
    same(2, count($asked), 'over $0: asked');
    $t = $g->apps->Task($app['id'], 'write');
    $g->apps->SetAsk($t['id'], 'never');
    $g->Chat($app, ['task' => 'write'] + $ask());
    same(2, count($asked), 'the person said never for this task');
    $g->apps->SetAsk($t['id'], null);
    $g->db->SetSetting('confirm_over_micros', -1);
    $g->apps->SetAsk($t['id'], 'always');
    $g->Chat($app, ['task' => 'write'] + $ask());
    same(3, count($asked), 'the person said always');
    $g->agents->SetEnabled($g->agents->ByName('Opus medium')['id'], false);
    refused(fn() => $g->Chat($app, ['task' => 'write'] + $ask()), 'no_capacity');
    same(3, count($asked), 'nothing has room: refused without asking');
});

// region the drive vault

/** Two plugged-in drives under a temp root (one with nothing on it), cheap Argon2id for the tests. */
function drives(): array
{
    global $tmp;
    static $n = 0;
    $n++;
    $root = "$tmp/drives$n";
    foreach (['red', 'blue'] as $d)
        @mkdir("$root/run/media/me/$d", 0700, true);
    Vault::$letters = null;
    Vault::$root = $root;
    Vault::$mounts = "/dev/sdb1 $root/run/media/me/red vfat rw 0 0\n/dev/sdc1 $root/run/media/me/blue ext4 rw 0 0\n/dev/sda1 / ext4 rw 0 0\n";
    Vault::$ops = 1;
    Vault::$mem = 8192 * 1024;
    return ["$root/run/media/me/red", "$root/run/media/me/blue"];
}

test('profiles and groups: an app in a group uses its profile\'s agents and shares the group\'s limits', function () use ($ask, &$calls) {
    $g = world();
    agent($g, 'Everyday', 'medium', 5, 10, 'claude-haiku-5-5');
    $coding = $g->groups->SaveProfile('Coding');
    $g->agents->Save(['name' => 'Opus', 'model' => 'claude-opus-5-5', 'effort' => 'high', 'budget_usd' => 5, 'profile_id' => $coding, 'key' => 'sk-ant-' . str_repeat('c', 30)]);
    $dev = app($g, 'com.example.dev');
    $notes = app($g, 'com.example.notes');
    same('Everyday', $g->Chat($notes, $ask() + ['task' => 'write'])['agent'], 'no group: Default');
    $group = $g->groups->Save(['name' => 'Dev', 'profile_id' => $coding, 'limit_requests' => 3]);
    $g->groups->Assign($dev['id'], $group);
    $dev = $g->apps->Get($dev['id']);
    same('Opus', $g->Chat($dev, $ask() + ['task' => 'code', 'effort' => 'high'])['agent'], 'the group\'s profile');
    refused(fn() => $g->Chat($dev, $ask() + ['task' => 'code', 'agent' => 'Everyday']), 'bad_request');
    $g->groups->Assign($notes['id'], $group);
    $notes = $g->apps->Get($notes['id']);
    $g->Chat($notes, $ask() + ['task' => 'write', 'effort' => 'high']);
    $e = refused(fn() => $g->Chat($dev, $ask() + ['task' => 'code', 'effort' => 'high']), 'app_limit');
    same(true, str_contains($e->getMessage(), 'Dev group'), 'two apps share the group\'s requests');
    $g->groups->Save(['name' => 'Dev', 'profile_id' => $coding, 'limit_usd' => 0.000001], $group);
    $e = refused(fn() => $g->Chat($dev, $ask() + ['task' => 'code', 'effort' => 'high']), 'app_limit');
    same(true, str_contains($e->getMessage(), 'Dev group'), 'and its money');
    $g->groups->Delete($group);
    same(null, $g->apps->Get($dev['id'])['group_id'], 'a deleted group\'s apps go back to Default');
    rejected(fn() => $g->groups->DeleteProfile($coding), 'agents');
    rejected(fn() => $g->groups->DeleteProfile(1), 'Default');
});

test('suggested groups: an app suggests one, the person creates it with a key (or dismisses it), once per app', function () {
    $g = world();
    $mine = agent($g, 'Mine', 'medium', 5);
    $suggest = ['name' => 'Media', 'description' => 'For captions', 'limit_usd' => 2,
        'agents' => [['model' => 'claude-haiku-5-5', 'effort' => 'low', 'budget_usd' => 1], ['model' => 'claude-haiku-5-5', 'effort' => 'high', 'budget_usd' => 2]]];
    refused(fn() => $g->Hello(['app' => 'com.example.tube', 'name' => 'Tube', 'group' => ['name' => 'X', 'agents' => [['model' => 'gpt', 'effort' => 'low', 'budget_usd' => 1]]]], null), 'bad_request');
    $hello = $g->Hello(['app' => 'com.example.tube', 'name' => 'Tube', 'group' => $suggest], null);
    same('waiting', $hello['suggestion']);
    $app = $g->apps->ByKey($hello['key']);
    same('Media', $g->groups->Suggestion($app)['name']);
    rejected(fn() => $g->groups->Accept($app, []), 'key');
    $id = $g->groups->Accept($app, ['key_from' => $mine['id']]);
    $group = $g->groups->Get($id);
    same(['Media', 'Media', 2_000_000], [$group['name'], $group['profile'], $group['limit_micros']]);
    $made = array_values(array_filter($g->agents->List(), fn($a) => $a['profile_id'] === $group['profile_id']));
    same(2, count($made));
    same([$g->agents->Key($mine['id']), $g->agents->Key($mine['id'])], [$g->agents->Key($made[0]['id']), $g->agents->Key($made[1]['id'])], 'they share the key chosen');
    $app = $g->apps->Get($app['id']);
    same([$id, 'used'], [$app['group_id'], $app['suggestion_status']]);
    $again = $g->Hello(['app' => 'com.example.tube', 'name' => 'Tube', 'group' => ['name' => 'More'] + $suggest], $hello['key']);
    same(['used', 'Media'], [$again['suggestion'], $again['group']], 'one per app');
    $other = $g->apps->ByKey($g->Hello(['app' => 'com.example.other', 'name' => 'Other', 'group' => $suggest], null)['key']);
    $g->groups->Dismiss($other['id']);
    same(null, $g->groups->Suggestion($g->apps->Get($other['id'])), 'dismissed');
    $next = $g->apps->ByKey($g->Hello(['app' => 'com.example.third', 'name' => 'Third', 'group' => $suggest], null)['key']);
    $second = $g->groups->Accept($next, ['key' => 'sk-ant-' . str_repeat('n', 30)]);
    same('Media 2', $g->groups->Get($second)['name'], 'names never clash');
});

test('vault: one password opens it, items are sealed per app and name, changing the password keeps them', function () {
    [$red] = drives();
    same(2, count(Vault::Drives()), 'removable drives only');
    same(false, Vault::Drives()[0]['vault']);
    try { Vault::Create($red, 'short'); ok(false, 'a short password'); } catch (\InvalidArgumentException) { }
    $key = Vault::Create($red, 'correct horse battery');
    ok(Vault::Place($red)['vault'], 'it has a vault now');
    try { Vault::Create($red, 'another long password'); ok(false, 'never a second vault over the first'); } catch (\RuntimeException) { }
    same(bin2hex($key), bin2hex(Vault::Open($red, 'correct horse battery')));
    try { Vault::Open($red, 'wrong horse battery'); ok(false, 'a wrong password'); } catch (\RuntimeException $e) { ok(str_contains($e->getMessage(), "doesn't open")); }
    Vault::Seal($red, $key, 'com.example.tube', 'backup', 'My TV', '{"channels":3}');
    $file = "$red/xe-vault/com.example.tube/backup.xev";
    ok(!str_contains((string)file_get_contents($file), 'channels'), 'the contents are encrypted');
    same('{"channels":3}', Vault::Unseal($red, $key, 'com.example.tube', 'backup')['data']);
    same(['app' => 'com.example.tube', 'name' => 'backup', 'label' => 'My TV', 'saved' => '2026-12-05T15:00:00Z', 'bytes' => 14, 'locked' => false],
        Vault::Items($red)[0], 'the clear facts');
    // Moved into another app's folder, it no longer opens: the facts are bound to it.
    @mkdir("$red/xe-vault/com.example.other", 0700);
    copy($file, "$red/xe-vault/com.example.other/backup.xev");
    try { Vault::Unseal($red, $key, 'com.example.other', 'backup'); ok(false, 'moved'); } catch (\RuntimeException) { }
    // A changed label in the clear facts breaks it too.
    file_put_contents($file . '.bad', str_replace('My TV', 'Your TV', (string)file_get_contents($file)));
    rename($file . '.bad', "$red/xe-vault/com.example.tube/edited.xev");
    try { Vault::Unseal($red, $key, 'com.example.tube', 'edited'); ok(false, 'edited'); } catch (\RuntimeException) { }
    Vault::ChangePassword($red, 'correct horse battery', 'a new long password');
    try { Vault::Open($red, 'correct horse battery'); ok(false, 'the old password'); } catch (\RuntimeException) { }
    same('{"channels":3}', Vault::Unseal($red, Vault::Open($red, 'a new long password'), 'com.example.tube', 'backup')['data'], 'items stay readable');
    // An item with its own password needs both.
    $lock = Vault::NewItemLock('item password here');
    Vault::Seal($red, $key, 'com.example.tube', 'secret', '', 'hidden', $lock);
    try { Vault::Unseal($red, $key, 'com.example.tube', 'secret'); ok(false, 'without its password'); } catch (\RuntimeException) { }
    try { Vault::Unseal($red, $key, 'com.example.tube', 'secret', 'wrong item password'); ok(false, 'a wrong item password'); } catch (\RuntimeException) { }
    same('hidden', Vault::Unseal($red, $key, 'com.example.tube', 'secret', 'item password here')['data']);
    try { Vault::CheckName('../x'); ok(false, 'a path'); } catch (\InvalidArgumentException) { }
});

test('vault through xe-agent: the window opens it, the app gets only its own item, nothing secret is left behind', function () {
    [$red, $blue] = drives();
    $g = world();
    $app = app($g, 'com.example.Tube', [['name' => 'x']]);
    $other = app($g, 'com.example.notes', [['name' => 'x']]);
    $desk = new VaultDesk($g->db);
    same(2, count($desk->Drives()));
    $answers = [];
    $asked = [];
    $desk->onAsk = function (array $r) use (&$asked) { $asked[] = $r; };
    $desk->whileWaiting = function (int $id) use ($desk, &$answers) {
        $b = array_shift($answers);
        if ($b === null)
            throw new \RuntimeException('nobody answered');
        if (isset($b['error']))
        {
            try { $desk->Decide($id, $b['answer']); ok(false, 'refused: ' . $b['error']); }
            catch (\InvalidArgumentException | \RuntimeException $e) { ok(str_contains($e->getMessage(), $b['error']), $e->getMessage()); }
            $b = array_shift($answers);
        }
        $desk->Decide($id, $b);
    };
    $data = base64_encode('{"tube":1}');
    // No vault yet: the person makes one in the window.
    $answers = [['approve' => true, 'drive' => $red, 'password' => 'correct horse battery', 'create' => true]];
    $r = $desk->Save($app, ['name' => 'Backup', 'label' => 'Everything', 'data' => $data]);
    same(['drive' => $red, 'name' => 'backup', 'label' => 'Everything', 'saved' => '2026-12-05T15:00:00Z', 'bytes' => 10, 'locked' => false], $r['saved']);
    same('save', $asked[0]['kind']);
    same('Notes', $asked[0]['app_name'], 'the window names the app');
    ok(!isset($asked[0]['public_key']) && !isset($asked[0]['sealed']), 'the window never sees the sealed answer');
    same([null], array_column($g->db->All('SELECT sealed FROM vault_requests'), 'sealed'), 'nothing sealed left in the database');
    same('done', $g->db->Value('SELECT status FROM vault_requests'));
    // The app lists only its own items.
    same(['backup'], array_column($desk->List($app, []), 'name'));
    same([], $desk->List($other, []));
    // Load: a wrong password first (the request keeps waiting), then the right one.
    $answers = [['error' => "doesn't open", 'answer' => ['approve' => true, 'drive' => $red, 'password' => 'not the password']], ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery']];
    $r = $desk->Load($app, ['name' => 'backup']);
    same('{"tube":1}', base64_decode($r['data']));
    refused(fn() => $desk->Load($other, ['name' => 'backup']), 'not_found');
    // Rejected, and nobody answering.
    $answers = [['approve' => false]];
    refused(fn() => $desk->Load($app, ['name' => 'backup']), 'rejected');
    $desk->whileWaiting = null;
    $desk->wait = 0;
    refused(fn() => $desk->Load($app, ['name' => 'backup']), 'not_confirmed');
    $desk->wait = 60;
    $desk->whileWaiting = function (int $id) use ($desk, &$answers) { $b = array_shift($answers); if (isset($b['error'])) { try { $desk->Decide($id, $b['answer']); ok(false, 'refused'); } catch (\Throwable $e) { ok(str_contains($e->getMessage(), $b['error']), $e->getMessage()); } $b = array_shift($answers); } $desk->Decide($id, $b); };
    // With a password of its own: saving asks for it, loading needs it, replacing needs it.
    $answers = [['error' => 'own password', 'answer' => ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery']],
        ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery', 'item_password' => 'only for this one']];
    same(true, $desk->Save($app, ['name' => 'keys', 'data' => base64_encode('k'), 'protect' => true])['saved']['locked']);
    $answers = [['error' => 'own too', 'answer' => ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery']],
        ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery', 'item_password' => 'only for this one']];
    same('k', base64_decode($desk->Load($app, ['name' => 'keys'])['data']));
    $answers = [['error' => "doesn't open", 'answer' => ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery', 'item_password' => 'a guess at it here']],
        ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery', 'item_password' => 'only for this one']];
    same(true, $desk->Save($app, ['name' => 'keys', 'data' => base64_encode('k2')])['saved']['locked'], 'a replaced item keeps its own password');
    // An app may name the drive; the person can't pick another one then.
    $answers = [['error' => 'asked for', 'answer' => ['approve' => true, 'drive' => $red, 'password' => 'correct horse battery', 'create' => true]],
        ['approve' => true, 'drive' => $blue, 'password' => 'second drive password', 'create' => true]];
    same($blue, $desk->Save($app, ['name' => 'backup', 'drive' => $blue, 'data' => $data])['saved']['drive']);
    refused(fn() => $desk->Save($app, ['name' => 'x', 'drive' => '/etc', 'data' => $data]), 'no_drive');
    refused(fn() => $desk->Save($app, ['name' => 'x', 'data' => '***']), 'bad_request');
    // The window's own page: every app's items; deleting needs the password (and the item's own).
    $o = $desk->Overview();
    same(['backup', 'keys'], array_column($o[0]['items'], 'name'));
    same('Notes', $o[0]['items'][0]['app_name']);
    try { $desk->Delete($red, 'com.example.tube', 'keys', 'correct horse battery'); ok(false, 'a locked one without its password'); } catch (\RuntimeException) { }
    $desk->Delete($red, 'com.example.tube', 'keys', 'correct horse battery', 'only for this one');
    same(['backup'], array_column($desk->Overview()[0]['items'], 'name'));
});

test('Windows: drives are the letters that hold something, named by letter, with one separator to the vault', function () {
    global $tmp;
    [$red] = drives();
    $key = Vault::Create($red, 'correct horse battery');
    try
    {
        Vault::$letters = ["$tmp/no-such-drive/", "$red/"];
        $found = Vault::Drives();
        same(["$red/"], array_column($found, 'path'));
        ok($found[0]['vault'] && $found[0]['writable'], 'the vault is found through a path ending in a slash');
        same("$red/", Vault::Drive("$red/"));
        same("$red/xe-vault", Vault::Dir("$red/"));
        same('E:/xe-vault', Vault::Dir('E:/'));
        same('E:/xe-vault', Vault::Dir('E:\\'));
        same('E:', Vault::Place('e:/')['name']);
        same(strlen($key), strlen(Vault::Open("$red/", 'correct horse battery')));
    }
    finally { Vault::$letters = null; }
});

test('Windows: the time zone comes from the registry, by name, else by the offset now; kept an hour', function () {
    global $tmp;
    $text = "\r\nHKEY_LOCAL_MACHINE\\SYSTEM\\CurrentControlSet\\Control\\TimeZoneInformation\r\n    Bias    REG_DWORD    0x12c\r\n    ActiveTimeBias    REG_DWORD    0xf0\r\n    TimeZoneKeyName    REG_SZ    Eastern Standard Time\r\n";
    same(['Eastern Standard Time', 240], Clock::ParseRegistry($text));
    same(['India Standard Time', -330], Clock::ParseRegistry("ActiveTimeBias    REG_DWORD    0xfffffeb6\r\nTimeZoneKeyName    REG_SZ    India Standard Time\r\n"));
    same(null, Clock::ParseRegistry('ERROR: Access is denied.'));
    foreach (Clock::WINDOWS_ZONES as $name => $zone)
        ok(in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true), "$name → $zone isn't a zone PHP knows");
    try
    {
        Clock::$zoneFile = "$tmp/zone.txt";
        Clock::$registry = fn() => ['Eastern Standard Time', 240];
        same('America/New_York', Clock::Windows());
        Clock::$registry = fn() => ['Pacific Standard Time', 480];
        same('America/New_York', Clock::Windows(), 'kept');
        unlink("$tmp/zone.txt");
        same('America/Los_Angeles', Clock::Windows());
        Clock::$zoneFile = null;
        Clock::$registry = fn() => ['Some Future Time', -330];
        same('+05:30', Clock::Windows(), 'an unknown name = the offset in force');
        same('2026-12-05 20:30', (new DateTimeImmutable('@' . strtotime('2026-12-05 15:00 UTC')))->setTimezone(new DateTimeZone('+05:30'))->format('Y-m-d H:i'));
        Clock::$registry = fn() => ['Some Future Time', 240];
        same('-04:00', Clock::Windows());
        Clock::$registry = fn() => null;
        same(null, Clock::Windows());
    }
    finally { Clock::$registry = null; Clock::$zoneFile = null; }
});

test('migration: a version 3 database upgrades with foreign keys on (no REFERENCES on added columns)', function () {
    $src = (string)file_get_contents(__DIR__ . '/../src/Db.php');
    ok(!preg_match('/ADD COLUMN[^;]*REFERENCES/i', $src), 'an ALTER TABLE adds a column with REFERENCES, which SQLite can refuse');
    $file = sys_get_temp_dir() . '/xa-mig-' . bin2hex(random_bytes(4)) . '.db';
    $db = new XeAgent\Db($file);
    unset($db);
    $raw = new SQLite3($file);
    $raw->exec('PRAGMA foreign_keys = ON');
    $raw->exec('DROP TABLE groups; DROP TABLE profiles');
    $raw->exec('ALTER TABLE agents DROP COLUMN profile_id; ALTER TABLE apps DROP COLUMN group_id; ALTER TABLE apps DROP COLUMN suggestion; ALTER TABLE apps DROP COLUMN suggestion_status; ALTER TABLE requests DROP COLUMN searches; ALTER TABLE approvals DROP COLUMN searches; PRAGMA user_version = 3');
    $raw->close();
    new XeAgent\Db($file);
    $raw = new SQLite3($file);
    same(XeAgent\Db::VERSION, (int)$raw->querySingle('PRAGMA user_version'), 'upgraded');
    same(0, $raw->querySingle('SELECT COUNT(searches) FROM requests'));
    same(0, $raw->querySingle('SELECT COUNT(searches) FROM approvals'));
    same('Default', $raw->querySingle('SELECT name FROM profiles WHERE id = 1'));
    $raw->close();
    @unlink($file);
});

// endregion

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
