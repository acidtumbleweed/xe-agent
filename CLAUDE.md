# xe-agent: notes for Claude

A phpxe-desktop app (README.md has what it does and the API): one local gateway that apps of the same OS user call for
AI; it picks one of the person's agents by effort level, priority and budget. PHP 8.2+, phpxe templates (pages/,
components/ → build/ by `composer build`), one plain JS module (public/js/agent.js), SQLite through the `sqlite3`
extension (`Db`; the bundled static PHP has no pdo_sqlite). No Composer packages beyond phpxe + phpxe-desktop.

- **Two doors.** `/v1/*` = apps, only through phpxe-desktop's local API (manifest `localApi`; `LocalApi::IsLocalCall()`;
  the router already refused Origin headers and wrong secrets) + the app's own key (`X-Xe-Agent-Key`, sha256 in
  `apps.key_hash`). `/api/*` = the window: POSTs need `X-Xe-Agent: 1` and a local Host. Never let one reach the other.
  `XEAGENT_OPEN_API` / `XEAGENT_FAKE_CLAUDE` exist only outside phpxe-desktop.
- **Keys** live in `keys.json` (0600) in the data folder, never in the database, a page or a log (`key_hint` = last 4).
  A key is only ever sent to its provider. Apps' keys: only their hash is stored.
- **Routing** (`Gateway::Chat`/`Candidates`): effort = person's task choice > request > app's task default; strict =
  person > request > app; pin = person's task agent > request `agent`. Lanes = `Effort::Ladder` (down only, never up).
  Keep `Reserve()` one `Db::Write` (BEGIN IMMEDIATE): check agent budget + app limit and insert the `running` row
  together, holding `Models::Worst` (prompt estimate + max_tokens at the model's price). `Usage::Expire` frees rows of
  dead workers after `STALE`. Provider errors with `retry` move to the next candidate; a 400 doesn't.
- **Abilities** = `Models::ABILITIES` (vision, schema, search) per model; `Gateway::Needs` = task `needs` + pictures + schema + search,
  candidates without them are dropped (the no_capacity message names the missing one). A new ability = an `ABILITIES`
  entry + the models that have it.
- **Asking first** = `Approvals` (table `approvals`): `Gateway::MustAsk` (task `ask` never/always, else app `costly` or
  request `confirm`, else worst case over setting `confirm_over_micros`); `Options()` = every level with agent + worst
  cost, `best` = asked if it has room, else highest below with room, else nearest above. The call waits in
  `Approvals::Wait` while `onApproval` opens `/approve?id=` as its own always-on-top window; `Decide` only accepts an
  available level. Never let an app pick the effort the person approved. Rejected 403, no answer `not_confirmed` 408.
- **Drive vault** = `Vault` (format/crypto on the drive: `xe-vault/vault.json` = random vault key wrapped by Argon2id
  of the ONE password; items `<app>/<name>.xev` = XChaCha20-Poly1305 with the clear facts line as AD; an item's own
  password = key BLAKE2b(vault key ‖ Argon2id(item pw)); temp + rename writes) + `VaultDesk` (table `vault_requests`):
  /v1/vault/save|load wait like Approvals while `onAsk` opens `/vault?id=`; the waiting call makes a box keypair, the
  window's POST checks the passwords and `box_seal`s {drive, key, lock} to it; the call opens it and NULLs the row.
  Never store a password, the vault key or a save's contents on xe-agent's disk; an app only ever sees its own folder
  (`apps.slug`, lower-cased). Drives = mounts under /run/media, /media (`Vault::$mounts`/`$root` in tests); on Windows `LetterDrives()` = every letter from D on that holds something, but %SystemDrive% (PHP can't ask which are removable, and external disks often say fixed), paths `E:/`, names `E:` (`$letters` in tests); join a drive and the vault's folder with `Vault::Dir()` only. Keep the
  vault tests green; the client's Vault* methods and the README table in step.
- **Profiles and groups** = `Groups` (tables `profiles` (1 = Default, never deleted), `groups`, `agents.profile_id`,
  `apps.group_id`/`suggestion`/`suggestion_status`): `Gateway::AgentsFor($app)` = the group's profile's agents (else
  Default); a pinned agent outside it is refused; `Reserve()` also checks the group's money limit and `Chat` its
  requests (`Usage::Today('group_id')`). A hello's `group` = a suggestion (`Suggest`, one per app); `Accept` makes
  profile + agents + group in one `Write`, the key given or `key_from` (copied from an agent; never sent to the app).
- **Web search** (`search` in a chat: true = 3, at most 10) = Claude's server tool, `Claude::SearchTool`, called directly
  (`allowed_callers`): the default, from code in a container, stops counting a paused turn's searches to `max_uses`.
  `Claude::Turn` takes up `pause_turn` again (content sent back unchanged, max_tokens for the whole turn) and adds the
  usage up; a failure after a paused part still costs that part (`ProviderError::$usage`). `Models::Worst` holds
  `SEARCH` + `SEARCH_TOKENS` per search, read again after each (an estimate, not a limit). With a schema the JSON is the LAST text.
- **Money** is integer micro-dollars everywhere (`Models::Cost`, rounded up); prices in `Models::CLAUDE` from Anthropic's
  pricing (input excludes cache tokens; cache writes 1.25×; Haiku's long-prompt card over 100K). A new model = an entry
  there (+ its prices), nothing else. Days = the computer's time zone (`Clock`), budgets reset at local midnight. On Windows PHP can't ask the zone (it says UTC): `Clock::Windows()` reads the registry with reg.exe (`TimeZoneKeyName` → `WINDOWS_ZONES`, CLDR's names; unknown = the offset in force, `+05:30`), kept an hour in the data folder's zone.txt (`$zoneFile`; `$registry` in tests).
- **Claude calls** (`Claude::Turn` → `Send`): raw HTTP, always streamed (`Sse` puts it back together), `thinking: adaptive`,
  `output_config.effort` = the agent's level, `format` json_schema for `schema`. No server-side `fallbacks` (costs
  stay exact); a refusal is `stop: refusal`. Apps' messages are provider-neutral (`Gateway::Body`): keep the /v1
  format free of Claude-only fields so other providers can be added as another `provider` on agents.
- A new provider = a value in `Agents::PROVIDERS`, a `Send`/`CheckKey` like Claude's, its models with prices, and a
  branch where `Gateway::Chat` calls Claude.
- **Tray**: `Desktop::SetTray` with today's spend and attention while an app waits (`$tray` in index.php, after every
  request via `Gateway::$afterRequest`); a new waiting app also gets a notification.
- **Client** for PHP apps = `client/XeAgent.php` (one file apps copy; needs phpxe-desktop's `LocalApi`). Keep it in step
  with the API and the README table.
- **Both systems**: Linux and Windows (release files = xe-deploy's template, which makes the Windows files too; composer scripts say `@php`; nothing may need a shell, /proc or POSIX file modes: 0600 is asked for and Windows' profile folder does the rest).
- Tests (must stay green, on Windows too): `composer test` (tests/run.php: temp database, `Claude::$transport` fakes the API, `Clock::$now`
  / `$zone` fixed). Browser checks: README "Working on it" + Playwright. The built app: `phpxe-desktop build . --mode
  system -o /tmp/x`, run with `--background` under xvfb-run + dbus-launch, then a PHP script with the client.
