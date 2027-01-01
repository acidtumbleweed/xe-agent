# xe-agent

One local gateway for your apps' AI requests. Your apps ask xe-agent; xe-agent decides which of **your** agents
answers, at what effort, within the budgets and limits you set. Apps never see your API keys, models or budgets.

- **Local only.** It's tied to your OS user: no accounts, no sign-in, nothing listening on the network. The only
  thing it talks to outside your computer is the AI provider of each agent (Anthropic, for Claude).
- **Always there.** It starts when you log in and lives in the tray (closing the window keeps it running; Quit from
  the tray stops it). Where the desktop has no tray, the window stays open, minimised.
- **Agents** = a model + an API key + an **effort level** + a **daily budget** (its pool). You can have several of
  the same model: "Opus, deep" at high effort with $5 a day, "Opus, everyday" at medium with $3, "Haiku, quick" at
  low with $0.50, and a backup in the same lane.
- **Apps** appear when they first say hello and wait until you allow them. Each has daily limits (spending and
  requests) and a list of **tasks** ("caption", "suggest-edit"…), each with the effort the app thinks it needs,
  which you can change per task.

![Today: what was spent, and the agents in their effort lanes](docs/screenshots/overview.png)

| | |
|---|---|
| ![Agents by effort level, in priority order](docs/screenshots/agents.png) | ![An app's limits and tasks: the effort each runs at is yours to change](docs/screenshots/app.png) |
| ![Every request: which agent answered, at what effort, what it cost](docs/screenshots/activity.png) | ![In the dark](docs/screenshots/overview-dark.png) |

It's a [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app (PHP 8.2, SQLite, a plain-JS page).

## How a request is routed

A request names a task, and may ask for an effort level.

1. **Effort**: your choice for the task, else the request's `effort`, else the app's default for the task, else
   medium.
2. **Agents to try**: your pinned agent for the task (or the request's `agent` by name), else the agents at that
   effort level in priority order, then (unless the task is strict: "Refuse" in the window, `strict` from the app)
   the level below, and so on down to low.
3. Each candidate needs room in its **daily budget** for the most this call can cost (the prompt + `max_tokens` at
   its model's price). The call also has to fit the **app's** daily limits. That amount is held while the call is out,
   so two apps can't overspend one pool together, and replaced by what it really cost when the answer comes.
4. If an agent fails on its side (overloaded, rate limited, a bad key, no credit), the next candidate answers.
5. Nobody has room → the app gets `no_capacity` (or `app_limit`) with the reason and when budgets start again
   (midnight, your time).

**Abilities.** Each model says what it can do: `vision` (sees pictures), `schema` (answers in a set format) and `search` (searches the web). A
request only goes to agents that can do what it needs: the task's `needs`, plus `vision` when it sends pictures and
`schema` when it sends a schema, and `search` when it may search. The window shows each agent's abilities.

**Web search.** An app can let the agent search the web for an answer (`search`). The searches run at Anthropic, and
the agent writes them from what the app sent. Each costs $0.01, and what it finds is read as input, again after every
further search: three searches can cost several times the same question without them. What's held for them is a
generous estimate (10,000 tokens per search), not a hard limit; what they really cost is counted afterwards. The approval window says when a
request may search and how often, and Activity how many searches it made. If a key's organization has web search
switched off in the Claude Console, the next agent is tried.

### Asking you first

A costly request waits for you. xe-agent opens a small window of its own (always on top, with a notification) when:
the app calls the task `costly`, or the request says `confirm`, or it could cost more than your "Ask me first over"
amount (Settings; $0.02 to start, off = never by cost). Each task has its own **Ask me first** in the window: as set
(the rules above), always, or never.

The window shows the app, the task, what the app says it's about to do, how many pictures it sends and whether it may search the web, and every
effort level with the agent that would answer and the most it could cost. The best level is picked for you: the one
asked for when it has room, else the highest below it with room (a used-up budget, say), else the nearest above.
Choose another, then **Approve** or **Reject**; "Don't ask again" sets that task to never. The app's call waits up to 5
minutes, then it's refused as not confirmed.

Effort levels, lowest first: `low`, `medium`, `high`, `xhigh`, `max`. When an app doesn't send `max_tokens`, the
level decides: 4096, 8192, 16000, 32000, 64000.

## The drive vault

One encrypted vault on a removable drive that every xe app can keep things in: a backup of an app's settings to move
to another computer, keys, anything. xe-agent is the bridge: an app asks to save or load one of its items, and
xe-agent opens a window of its own (always on top) where you pick the drive and type the vault's **one password**. An
item can have a **password of its own** too; opening it then needs both. The app never sees a password, the vault's
key or another app's items, and you're asked every time.

**Drive vault** in the window lists the drives plugged in (Linux: under `/run/media` and `/media`; Windows: every drive letter from D on but the one Windows is on) and, on each vault, every
app's items (delete one with the password, and its own when it has one). Make a vault there, or let the first app that
saves make one; change its password there (the items stay as they are).

On the drive it's a folder `xe-vault/`: `vault.json` holds the vault's random key locked with your password
(Argon2id + XSalsa20-Poly1305), and each app's items are `xe-vault/<app>/<name>.xev` (XChaCha20-Poly1305, its name,
label, date and size bound to it as clear facts). Names, dates and sizes can be read without the password; what's
inside can't. Nothing keeps a password anywhere; the key reaches the app's waiting call sealed to a one-off key of
that call (`sodium_crypto_box_seal`), so it's never on xe-agent's disk either.

## For app makers

xe-agent offers `/v1/` through phpxe-desktop's **local API**: a running xe-agent advertises its address and a secret
for this run in `$XDG_RUNTIME_DIR/phpxe-desktop/services/com.acidtumbleweed.xeagent.json` (readable only by your
user). Every request carries `X-Phpxe-Secret` (the advert's secret) and, after the hello, `X-Xe-Agent-Key` (your
app's own key). Requests with an `Origin` header (web pages) are refused.

From PHP, copy [`client/XeAgent.php`](client/XeAgent.php) into your app:

```php
use XeAgent\Client\XeAgent;
use XeAgent\Client\XeAgentError;

$ai = XeAgent::Connect('com.example.notes', 'Notes', [
    ['name' => 'summarize', 'label' => 'Summarize a note', 'effort' => 'low'],
    ['name' => 'rewrite', 'label' => 'Rewrite in another tone', 'effort' => 'high', 'strict' => true],
], Desktop::DataDir() . '/xe-agent.key');

if ($ai === null) { /* xe-agent isn't running: hide the AI features */ }

try {
    $r = $ai->Ask('summarize', $note, ['system' => 'Summarize in two sentences.']);
    echo $r['text'];
} catch (XeAgentError $e) {
    // $e->type: pending | blocked | rejected | not_confirmed | app_limit | no_capacity | bad_request | provider_error | unavailable
}

$tags = $ai->Ask('tags', 'Tag this photo.', [
    'images' => ['/path/photo.jpg'],
    'schema' => ['type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
                 'required' => ['tags'], 'additionalProperties' => false],
])['data']['tags'];
```

### The API

| | |
|---|---|
| `POST /v1/hello` | `{app, name, description?, tasks: [{name, label?, description?, effort?, strict?, needs?, costly?}], group?: {name, description?, limit_usd?, agents: [{model, effort, budget_usd}] (1–6)}}` (`needs`: a list of abilities, `vision` / `schema` / `search`; `costly`: always ask the person first; `group`: a group the app suggests, once per app: the person accepts it with a key of theirs, or not) → `{app, status, tasks, key?, group, suggestion}` (`group` = the name of its group or null; `suggestion` = '' / waiting / used / dismissed). Say it at every start (it keeps your tasks current). `key` comes only when one is issued: keep it. Without your key (lost, or someone else using your id) a new key is issued and the app waits for the person again. |
| `GET /v1/status` | `{status, limit_reached, requests_today, tasks: [{name, effort, strict, changed}], levels: {low: bool, …}, abilities: {vision: bool, schema: bool, search: bool}, resets_at}`: which effort levels have room right now and which abilities some agent offers. |
| `POST /v1/chat` | `{task, messages: [{role, content}], system?, schema?, max_tokens?, effort?, strict?, agent?, summary?, confirm?, cache?, search?}` → `{id, text, data?, sources?, searches?, stop, effort, asked_effort, stepped_down, agent, usage: {input_tokens, output_tokens}, cost_usd}`. `content` is text or a list of `{type: "text", text}` / `{type: "image", media_type, data}` (base64 JPEG, PNG, GIF, WebP). The last message is the user's. With `schema` (a JSON schema of an object) the answer is that JSON, parsed in `data`. `stop`: `end`, `max_tokens` (cut short) or `refusal` (the model declined; `text` is empty). `summary` = one line for the person when they're asked first (what you're about to do); `confirm: true` = ask them whatever it costs. `cache: true` = the same long `system` comes again soon (a look-up loop, a chat): it's cached with a breakpoint at its end, and so is the conversation, so later calls pay a tenth for what they repeat (a one-off pays a quarter more for the write, so leave it off then). `search: true` (3 searches at most) or a number up to 10 = the agent may search the web; `sources` = the pages found, `[{url, title, age, cited}]`, those the answer cites first (with a `schema` none is marked: the JSON carries no citations). Show them with the answer, as text: they're other people's. `effort` in the answer is the level they approved. |
| `GET /v1/vault/drives` | `{drives: [{path, name, writable, vault}]}`: the removable drives plugged in. |
| `POST /v1/vault/list` | `{drive?}` → `{items: [{drive, drive_name, name, label, saved, bytes, locked}]}`: your app's own items in the vaults plugged in. No password needed: only these facts. |
| `POST /v1/vault/save` | `{name, data, label?, drive?, protect?}` → `{saved: {drive, name, label, saved, bytes, locked}}`. `name`: letters, digits, `.` `_` `-` (64 at most); `data`: base64, 20 MB at most; `label`: what the person reads; `drive`: a path from `/v1/vault/drives` (else they pick); `protect`: suggest a password of its own. Waits (up to 5 minutes) while the person opens the vault. An item of that name is replaced. |
| `POST /v1/vault/load` | `{name, drive?}` → `{data (base64), name, label, saved, bytes, locked, drive}`. Waits like save. |

Errors are `{error: {type, message, resets_at?}}` with a status: `unknown_app` 401, `pending` / `blocked` / `rejected` (the person said no) 403,
`not_confirmed` 408 (nobody answered in time), the vault's `not_found` / `no_drive` 404, `drive_error` 500, `too_large` 413,
`bad_request` 422, `app_limit` 429, `no_capacity` 503, `provider_error` 502.

## Profiles and groups

A **profile** is a set of agents (Default always exists): say cheap Haiku agents at low to high effort for everyday
apps, and Opus for coding. A **group** puts apps together: they use its profile's agents only and share its daily
limits (spending and requests), on top of each app's own. An app in no group uses the Default profile. An app may
**suggest a group** in its hello (one per app): the person sees it on the app's page and makes it (a profile with
those agents, a group, the app in it), choosing the key its agents use: a new one, or one an agent already has.

## Working on it

```bash
composer install
composer build                      # pages/ + components/ → build/
composer test                       # tests/run.php: routing, budgets, limits, failover, keys (no network)
XEAGENT_DATA=/tmp/xa XEAGENT_OPEN_API=1 XEAGENT_FAKE_CLAUDE=1 PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8190 -t public
phpxe-desktop run .                 # as the desktop app
```

`XEAGENT_OPEN_API=1` lets `/v1/` through without the local API's secret, and `XEAGENT_FAKE_CLAUDE=1` answers with
made-up replies and accepts any `sk-ant-…` key; `XEAGENT_DRIVES=<folder>` makes each folder in
`<folder>/run/media/you/` a plugged-in drive for the vault; a request with a schema gets the JSON in the file named by
`XEAGENT_FAKE_JSON` (to try an app's handling), else the smallest answer that fits, and one that may search a made-up search with two pages. They work only outside
phpxe-desktop. An app run in a browser finds this xe-agent through an advert you write yourself: a
`phpxe-desktop/services/com.acidtumbleweed.xeagent.json` (`id`, `url` http://127.0.0.1:8190, any `secret`, the
server's `pid`) under the `XDG_RUNTIME_DIR` you give the app.

Releases: push a tag `v<version>` (the same as `phpxe-desktop.json`'s version); GitHub Actions builds and signs the
file (`.github/workflows/release.yml`, `bin/release.sh`).

## On Windows

xe-agent runs the same way (`xe-agent-windows-x86_64.exe`, from xe-market): an icon in the notification area, started
at sign-in, apps reaching it through phpxe-desktop's local API. What differs:

- **Days** follow Windows' time zone, read from the registry (PHP itself only knows UTC there) and checked again every
  hour, so budgets reset at your local midnight.
- **The drive vault** offers every drive letter from D on that holds something, except the drive Windows is on. Windows
  doesn't tell PHP which drives are removable, and external disks often call themselves fixed, so a second internal
  partition is offered too: pick the drive you mean.
- **Keys** (`keys.json`) are private because your profile folder is; there are no file modes to set.
- xe-agent calls its provider with its own PHP. A firewall that decides per program has to allow it, or calls to the
  provider fail: see [phpxe-desktop's Windows guide](https://github.com/acidtumbleweed/phpxe-desktop/blob/main/docs/WINDOWS.md#security-software).

## Where things are

| Path | |
|---|---|
| `public/index.php` | The front controller: `/v1` for apps, `/api` for the window, the page. |
| `src/Gateway.php` | The `/v1` API: hello, status, chat; routing by effort, holding budgets, failover. |
| `src/Agents.php`, `src/Models.php`, `src/Effort.php` | Agents (keys in `keys.json`, 0600), models and prices, effort levels. |
| `src/Apps.php` | Apps, their keys, status, limits and tasks. |
| `src/Approvals.php`, `pages/approve.html`, `public/js/approve.js` | Requests waiting for you, and their window. |
| `src/Vault.php`, `src/VaultDesk.php`, `pages/vault.html`, `public/js/vault.js` | The drive vault (its format and crypto), apps' requests to it, and the window where you open it. |
| `src/Usage.php` | What was spent, per day (your time zone, `src/Clock.php`). |
| `src/Claude.php`, `src/Sse.php`, `src/ProviderError.php` | The Claude API (streamed, raw HTTP). |
| `src/Db.php` | SQLite (`agent.sqlite` in the data folder). |
| `pages/`, `components/`, `public/js/agent.js`, `public/app.css` | The window. |
| `client/XeAgent.php` | The client for PHP apps. |
