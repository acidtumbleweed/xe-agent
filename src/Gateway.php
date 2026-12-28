<?php

namespace XeAgent;

/**
 * The /v1 API apps call. Apps never see agents, models or budgets: they name a task and, if they like, an effort;
 * xe-agent decides who answers, or says no.
 *
 * Which effort: the person's choice for the task > the request's `effort` > the task's default from the app > medium.
 * Strict (must run at exactly that level): the person's choice > the request's `strict` > the task's default.
 * Which agent: the person's pinned agent for the task > the request's `agent` (by name) > the lanes: the agents at
 * the effort level by priority, then (unless strict) the level below, and so on down to low. An agent is skipped when
 * it's switched off, has no key, or its day's budget can't hold the most this call can cost; the call is refused when
 * the app's own daily limits can't. When an agent fails on its side (overloaded, rate limited, a bad key), the next
 * candidate answers.
 *
 * Abilities: a request only goes to agents whose model has what it needs (the task's `needs`, `vision` when it sends
 * pictures, `schema` when it asks for one, `search` when it may search the web).
 *
 * Asking first: a costly request (the task is `costly`, the request says `confirm`, or it could cost more than the
 * person's setting `confirm_over_micros`; the person's task choice `ask` always | never wins) waits for the person to
 * approve it in xe-agent, at an effort level they pick (Approvals): the highest level at or below the one asked for
 * that has room is offered first. Rejected = `rejected`, unanswered = `not_confirmed`.
 */
final class Gateway
{
    /** Everything an app sends at once, base64 pictures included. */
    public const MAX_BODY = 32_000_000;
    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    /** Tokens counted for a picture before it's sent (the API counts at most ~1,600 for a full-size one). */
    public const IMAGE_TOKENS = 2000;

    /** Web searches: how many `search: true` allows, and the most an app can ask for. */
    public const SEARCHES = 3;
    public const MAX_SEARCHES = 10;

    /** Asking first: over this, by default (micro-dollars, the most a request could cost; below 0 = never by cost). */
    public const CONFIRM_OVER = 20_000;

    /** Called after every answer or refusal (the window's tray tooltip). */
    public ?\Closure $afterRequest = null;
    /** Called with a new approval (index.php opens its window); and with one that has ended (it closes it). */
    public ?\Closure $onApproval = null;
    public ?\Closure $onApprovalEnded = null;
    /** Called while an approval waits (tests answer it there). */
    public ?\Closure $whileWaiting = null;
    public int $approvalWait = Approvals::WAIT;
    public readonly Approvals $approvals;
    public readonly Groups $groups;

    public function __construct(public readonly Db $db, public readonly Apps $apps, public readonly Agents $agents, public readonly Usage $usage)
    {
        $this->approvals = new Approvals($db);
        $this->groups = new Groups($db, $agents);
    }

    /** The agents an app's requests may use: its group's profile (Default for an app in no group). */
    public function AgentsFor(array $app): array
    {
        $profile = $this->groups->ProfileOf($app);
        return array_values(array_filter($this->agents->List(), fn($a) => $a['profile_id'] === $profile));
    }

    /** POST /v1/hello */
    public function Hello(array $in, ?string $key): array
    {
        $r = $this->apps->Hello($in, $key);
        $this->groups->Suggest($r['app']['id'], $in['group'] ?? null);
        $r['app'] = $this->apps->Get($r['app']['id']);
        $out = ['app' => $r['app']['slug'], 'status' => $r['app']['status'], 'tasks' => $this->TaskList($r['app']['id'])];
        if ($r['key'] !== null)
            $out['key'] = $r['key'];
        $out['message'] = self::StatusMessage($r['app']['status']);
        $out['group'] = $this->groups->Get($r['app']['group_id'])['name'] ?? null;
        $out['suggestion'] = $r['app']['suggestion_status'] ?: null;
        return $out + ['new' => $r['new']];
    }

