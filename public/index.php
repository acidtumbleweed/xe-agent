<?php

/*
 * xe-agent's front controller.
 *
 * For apps (phpxe-desktop's local API: only programs of this OS user that read the advert's secret get here):
 *   POST /v1/hello      {app, name, description?, tasks: [{name, label?, description?, effort?, strict?}]}
 *   GET  /v1/status
 *   POST /v1/chat       {task, messages, system?, schema?, max_tokens?, effort?, strict?, agent?}
 *   Apps send their key in X-Xe-Agent-Key (from their hello). Answers are JSON; errors {error: {type, message}}.
 *
 * For the window:
 *   GET  /                                   the page (drawn by js/agent.js)
 *   GET  /api/overview, /api/apps/{id}, /api/agents, /api/activity?before=&app=&agent=
 *   POST /api/apps/{id}/status|limits|delete, /api/tasks/{id}, /api/agents/save, /api/agents/{id}/move|enable|delete|check,
 *        /api/settings
 *   POSTs need header X-Xe-Agent: 1 and a local Host.
 *
 * Outside phpxe-desktop (php -S, for working on the page), XEAGENT_DATA picks the data folder and XEAGENT_OPEN_API=1
 * lets /v1 through without the local API's secret.
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use Phpxe\Desktop\Desktop;
use Phpxe\Desktop\LocalApi;
use XeAgent\Agents;
use XeAgent\ApiError;
use XeAgent\Apps;
use XeAgent\Claude;
use XeAgent\Clock;
use XeAgent\Db;
use XeAgent\Effort;
use XeAgent\Gateway;
use XeAgent\Models;
use XeAgent\Usage;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XEAGENT_DATA') ?: __DIR__ . '/../storage/data');
@mkdir($dataDir, 0700, true);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function body(int $max = Gateway::MAX_BODY): array
{
    $text = (string)file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($text) > $max)
        json_out(['error' => ['type' => 'too_large', 'message' => 'The request is too big.']], 413);
    $data = json_decode($text, true);
    return is_array($data) ? $data : [];
}

$db = new Db("$dataDir/agent.sqlite");
$apps = new Apps($db);
$agents = new Agents($db, "$dataDir/keys.json");
$usage = new Usage($db);
$gateway = new Gateway($db, $apps, $agents, $usage);

/** The tray's tooltip (today's spending) and whether it asks for attention (an app waiting). */
$tray = function () use ($desktop, $db, $usage) {
    if (!$desktop)
        return;
    $t = $usage->Totals();
    $waiting = (int)$db->Value("SELECT COUNT(*) FROM apps WHERE status = 'pending'");
    $tip = sprintf('xe-agent · $%.2f today · %d %s', $t['spent'] / 1e6, $t['requests'], $t['requests'] === 1 ? 'request' : 'requests');
    if ($waiting)
        $tip .= " · $waiting waiting";
    try { Desktop::SetTray($tip, $waiting > 0); } catch (\Throwable) { }
};
$gateway->afterRequest = \Closure::fromCallable($tray);

