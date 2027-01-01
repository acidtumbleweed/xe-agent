<?php

/*
 * xe-agent's front controller.
 *
 * For apps (phpxe-desktop's local API: only programs of this OS user that read the advert's secret get here):
 *   POST /v1/hello      {app, name, description?, tasks: [{name, label?, description?, effort?, strict?}]}
 *   GET  /v1/status
 *   POST /v1/chat       {task, messages, system?, schema?, max_tokens?, effort?, strict?, agent?, confirm?, summary?, search?}
 *                       (a costly one waits while the person approves it in xe-agent's own window: /approve)
 *   GET  /v1/vault/drives                  the drives plugged in
 *   POST /v1/vault/list    {drive?}         the app's own items in the vaults plugged in
 *   POST /v1/vault/save    {name, data (base64), label?, drive?, protect?}
 *   POST /v1/vault/load    {name, drive?}   (both wait while the person opens the vault in xe-agent's window: /vault)
 *   Apps send their key in X-Xe-Agent-Key (from their hello). Answers are JSON; errors {error: {type, message}}.
 *
 * For the window:
 *   GET  /                                   the page (drawn by js/agent.js)
 *   GET  /approve?id=                         the window asking the person to approve a costly request
 *   GET  /vault?id=                           the window where the person opens the drive vault for an app
 *   GET  /api/overview, /api/apps/{id}, /api/agents, /api/activity?before=&app=&agent=, /api/approvals[/{id}]
 *   POST /api/apps/{id}/status|limits|delete, /api/tasks/{id}, /api/agents/save, /api/agents/{id}/move|enable|delete|check,
 *        /api/approvals/{id} {approve, effort, dont_ask},
 *        /api/profiles/save, /api/profiles/{id}/delete, /api/groups/save, /api/groups/{id}/delete,
 *        /api/apps/{id}/group {group_id}, /api/apps/{id}/suggestion/accept {key | key_from}, /api/apps/{id}/suggestion/dismiss,
 *        /api/settings,
 *        /api/vault/requests/{id} {approve, drive, password, create?, item_password?, protect?},
 *        /api/vault/create {drive, password}, /api/vault/password {drive, old, new}, /api/vault/delete {drive, app, name, password, item_password?}
 *   GET  /api/vault, /api/vault/requests/{id}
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
use XeAgent\Approvals;
use XeAgent\Claude;
use XeAgent\Clock;
use XeAgent\Db;
use XeAgent\Effort;
use XeAgent\Gateway;
use XeAgent\Models;
use XeAgent\Usage;
use XeAgent\Vault;
use XeAgent\VaultDesk;

require __DIR__ . '/../vendor/autoload.php';

$desktop = Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XEAGENT_DATA') ?: __DIR__ . '/../storage/data');
@mkdir($dataDir, 0700, true);
Clock::$zoneFile = "$dataDir/zone.txt"; // Windows: what the registry said, kept an hour (Clock::Windows)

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
$vault = new VaultDesk($db);

/** The tray's tooltip (today's spending) and whether it asks for attention (an app or a request waiting). */
$tray = function () use ($desktop, $db, $usage) {
    if (!$desktop)
        return;
    $t = $usage->Totals();
    $waiting = (int)$db->Value("SELECT COUNT(*) FROM apps WHERE status = 'pending'");
    $asks = (int)$db->Value("SELECT COUNT(*) FROM approvals WHERE status = 'waiting'")
        + (int)$db->Value("SELECT COUNT(*) FROM vault_requests WHERE status = 'waiting'");
    $tip = sprintf('xe-agent · $%.2f today · %d %s', $t['spent'] / 1e6, $t['requests'], $t['requests'] === 1 ? 'request' : 'requests');
    if ($waiting)
        $tip .= " · $waiting waiting";
    if ($asks)
        $tip .= " · $asks to approve";
    try { Desktop::SetTray($tip, $waiting + $asks > 0); } catch (\Throwable) { }
};
$gateway->afterRequest = \Closure::fromCallable($tray);

// A costly request: a small window of xe-agent's own asks the person (an app can't answer it for them).
$gateway->onApproval = function (array $p) use ($desktop, $gateway, $tray) {
    if (!$desktop)
        return;
    $tray();
    try { Desktop::Notify("{$p['app_name']} asks to use AI", $p['summary'] !== '' ? $p['summary'] : 'Approve or reject it in xe-agent.'); } catch (\Throwable) { }
    $label = Desktop::OpenWindow('/approve?id=' . $p['id'], ['label' => 'approve-' . $p['id'], 'title' => "Approve · {$p['app_name']}", 'width' => 500, 'height' => 600, 'resizable' => true]);
    $gateway->approvals->SetWindow($p['id'], $label);
    try { Desktop::Call('window.alwaysOnTop', ['label' => $label, 'on' => true]); } catch (\Throwable) { }
    try { Desktop::Call('window.focus', ['label' => $label]); } catch (\Throwable) { }
};
$closeApproval = function (array $p) use ($desktop, $tray) {
    if (!$desktop || ($p['window'] ?? '') === '')
        return;
    try { Desktop::CloseWindow($p['window']); } catch (\Throwable) { }
    $tray();
};
$gateway->onApprovalEnded = \Closure::fromCallable($closeApproval);