    /** GET /v1/status: the app's standing, its tasks and which effort levels can answer now. */
    public function Status(array $app): array
    {
        $today = $this->usage->Today('app_id', $app['id']);
        $limitReached = ($app['limit_micros'] > 0 && $today['spent'] + $today['held'] >= $app['limit_micros'])
            || ($app['limit_requests'] > 0 && $today['requests'] >= $app['limit_requests']);
        $levels = [];
        foreach (Effort::LEVELS as $level)
            $levels[$level] = false;
        $abilities = [];
        foreach ($this->AgentsFor($app) as $a)
            if ($a['enabled'] && $a['has_key'])
            {
                $abilities = array_merge($abilities, $a['abilities']);
                $t = $this->usage->Today('agent_id', $a['id']);
                if ($t['spent'] + $t['held'] < $a['budget_micros'])
                    $levels[$a['effort']] = true;
            }
        return [
            'app' => $app['slug'], 'status' => $app['status'], 'message' => self::StatusMessage($app['status']),
            'limit_reached' => $limitReached, 'requests_today' => $today['requests'],
            'tasks' => $this->TaskList($app['id']), 'levels' => $levels,
            'abilities' => array_values(array_intersect(array_keys(Models::ABILITIES), $abilities)), 'resets_at' => gmdate('c', Clock::Midnight()),
        ];
    }