// Working on the page without spending anything: XEAGENT_FAKE_CLAUDE=1 (outside phpxe-desktop only) answers every call
// with a short made-up reply and accepts keys that start with sk-ant-.
if (!$desktop && getenv('XEAGENT_FAKE_CLAUDE') === '1')
    Claude::$transport = function (array $body, string $key): array {
        $text = 'A made-up answer at ' . ($body['output_config']['effort'] ?? '?') . ' effort from ' . $body['model'] . '.';
        $e = fn($t, $d) => "event: $t\ndata: " . json_encode(['type' => $t] + $d) . "\n\n";
        return [200, $e('message_start', ['message' => ['usage' => ['input_tokens' => 120]]])
            . $e('content_block_start', ['index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])
            . $e('content_block_delta', ['index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]])
            . $e('message_delta', ['delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 80]])
            . $e('message_stop', [])];
    };

// region /v1: apps

if (str_starts_with($path, '/v1/'))
{
    if (!LocalApi::IsLocalCall() && getenv('XEAGENT_OPEN_API') !== '1')
        json_out(['error' => ['type' => 'not_local', 'message' => 'Apps reach xe-agent through its local API (see its README).']], 403);
    ignore_user_abort(true);
    set_time_limit(0);
    $key = $_SERVER['HTTP_X_XE_AGENT_KEY'] ?? null;
    try
    {
        if ($method === 'POST' && $path === '/v1/hello')
        {
            $r = $gateway->Hello(body(1_000_000), is_string($key) ? $key : null);
            if ($r['new'] && $desktop)
            {
                try { Desktop::Notify('An app wants to use xe-agent', "Open xe-agent to allow or block it."); } catch (\Throwable) { }
                $tray();
            }
            unset($r['new']);
            json_out($r);
        }
        $app = $apps->ByKey(is_string($key) ? $key : null);
        if ($app === null)
            throw new ApiError('unknown_app', 'Say hello first (POST /v1/hello) and send the key you got in X-Xe-Agent-Key.', 401);
        $db->Exec('UPDATE apps SET seen_at = ? WHERE id = ?', [Clock::Stamp(), $app['id']]);
        if ($method === 'GET' && $path === '/v1/status')
            json_out($gateway->Status($app));
        if ($method === 'POST' && $path === '/v1/chat')
            json_out($gateway->Chat($app, body()));
        throw new ApiError('not_found', "There's no $method $path.", 404);
    }
    catch (ApiError $e)
    {
        json_out(['error' => ['type' => $e->type, 'message' => $e->getMessage()] + $e->extra], $e->status);
    }
}

// endregion

// region /api: the window

$money = fn(int $micros) => round($micros / 1e6, 4);

/** An agent with today's numbers. */
$agentView = function (array $a) use ($usage): array {
    $t = $usage->Today('agent_id', $a['id']);
    return $a + ['spent' => $t['spent'], 'held' => $t['held'], 'requests' => $t['requests']];
};

/** An app with today's numbers. */
$appView = function (array $a) use ($usage): array {
    $t = $usage->Today('app_id', $a['id']);
    return $a + ['spent' => $t['spent'], 'held' => $t['held'], 'requests' => $t['requests']];
};

$routeId = fn(string $pattern) => preg_match($pattern, $path, $m) ? (int)$m[1] : null;

if ($method === 'GET')
{
    switch (true)
    {
        case $path === '/api/overview':
            $usage->Prune();
            json_out([
                'totals' => $usage->Totals(),
                'agents' => array_map($agentView, $agents->List()),
                'apps' => array_map($appView, $apps->List()),
                'days' => $usage->Days(14),
                'recent' => $usage->Recent(8),
                'resets_at' => Clock::Midnight(),
                'meta' => [
                    'levels' => Effort::LEVELS, 'labels' => Effort::LABELS,
                    'models' => array_map(fn($m) => ['label' => $m['label'], 'in' => $m['in'], 'out' => $m['out']], Models::CLAUDE),
                    'default_model' => Models::DEFAULT, 'desktop' => $desktop,
                ],
            ]);
        case ($id = $routeId('~^/api/apps/(\d+)$~')) !== null:
            $app = $apps->Get($id) ?? json_out(['error' => 'There\'s no such app.'], 404);
            $perTask = $usage->TasksToday($id);
            json_out([
                'app' => $appView($app),
                'tasks' => array_map(fn($t) => $t + ($perTask[$t['name']] ?? ['spent' => 0, 'requests' => 0]), $apps->Tasks($id)),
                'days' => $usage->Days(30, 'app_id', $id),
                'recent' => $usage->Recent(30, 'app_id', $id),
                'agents' => array_map(fn($a) => ['id' => $a['id'], 'name' => $a['name'], 'effort' => $a['effort'], 'enabled' => $a['enabled']], $agents->List()),
            ]);
        case $path === '/api/agents':
            json_out(['agents' => array_map(fn($a) => $agentView($a) + ['days' => $usage->Days(14, 'agent_id', $a['id'])], $agents->List())]);
        case $path === '/api/activity':
            $before = isset($_GET['before']) ? (int)$_GET['before'] : null;
            $col = isset($_GET['app']) ? 'app_id' : (isset($_GET['agent']) ? 'agent_id' : null);
            json_out(['requests' => $usage->Recent(60, $col, $col ? (int)($_GET['app'] ?? $_GET['agent']) : null, $before)]);
        case $path === '/api/settings':
            $auto = null;
            if ($desktop)
                try { $auto = Desktop::Autostart(); } catch (\Throwable) { }
            json_out(['default_limit_usd' => $money((int)$db->Setting('default_limit_micros', 1_000_000)), 'autostart' => $auto, 'data' => $dataDir]);
        case str_starts_with($path, '/api/'):
            json_out(['error' => 'No such thing.'], 404);
    }
    if ($path !== '/')
        json_out(['error' => 'No such thing.'], 404);
    $tray();
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
    exit;
}

if ($method === 'POST' && str_starts_with($path, '/api/'))
{
    $host = preg_replace('~:\d+$~', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
    if (($_SERVER['HTTP_X_XE_AGENT'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        json_out(['error' => 'Not from xe-agent.'], 403);
    $b = body(100_000);
    try
    {
        switch (true)
        {
            case ($id = $routeId('~^/api/apps/(\d+)/status$~')) !== null:
                $apps->SetStatus($id, (string)($b['status'] ?? ''));
                $tray();
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/apps/(\d+)/limits$~')) !== null:
                $apps->SetLimits($id, $b['limit_usd'] ?? 0, (int)($b['limit_requests'] ?? 0));
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/apps/(\d+)/delete$~')) !== null:
                $apps->Delete($id);
                $tray();
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/tasks/(\d+)$~')) !== null:
                $apps->TaskById($id) ?? json_out(['error' => 'There\'s no such task.'], 404);
                $agentId = isset($b['agent_id']) && $b['agent_id'] !== '' && $b['agent_id'] !== null ? (int)$b['agent_id'] : null;
                if ($agentId !== null && $agents->Get($agentId) === null)
                    json_out(['error' => 'There\'s no such agent.'], 422);
                $strict = isset($b['strict']) && $b['strict'] !== '' && $b['strict'] !== null ? (bool)$b['strict'] : null;
                $effort = isset($b['effort']) && $b['effort'] !== '' ? (string)$b['effort'] : null;
                $apps->SetTask($id, $effort, $strict, $agentId);
                json_out(['ok' => true, 'task' => $apps->TaskById($id)]);
            case $path === '/api/agents/save':
                $id = isset($b['id']) && $b['id'] ? (int)$b['id'] : null;
                $key = trim((string)($b['key'] ?? ''));
                if ($key !== '' && ($problem = Claude::CheckKey($key)) !== null)
                    json_out(['error' => "Anthropic didn't accept that key: $problem"], 422);
                json_out(['ok' => true, 'agent' => $agents->Save($b, $id)]);
            case ($id = $routeId('~^/api/agents/(\d+)/move$~')) !== null:
                $agents->Move($id, (int)($b['by'] ?? 0) < 0 ? -1 : 1);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/agents/(\d+)/enable$~')) !== null:
                $agents->SetEnabled($id, !empty($b['on']));
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/agents/(\d+)/delete$~')) !== null:
                $agents->Delete($id);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/agents/(\d+)/check$~')) !== null:
                $key = $agents->Key($id) ?? json_out(['error' => 'It has no key.'], 422);
                $problem = Claude::CheckKey($key);
                if ($problem !== null)
                {
                    $agents->Failed($id, $problem);
                    json_out(['error' => $problem], 422);
                }
                $agents->Worked($id);
                json_out(['ok' => true]);
            case $path === '/api/settings':
                if (array_key_exists('default_limit_usd', $b))
                {
                    $m = Agents::Micros($b['default_limit_usd']);
                    if ($m === null)
                        json_out(['error' => 'The limit is an amount in US dollars (0 = none).'], 422);
                    $db->SetSetting('default_limit_micros', $m);
                }
                if (array_key_exists('autostart', $b) && $desktop)
                    Desktop::Autostart((bool)$b['autostart']);
                json_out(['ok' => true]);
        }
        json_out(['error' => 'No such thing.'], 404);
    }
    catch (\InvalidArgumentException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
    catch (\Phpxe\Desktop\DesktopException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

json_out(['error' => 'No such thing.'], 404);

// endregion