// An app asks to save to or load from the drive vault: xe-agent's own window takes the password (never the app).
$vault->onAsk = function (array $r) use ($desktop, $vault, $tray) {
    if (!$desktop)
        return;
    $tray();
    $what = $r['kind'] === 'save' ? "save “{$r['name']}” to" : "load “{$r['name']}” from";
    try { Desktop::Notify("{$r['app_name']} asks to use your drive vault", "It wants to $what the vault. Type its password in xe-agent."); } catch (\Throwable) { }
    $label = Desktop::OpenWindow('/vault?id=' . $r['id'], ['label' => 'vault-' . $r['id'], 'title' => "Drive vault · {$r['app_name']}", 'width' => 500, 'height' => 620, 'resizable' => true]);
    $vault->SetWindow($r['id'], $label);
    try { Desktop::Call('window.alwaysOnTop', ['label' => $label, 'on' => true]); } catch (\Throwable) { }
    try { Desktop::Call('window.focus', ['label' => $label]); } catch (\Throwable) { }
};
$vault->onEnded = \Closure::fromCallable($closeApproval);

// Working on the page without spending anything: XEAGENT_FAKE_CLAUDE=1 (outside phpxe-desktop only) answers every call
// with a short made-up reply and accepts keys that start with sk-ant-. A request with a schema gets the JSON in the
// file XEAGENT_FAKE_JSON (for trying an app), else the smallest answer that fits the schema. One that may search makes
// a made-up search first.
if (!$desktop && getenv('XEAGENT_FAKE_CLAUDE') === '1')
    Claude::$transport = function (array $body, string $key): array {
        $text = 'A made-up answer at ' . ($body['output_config']['effort'] ?? '?') . ' effort from ' . $body['model'] . '.';
        $schema = $body['output_config']['format']['schema'] ?? null;
        if (is_array($schema))
        {
            $file = (string)getenv('XEAGENT_FAKE_JSON');
            $fill = function (array $s) use (&$fill, $text): mixed {
                if (isset($s['enum']))
                    return $s['enum'][0];
                return match ($s['type'] ?? 'string') {
                    'object' => (object)array_map($fill, $s['properties'] ?? []),
                    'array' => [], 'integer', 'number' => 0, 'boolean' => false, 'null' => null, default => $text,
                };
            };
            $text = $file !== '' && is_file($file) ? trim((string)file_get_contents($file)) : json_encode($fill($schema));
        }
        $e = fn($t, $d) => "event: $t\ndata: " . json_encode(['type' => $t] + $d) . "\n\n";
        $found = '';
        if (isset($body['tools']))
            $found = $e('content_block_start', ['index' => 0, 'content_block' => ['type' => 'server_tool_use', 'id' => 'srvtoolu_fake', 'name' => 'web_search', 'input' => (object)[]]])
                . $e('content_block_delta', ['index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"made up"}']])
                . $e('content_block_stop', ['index' => 0])
                . $e('content_block_start', ['index' => 1, 'content_block' => ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_fake', 'content' => [
                    ['type' => 'web_search_result', 'url' => 'https://example.com/made-up', 'title' => 'A made-up page', 'page_age' => 'May 1, 2026', 'encrypted_content' => 'x'],
                    ['type' => 'web_search_result', 'url' => 'https://example.org/another', 'title' => 'Another <b>made-up</b> page', 'page_age' => null, 'encrypted_content' => 'x']]]]);
        return [200, $e('message_start', ['message' => ['usage' => ['input_tokens' => 120]]]) . $found
            . $e('content_block_start', ['index' => 2, 'content_block' => ['type' => 'text', 'text' => '']])
            . $e('content_block_delta', ['index' => 2, 'delta' => ['type' => 'text_delta', 'text' => $text]])
            . $e('message_delta', ['delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 80, 'server_tool_use' => ['web_search_requests' => $found === '' ? 0 : 1]]])
            . $e('message_stop', [])];
    };

// Trying the drive vault without a drive: XEAGENT_DRIVES=<folder> (outside phpxe-desktop only) = each folder in it is
// a plugged-in drive.
if (!$desktop && ($fake = getenv('XEAGENT_DRIVES')) && is_dir($fake))
{
    @mkdir("$fake/run/media/you", 0700, true);
    Vault::$root = $fake;
    Vault::$mounts = implode("\n", array_map(fn($d) => "/dev/fake $d vfat rw 0 0", glob("$fake/run/media/you/*", GLOB_ONLYDIR) ?: []));
}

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
        if (str_starts_with($path, '/v1/vault/') && $app['status'] !== 'allowed')
            throw new ApiError($app['status'] === 'blocked' ? 'blocked' : 'pending', $app['status'] === 'blocked' ? 'The person blocked this app.' : 'The person hasn\'t allowed this app yet (in xe-agent).', 403);
        if ($method === 'GET' && $path === '/v1/vault/drives')
            json_out(['drives' => $vault->Drives()]);
        if ($method === 'POST' && $path === '/v1/vault/list')
            json_out(['items' => $vault->List($app, body(10_000))]);
        if ($method === 'POST' && $path === '/v1/vault/save')
        {
            $r = $vault->Save($app, body());
            $tray();
            json_out($r);
        }
        if ($method === 'POST' && $path === '/v1/vault/load')
        {
            $r = $vault->Load($app, body(10_000));
            $tray();
            json_out($r);
        }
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
                'approvals' => $gateway->approvals->Waiting(),
                'resets_at' => Clock::Midnight(),
                'profiles' => $gateway->groups->Profiles(),
                'groups' => array_map(fn($g) => $g + ['today' => $usage->Today('group_id', $g['id'])], $gateway->groups->List()),
                'meta' => [
                    'levels' => Effort::LEVELS, 'labels' => Effort::LABELS,
                    'models' => array_map(fn($m) => ['label' => $m['label'], 'in' => $m['in'], 'out' => $m['out']], Models::CLAUDE),
                    'default_model' => Models::DEFAULT, 'desktop' => $desktop, 'abilities' => Models::ABILITIES,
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
                'agents' => array_map(fn($a) => ['id' => $a['id'], 'name' => $a['name'], 'effort' => $a['effort'], 'enabled' => $a['enabled'], 'profile_id' => $a['profile_id'], 'has_key' => $a['has_key'] ?? true], $agents->List()),
                'group' => $gateway->groups->Get($app['group_id'] ?? null),
                'groups' => $gateway->groups->List(),
                'suggestion' => $gateway->groups->Suggestion($app),
            ]);
        case $path === '/api/agents':
            json_out(['agents' => array_map(fn($a) => $agentView($a) + ['days' => $usage->Days(14, 'agent_id', $a['id'])], $agents->List())]);
        case $path === '/api/activity':
            $before = isset($_GET['before']) ? (int)$_GET['before'] : null;
            $col = isset($_GET['app']) ? 'app_id' : (isset($_GET['agent']) ? 'agent_id' : null);
            json_out(['requests' => $usage->Recent(60, $col, $col ? (int)($_GET['app'] ?? $_GET['agent']) : null, $before)]);
        case $path === '/api/approvals':
            json_out(['approvals' => $gateway->approvals->Waiting()]);
        case ($id = $routeId('~^/api/approvals/(\d+)$~')) !== null:
            json_out(['approval' => $gateway->approvals->Get($id) ?? json_out(['error' => 'There\'s no such request.'], 404), 'wait' => Approvals::WAIT]);
        case $path === '/api/vault':
            $vault->Expire();
            json_out(['drives' => $vault->Overview(), 'waiting' => $vault->Waiting(), 'min_password' => Vault::MIN_PASSWORD]);
        case ($id = $routeId('~^/api/vault/requests/(\d+)$~')) !== null:
            $vault->Expire();
            $r = $vault->Get($id) ?? json_out(['error' => 'There\'s no such request.'], 404);
            json_out(['request' => $r, 'drives' => $vault->Choices($r), 'wait' => VaultDesk::WAIT, 'min_password' => Vault::MIN_PASSWORD]);
        case $path === '/api/settings':
            $auto = null;
            if ($desktop)
                try { $auto = Desktop::Autostart(); } catch (\Throwable) { }
            $over = (int)$db->Setting('confirm_over_micros', Gateway::CONFIRM_OVER);
            json_out(['default_limit_usd' => $money((int)$db->Setting('default_limit_micros', 1_000_000)), 'autostart' => $auto, 'data' => $dataDir,
                'confirm_over_usd' => $over < 0 ? null : $money($over)]);
        case str_starts_with($path, '/api/'):
            json_out(['error' => 'No such thing.'], 404);
    }
    if ($path !== '/' && $path !== '/approve' && $path !== '/vault')
        json_out(['error' => 'No such thing.'], 404);
    $tray();
    if (!is_file(dirname(__DIR__) . '/build/index.php'))
    {
        http_response_code(500);
        echo 'Run composer build first.';
        exit;
    }
    header('Cache-Control: no-store');
    (new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context(match ($path) { '/approve' => 'approve', '/vault' => 'vault', default => 'index' })->Execute();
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
                if (array_key_exists('ask', $b))
                    $apps->SetAsk($id, $b['ask'] === '' || $b['ask'] === null ? null : (string)$b['ask']);
                json_out(['ok' => true, 'task' => $apps->TaskById($id)]);
            case ($id = $routeId('~^/api/approvals/(\d+)$~')) !== null:
                $answered = $gateway->approvals->Decide($id, !empty($b['approve']), isset($b['effort']) ? (string)$b['effort'] : null, !empty($b['dont_ask']));
                $p = $gateway->approvals->Get($id);
                $closeApproval($p);
                json_out(['ok' => $answered, 'approval' => $p] + ($answered ? [] : ['note' => 'It was already answered, or it waited too long.']));
            case ($id = $routeId('~^/api/vault/requests/(\d+)$~')) !== null:
                $answered = $vault->Decide($id, $b);
                $r = $vault->Get($id);
                if (!$answered || $r['status'] !== 'waiting')
                    $closeApproval($r ?? []);
                json_out(['ok' => $answered, 'request' => $r] + ($answered ? [] : ['note' => 'It was already answered, or it waited too long.']));
            case $path === '/api/vault/create':
                $key = Vault::Create(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['password'] ?? ''));
                sodium_memzero($key);
                json_out(['ok' => true]);
            case $path === '/api/vault/password':
                Vault::ChangePassword(Vault::Drive((string)($b['drive'] ?? '')), (string)($b['old'] ?? ''), (string)($b['new'] ?? ''));
                json_out(['ok' => true]);
            case $path === '/api/vault/delete':
                $vault->Delete((string)($b['drive'] ?? ''), (string)($b['app'] ?? ''), (string)($b['name'] ?? ''), (string)($b['password'] ?? ''), (string)($b['item_password'] ?? ''));
                json_out(['ok' => true]);
            case $path === '/api/profiles/save':
                json_out(['ok' => true, 'id' => $gateway->groups->SaveProfile((string)($b['name'] ?? ''), isset($b['id']) && $b['id'] ? (int)$b['id'] : null)]);
            case ($id = $routeId('~^/api/profiles/(\d+)/delete$~')) !== null:
                $gateway->groups->DeleteProfile($id);
                json_out(['ok' => true]);
            case $path === '/api/groups/save':
                json_out(['ok' => true, 'id' => $gateway->groups->Save($b, isset($b['id']) && $b['id'] ? (int)$b['id'] : null)]);
            case ($id = $routeId('~^/api/groups/(\d+)/delete$~')) !== null:
                $gateway->groups->Delete($id);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/apps/(\d+)/group$~')) !== null:
                $gateway->groups->Assign($id, isset($b['group_id']) && $b['group_id'] ? (int)$b['group_id'] : null);
                json_out(['ok' => true]);
            case ($id = $routeId('~^/api/apps/(\d+)/suggestion/accept$~')) !== null:
                $app = $apps->Get($id) ?? json_out(['error' => 'There\'s no such app.'], 404);
                $key = trim((string)($b['key'] ?? ''));
                if ($key !== '' && ($problem = Claude::CheckKey($key)) !== null)
                    json_out(['error' => "Anthropic didn't accept that key: $problem"], 422);
                json_out(['ok' => true, 'group_id' => $gateway->groups->Accept($app, ['key' => $key, 'key_from' => isset($b['key_from']) && $b['key_from'] ? (int)$b['key_from'] : null])]);
            case ($id = $routeId('~^/api/apps/(\d+)/suggestion/dismiss$~')) !== null:
                $gateway->groups->Dismiss($id);
                json_out(['ok' => true]);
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
                if (array_key_exists('confirm_over_usd', $b))
                {
                    $m = $b['confirm_over_usd'] === null || $b['confirm_over_usd'] === '' ? -1 : Agents::Micros($b['confirm_over_usd']);
                    if ($m === null)
                        json_out(['error' => 'The amount is in US dollars (0 = ask every time).'], 422);
                    $db->SetSetting('confirm_over_micros', $m);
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
    catch (\RuntimeException $e)
    {
        // The vault's answers: a wrong password, a full or read-only drive, a damaged file.
        json_out(['error' => $e->getMessage()], 422);
    }
}

json_out(['error' => 'No such thing.'], 404);

// endregion