    /**
     * POST /v1/chat. $in: task, messages, system?, schema?, max_tokens?, effort?, strict?, agent?, confirm?, summary?, search?
     * @return array text, data (with a schema), sources (with search), stop (end | max_tokens | refusal), effort, stepped_down, agent, usage, cost_usd
     */
    public function Chat(array $app, array $in): array
    {
        self::Allowed($app);
        $taskName = (string)($in['task'] ?? '');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/', $taskName))
            throw new ApiError('bad_request', 'Name the task ("task": e.g. "caption"); say hello with your tasks first.', 422);
        $asked = $in['effort'] ?? null;
        if ($asked !== null && !Effort::Valid($asked))
            throw new ApiError('bad_request', '"effort" is one of ' . implode(', ', Effort::LEVELS) . '.', 422);
        $task = $this->apps->Task($app['id'], $taskName)
            ?? $this->apps->DeclareTask($app['id'], ['name' => $taskName, 'effort' => $asked ?? Effort::DEFAULT]);
        $effort = $task['effort'] ?? $asked ?? $task['app_effort'];
        $strict = $task['strict'] ?? (isset($in['strict']) ? (bool)$in['strict'] : $task['app_strict']);
        $body = self::Body($in);
        $prompt = self::EstimateTokens($body);
        $needs = self::Needs($task, $body, $in);
        $searches = self::Searches($in);

        $refuse = function (string $type, string $message, int $status, array $extra = []) use ($app, $taskName, $effort): never {
            $this->db->Exec("INSERT INTO requests (app_id, task, asked_effort, status, reason, day, started_at, finished_at) VALUES (?, ?, ?, 'refused', ?, ?, ?, ?)",
                [$app['id'], $taskName, $effort, $message, Clock::Today(), Clock::Stamp(), Clock::Stamp()]);
            $this->After();
            throw new ApiError($type, $message, $status, $extra);
        };

        $today = $this->usage->Today('app_id', $app['id']);
        if ($app['limit_requests'] > 0 && $today['requests'] >= $app['limit_requests'])
            $refuse('app_limit', "{$app['name']} has made its {$app['limit_requests']} requests for today.", 429, ['resets_at' => gmdate('c', Clock::Midnight())]);
        $group = $this->groups->Get($app['group_id']);
        if ($group !== null && $group['limit_requests'] > 0 && $this->usage->Today('group_id', $group['id'])['requests'] >= $group['limit_requests'])
            $refuse('app_limit', "The {$group['name']} group has made its {$group['limit_requests']} requests for today.", 429, ['resets_at' => gmdate('c', Clock::Midnight())]);

        $able = fn(array $list) => array_values(array_filter($list, fn($a) => !array_diff($needs, $a['abilities'])));
        $all = $this->Candidates($app, $task, $in['agent'] ?? null, $effort, $strict);
        $candidates = $able($all);
        if ($candidates === [])
            $refuse('no_capacity', $all !== [] ? 'None of your agents that could take it ' . self::NeedsText($needs) . '.'
                : ($strict ? "No agent works at $effort effort (and this task must run at it)." : "No agent works at $effort effort or below."), 503);

        if ($this->MustAsk($task, $in, $candidates[0], $prompt))
        {
            [$options, $best] = $this->Options($app, $task, $in, $needs, $prompt, $effort, $strict);
            if ($best === null)
                $refuse('no_capacity', 'No agent has room for it today.', 503, ['resets_at' => gmdate('c', Clock::Midnight())]);
            $summary = trim(mb_substr(preg_replace('/\s+/u', ' ', (string)($in['summary'] ?? '')), 0, 300));
            $id = $this->approvals->Create($app['id'], $taskName, $summary, self::Pictures($body), $effort, $options, $best, $searches);
            if ($this->onApproval !== null)
                try { ($this->onApproval)($this->approvals->Get($id)); } catch (\Throwable) { }
            $p = $this->approvals->Wait($id, $this->approvalWait, 0.25, $this->whileWaiting);
            if ($this->onApprovalEnded !== null)
                try { ($this->onApprovalEnded)($p); } catch (\Throwable) { }
            if ($p['status'] === 'rejected')
                $refuse('rejected', 'You said no to this in xe-agent.', 403);
            if ($p['status'] !== 'approved')
                $refuse('not_confirmed', 'Nobody answered in xe-agent in time, so it wasn\'t sent.', 408);
            if ($p['dont_ask'] ?? false)
                $this->apps->SetAsk($task['id'], 'never');
            // The person's level: that one first, then (unless the task is strict) below it if it fails there.
            $effort = (string)$p['effort'];
            $candidates = $able($this->Candidates($app, $task, $in['agent'] ?? null, $effort, $strict));
        }

        $why = [];
        $appLimited = false;
        foreach ($candidates as $agent)
        {
            $maxTokens = self::MaxTokens($in, $agent);
            $worst = Models::Worst($agent['model'], $prompt, $maxTokens, $searches);
            $row = $this->Reserve($app, $agent, $taskName, $effort, $worst, $why, $appLimited);
            if ($row === null)
                continue;
            $started = microtime(true);
            try
            {
                $message = Claude::Turn((string)$this->agents->Key($agent['id']), $agent['model'], $body + ($searches ? ['tools' => [Claude::SearchTool($searches)]] : []) + [
                    'max_tokens' => $maxTokens,
                    'thinking' => ['type' => 'adaptive'],
                    'output_config' => ['effort' => $agent['effort']] + (isset($in['schema']) ? ['format' => ['type' => 'json_schema', 'schema' => $in['schema']]] : []),
                ]);
            }
            catch (ProviderError $e)
            {
                $this->Finish($row, 'error', $e->getMessage(), $e->usage, $agent, $started, self::Cost($agent, $e->usage));
                if (str_starts_with($e->type, 'agent_'))
                    $this->agents->Failed($agent['id'], $e->getMessage());
                if ($e->retry)
                {
                    $why[] = "{$agent['name']}: " . $e->getMessage();
                    continue;
                }
                $this->After();
                throw new ApiError($e->status === 400 ? 'bad_request' : 'provider_error', $e->getMessage(), $e->status === 400 ? 422 : 502);
            }
            $this->agents->Worked($agent['id']);
            $u = $message['usage'] ?? [];
            $cost = self::Cost($agent, $u);
            $stop = match ($message['stop_reason'] ?? '') {
                'max_tokens' => 'max_tokens',
                'refusal' => 'refusal',
                default => 'end',
            };
            $this->Finish($row, 'ok', '', $u, $agent, $started, $cost, $stop);
            $this->After();
            $text = self::Text($message['content'] ?? [], isset($in['schema']));
            $out = [
                'id' => $row,
                'text' => $stop === 'refusal' ? '' : $text,
                'stop' => $stop,
                'effort' => $agent['effort'],
                'asked_effort' => $effort,
                'stepped_down' => Effort::Rank($agent['effort']) < Effort::Rank($effort),
                'agent' => $agent['name'],
                'usage' => ['input_tokens' => (int)($u['input_tokens'] ?? 0) + (int)($u['cache_read_input_tokens'] ?? 0) + (int)($u['cache_creation_input_tokens'] ?? 0), 'output_tokens' => (int)($u['output_tokens'] ?? 0)],
                'cost_usd' => round($cost / 1_000_000, 6),
            ];
            if ($searches)
                $out += ['searches' => (int)($u['searches'] ?? 0), 'sources' => self::Sources($message['content'] ?? [])];
            if (isset($in['schema']))
                $out['data'] = $stop === 'end' ? json_decode($text, true) : null;
            return $out;
        }
        if ($appLimited)
            $refuse('app_limit', $group !== null && in_array("the {$group['name']} group's daily limit", $why, true)
                ? "The {$group['name']} group has reached its daily spending limit." : "{$app['name']} has reached its daily spending limit.", 429, ['resets_at' => gmdate('c', Clock::Midnight())]);
        $refuse('no_capacity', 'No agent can take this now: ' . implode('; ', array_slice($why, 0, 6)) . '.', 503, ['resets_at' => gmdate('c', Clock::Midnight())]);
    }

    /** Whether the person is asked first (see the class comment). */
    private function MustAsk(array $task, array $in, array $first, int $prompt): bool
    {
        if (($task['ask'] ?? null) === 'never')
            return false;
        if (($task['ask'] ?? null) === 'always' || $task['app_costly'] || !empty($in['confirm']))
            return true;
        $over = (int)$this->db->Setting('confirm_over_micros', self::CONFIRM_OVER);
        return $over >= 0 && Models::Worst($first['model'], $prompt, self::MaxTokens($in, $first), self::Searches($in)) > $over;
    }

    /**
     * Every effort level for the approval: whether it can take the request now (an able agent with room in its
     * budget, and room in the app's limit), which agent, the most it could cost. And the level offered first.
     * @return array{0: list<array{level: string, label: string, available: bool, agent: string, worst: int, why: string}>, 1: ?string}
     */
    public function Options(array $app, array $task, array $in, array $needs, int $prompt, string $effort, bool $strict): array
    {
        $pin = $task['agent_id'] !== null ? $this->agents->Get($task['agent_id']) : null;
        $all = $pin !== null ? [$pin] : $this->AgentsFor($app);
        $appToday = $app['limit_micros'] > 0 ? $this->usage->Today('app_id', $app['id']) : null;
        $options = [];
        foreach (Effort::LEVELS as $level)
        {
            $o = ['level' => $level, 'label' => Effort::LABELS[$level], 'available' => false, 'agent' => '', 'worst' => 0, 'why' => 'No agent works at this level.'];
            $lane = array_filter($all, fn($a) => $a['effort'] === $level && $a['enabled'] && $a['has_key']);
            if ($lane && !array_filter($lane, fn($a) => !array_diff($needs, $a['abilities'])))
                $o['why'] = 'Its agents can\'t ' . self::NeedsText($needs, false) . '.';
            foreach ($lane as $a)
            {
                if (array_diff($needs, $a['abilities']))
                    continue;
                $worst = Models::Worst($a['model'], $prompt, self::MaxTokens($in, $a), self::Searches($in));
                $t = $this->usage->Today('agent_id', $a['id']);
                if ($t['spent'] + $t['held'] + $worst > $a['budget_micros'])
                {
                    $o['why'] = 'Today\'s budget is used up.';
                    continue;
                }
                if ($appToday !== null && $appToday['spent'] + $appToday['held'] + $worst > $app['limit_micros'])
                {
                    $o['why'] = "{$app['name']}'s daily limit is reached.";
                    continue;
                }
                $o = ['level' => $level, 'label' => Effort::LABELS[$level], 'available' => true, 'agent' => $a['name'], 'worst' => $worst, 'why' => ''];
                break;
            }
            $options[] = $o;
        }
        $free = array_column(array_filter($options, fn($o) => $o['available']), 'level');
        $best = null;
        foreach (Effort::Ladder($effort, $strict) as $level)
            if (in_array($level, $free, true))
                return [$options, $level];
        // Nothing at what was asked (or below it, when it may step down): the nearest level above with room, else
        // (a strict task) the nearest below.
        foreach ($free as $level)
            if (Effort::Rank($level) > Effort::Rank($effort))
                return [$options, $level];
        $best = $free === [] ? null : $free[count($free) - 1];
        return [$options, $best];
    }

    private static function MaxTokens(array $in, array $agent): int
    {
        return min((int)($in['max_tokens'] ?? 0) ?: Effort::MAX_TOKENS[$agent['effort']], Models::CLAUDE[$agent['model']]['max_out']);
    }

    /** The web searches a request may make: 0, or 1 to MAX_SEARCHES. */
    private static function Searches(array $in): int
    {
        $s = $in['search'] ?? false;
        return $s === true ? self::SEARCHES : (int)$s;
    }

    private static function Cost(array $agent, array $u): int
    {
        return Models::Cost($agent['model'], (int)($u['input_tokens'] ?? 0), (int)($u['output_tokens'] ?? 0),
            (int)($u['cache_read_input_tokens'] ?? 0), (int)($u['cache_creation_input_tokens'] ?? 0), (int)($u['searches'] ?? 0));
    }

    /** The answer's text: what comes after the last search ("Let me look that up" isn't it); for JSON the last text alone. */
    private static function Text(array $content, bool $json): string
    {
        $all = [];
        $after = [];
        foreach ($content as $b)
            if (($b['type'] ?? '') === 'web_search_tool_result')
                $after = [];
            elseif (($b['type'] ?? '') === 'text')
                $all[] = $after[] = $b['text'] ?? '';
        return $json ? (string)end($all) : implode('', $after ?: $all);
    }

    /**
     * The pages the searches found, those the answer cites first (an answer with a schema cites none).
     * @return list<array{url: string, title: string, age: string, cited: bool}> at most 20
     */
    private static function Sources(array $content): array
    {
        $out = [];
        $add = function (mixed $s, bool $cited) use (&$out) {
            $url = $s['url'] ?? null;
            if (!is_string($url) || strlen($url) > 2000 || !preg_match('~^https?://[^\s/]~i', $url))
                return;
            $out[$url] ??= ['url' => $url, 'title' => '', 'age' => '', 'cited' => false];
            $out[$url]['title'] = $out[$url]['title'] ?: mb_substr((string)($s['title'] ?? ''), 0, 300);
            $out[$url]['age'] = $out[$url]['age'] ?: mb_substr((string)($s['page_age'] ?? ''), 0, 60);
            $out[$url]['cited'] = $out[$url]['cited'] || $cited;
        };
        foreach ($content as $b)
        {
            // A search that failed has one error there, not a list.
            if (($b['type'] ?? '') === 'web_search_tool_result' && is_array($b['content'] ?? null) && array_is_list($b['content']))
                foreach ($b['content'] as $r)
                    $add($r, false);
            foreach (($b['type'] ?? '') === 'text' ? $b['citations'] ?? [] : [] as $c)
                $add($c, true);
        }
        $out = array_values($out);
        usort($out, fn($a, $b) => $b['cited'] <=> $a['cited']);
        return array_slice($out, 0, 20);
    }

    /** What a request needs: the task's needs, vision for pictures, schema for a schema, search. @return list<string> */
    public static function Needs(array $task, array $body, array $in): array
    {
        $needs = $task['needs'] ?? [];
        if (self::Pictures($body) > 0)
            $needs[] = 'vision';
        if (isset($in['schema']))
            $needs[] = 'schema';
        if (self::Searches($in))
            $needs[] = 'search';
        return array_values(array_unique($needs));
    }

    private static function NeedsText(array $needs, bool $long = true): string
    {
        $words = array_map(fn($n) => ['vision' => 'see pictures', 'schema' => 'answer in a set format', 'search' => 'search the web'][$n] ?? $n, $needs);
        return ($long ? 'can ' : '') . implode(' and ', $words);
    }

    private static function Pictures(array $body): int
    {
        $n = 0;
        foreach ($body['messages'] as $m)
            if (is_array($m['content']))
                foreach ($m['content'] as $p)
                    $n += $p['type'] === 'image' ? 1 : 0;
        return $n;
    }

    /** The agents to try, in order. @return list<array> */
    public function Candidates(array $app, array $task, mixed $agentName, string $effort, bool $strict): array
    {
        $pin = null;
        if ($task['agent_id'] !== null)
            $pin = $this->agents->Get($task['agent_id']);
        elseif (is_string($agentName) && $agentName !== '')
        {
            // An app may name an agent, but only one of its own profile's.
            $pin = $this->agents->ByName($agentName);
            if ($pin !== null && $pin['profile_id'] !== $this->groups->ProfileOf($app))
                $pin = null;
            if ($pin === null)
                throw new ApiError('bad_request', "There's no agent called $agentName.", 422);
        }
        if ($pin !== null)
            return $pin['enabled'] && $pin['has_key'] ? [$pin] : [];
        $all = $this->AgentsFor($app);
        $out = [];
        foreach (Effort::Ladder($effort, $strict) as $level)
            foreach ($all as $a)
                if ($a['effort'] === $level && $a['enabled'] && $a['has_key'])
                    $out[] = $a;
        return $out;
    }

    /**
     * Holds $worst against the agent's budget and the app's limit, in one write: a `running` row, or null with the
     * reason added to $why (and $appLimited set when it was the app's limit).
     */
    private function Reserve(array $app, array $agent, string $task, string $effort, int $worst, array &$why, bool &$appLimited): ?int
    {
        $this->usage->Expire();
        return $this->db->Write(function (Db $db) use ($app, $agent, $task, $effort, $worst, &$why, &$appLimited) {
            $a = $this->usage->Today('agent_id', $agent['id']);
            if ($a['spent'] + $a['held'] + $worst > $agent['budget_micros'])
            {
                $left = max(0, $agent['budget_micros'] - $a['spent'] - $a['held']);
                $why[] = sprintf('%s has $%.2f of its $%.2f left today (this could cost up to $%.2f)', $agent['name'], $left / 1e6, $agent['budget_micros'] / 1e6, $worst / 1e6);
                return null;
            }
            if ($app['limit_micros'] > 0)
            {
                $p = $this->usage->Today('app_id', $app['id']);
                if ($p['spent'] + $p['held'] + $worst > $app['limit_micros'])
                {
                    $appLimited = true;
                    $why[] = "{$app['name']}'s daily limit";
                    return null;
                }
            }
            $group = $this->groups->Get($app['group_id']);
            if ($group !== null && $group['limit_micros'] > 0)
            {
                $g = $this->usage->Today('group_id', $group['id']);
                if ($g['spent'] + $g['held'] + $worst > $group['limit_micros'])
                {
                    $appLimited = true;
                    $why[] = "the {$group['name']} group's daily limit";
                    return null;
                }
            }
            return $db->Exec("INSERT INTO requests (app_id, task, agent_id, agent_name, model, asked_effort, effort, status, reserved_micros, day, started_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'running', ?, ?, ?)",
                [$app['id'], $task, $agent['id'], $agent['name'], $agent['model'], $effort, $agent['effort'], $worst, Clock::Today(), Clock::Stamp()]);
        });
    }

    private function Finish(int $row, string $status, string $reason, array $u, array $agent, float $started, int $cost = 0, string $stop = ''): void
    {
        $this->db->Exec('UPDATE requests SET status = ?, reason = ?, cost_micros = ?, input_tokens = ?, output_tokens = ?, cache_read = ?, cache_write = ?, searches = ?, stop = ?, finished_at = ?, ms = ? WHERE id = ?', [
            $status, mb_substr($reason, 0, 500), $cost, (int)($u['input_tokens'] ?? 0), (int)($u['output_tokens'] ?? 0),
            (int)($u['cache_read_input_tokens'] ?? 0), (int)($u['cache_creation_input_tokens'] ?? 0), (int)($u['searches'] ?? 0), $stop, Clock::Stamp(),
            (int)round((microtime(true) - $started) * 1000), $row,
        ]);
    }

    private function After(): void
    {
        if ($this->afterRequest !== null)
            try { ($this->afterRequest)(); } catch (\Throwable) { }
    }

    /** The provider's request body from the app's neutral one (no model, effort or max_tokens yet). */
    public static function Body(array $in): array
    {
        $messages = $in['messages'] ?? null;
        if (!is_array($messages) || $messages === [] || !array_is_list($messages))
            throw new ApiError('bad_request', '"messages" is a list of {role, content}.', 422);
        $out = [];
        foreach ($messages as $i => $m)
        {
            $role = $m['role'] ?? null;
            if (!in_array($role, ['user', 'assistant'], true))
                throw new ApiError('bad_request', "messages[$i].role is user or assistant.", 422);
            $out[] = ['role' => $role, 'content' => self::Content($m['content'] ?? null, "messages[$i]")];
        }
        if ($out[count($out) - 1]['role'] !== 'user')
            throw new ApiError('bad_request', 'The last message must be the user\'s.', 422);
        $body = ['messages' => $out];
        if (isset($in['system']))
        {
            if (!is_string($in['system']))
                throw new ApiError('bad_request', '"system" is text.', 422);
            if (trim($in['system']) !== '')
                $body['system'] = $in['system'];
        }
        // cache: the app sends the same long system prompt again and again (a look-up loop, a chat): a breakpoint at
        // its end, and automatic caching for the conversation after it. Only on request: a one-off pays 1.25× to write.
        if (!empty($in['cache']))
        {
            if (isset($body['system']))
                $body['system'] = [['type' => 'text', 'text' => $body['system'], 'cache_control' => ['type' => 'ephemeral']]];
            $body['cache_control'] = ['type' => 'ephemeral'];
        }
        if (isset($in['schema']) && (!is_array($in['schema']) || ($in['schema']['type'] ?? null) !== 'object'))
            throw new ApiError('bad_request', '"schema" is a JSON schema whose type is object.', 422);
        if (isset($in['max_tokens']) && (!is_int($in['max_tokens']) || $in['max_tokens'] < 1))
            throw new ApiError('bad_request', '"max_tokens" is a whole number above 0.', 422);
        $s = $in['search'] ?? false;
        if (!is_bool($s) && (!is_int($s) || $s < 0 || $s > self::MAX_SEARCHES))
            throw new ApiError('bad_request', '"search" is true, or the most searches it may make (up to ' . self::MAX_SEARCHES . ').', 422);
        return $body;
    }

    private static function Content(mixed $c, string $where): array|string
    {
        if (is_string($c))
        {
            if (trim($c) === '')
                throw new ApiError('bad_request', "$where.content is empty.", 422);
            return $c;
        }
        if (!is_array($c) || $c === [] || !array_is_list($c))
            throw new ApiError('bad_request', "$where.content is text or a list of parts.", 422);
        $parts = [];
        foreach ($c as $j => $p)
        {
            $type = $p['type'] ?? null;
            if ($type === 'text' && is_string($p['text'] ?? null) && $p['text'] !== '')
                $parts[] = ['type' => 'text', 'text' => $p['text']];
            elseif ($type === 'image' && in_array($p['media_type'] ?? null, self::IMAGE_TYPES, true) && is_string($p['data'] ?? null) && preg_match('~^[A-Za-z0-9+/=\s]+$~', $p['data']))
                $parts[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $p['media_type'], 'data' => preg_replace('/\s+/', '', $p['data'])]];
            else
                throw new ApiError('bad_request', "$where.content[$j] is {type: text, text} or {type: image, media_type, data (base64)}.", 422);
        }
        return $parts;
    }

    /** A generous guess at the prompt's tokens (about 3 bytes a token; a picture as IMAGE_TOKENS). */
    public static function EstimateTokens(array $body): int
    {
        $images = 0;
        $strip = $body;
        foreach ($strip['messages'] as &$m)
            if (is_array($m['content']))
                foreach ($m['content'] as &$p)
                    if ($p['type'] === 'image')
                    {
                        $images++;
                        $p['source']['data'] = '';
                    }
        unset($m, $p);
        return (int)ceil(strlen(json_encode($strip, JSON_UNESCAPED_UNICODE)) / 3) + $images * self::IMAGE_TOKENS + 50;
    }

    private static function Allowed(array $app): void
    {
        if ($app['status'] === 'pending')
            throw new ApiError('pending', self::StatusMessage('pending'), 403);
        if ($app['status'] === 'blocked')
            throw new ApiError('blocked', self::StatusMessage('blocked'), 403);
    }

    private static function StatusMessage(string $status): string
    {
        return match ($status) {
            'pending' => 'Waiting for you to allow this app in xe-agent.',
            'blocked' => 'This app is blocked in xe-agent.',
            default => 'Allowed.',
        };
    }

    private function TaskList(int $appId): array
    {
        return array_map(fn($t) => ['name' => $t['name'], 'effort' => $t['effective_effort'], 'strict' => $t['effective_strict'],
            'changed' => $t['effort'] !== null || $t['strict'] !== null || $t['agent_id'] !== null], $this->apps->Tasks($appId));
    }
}
