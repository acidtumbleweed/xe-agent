<?php

namespace XeAgent;

/**
 * Apps that use xe-agent. An app says hello with its own id (reverse-DNS, e.g. com.example.notes), a name and the
 * tasks it will ask for; it gets a key it keeps and sends with every request (X-Xe-Agent-Key). A new app waits
 * (`pending`) until the person allows it in the window; `blocked` ones are refused. Saying hello again without the
 * key (a lost key, or another program using the same id) issues a new key and puts it back to waiting: an id can't be
 * taken over without the person noticing.
 *
 * Tasks: what an app asks for, each with the app's own default effort, whether it must run at that level, the
 * abilities it needs (`needs`: Models::ABILITIES) and whether it's costly (`costly`: the person approves each one).
 * The person may override each (effort, strict, a pinned agent, `ask` always | never); the person's choice always wins.
 */
final class Apps
{
    public const STATUSES = ['pending', 'allowed', 'blocked'];
    public const MAX_TASKS = 100;

    public function __construct(private Db $db)
    {
    }

    /**
     * Hello from an app. @return array{app: array, key: ?string, new: bool} — key is set only when one was issued
     * (keep it), new when it starts waiting for the person.
     */
    public function Hello(array $in, ?string $key): array
    {
        $slug = trim((string)($in['app'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,99}$/', $slug))
            throw new ApiError('bad_request', '"app" must be your app\'s id, such as com.example.notes.', 422);
        $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80));
        if ($name === '')
            throw new ApiError('bad_request', '"name" is your app\'s name, as people know it.', 422);
        $description = trim(mb_substr((string)($in['description'] ?? ''), 0, 300));
        $tasks = $in['tasks'] ?? [];
        if (!is_array($tasks) || count($tasks) > self::MAX_TASKS)
            throw new ApiError('bad_request', '"tasks" is a list of up to ' . self::MAX_TASKS . ' tasks.', 422);
        foreach ($tasks as $t)
            self::CheckTask($t);

        return $this->db->Write(function (Db $db) use ($slug, $name, $description, $tasks, $key) {
            $row = $db->One('SELECT * FROM apps WHERE slug = ?', [$slug]);
            $issued = null;
            $new = false;
            if ($row === null)
            {
                $issued = self::NewKey();
                $id = $db->Exec('INSERT INTO apps (slug, name, description, key_hash, status, limit_micros, created_at, seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$slug, $name, $description, self::Hash($issued), 'pending', (int)$db->Setting('default_limit_micros', 1_000_000), Clock::Stamp(), Clock::Stamp()]);
                $new = true;
            }
            else
            {
                $id = (int)$row['id'];
                if ($key === null || !hash_equals($row['key_hash'], self::Hash($key)))
                {
                    $issued = self::NewKey();
                    $status = $row['status'] === 'blocked' ? 'blocked' : 'pending';
                    $db->Exec('UPDATE apps SET key_hash = ?, status = ? WHERE id = ?', [self::Hash($issued), $status, $id]);
                    $new = $status === 'pending';
                }
                $db->Exec('UPDATE apps SET name = ?, description = ?, seen_at = ? WHERE id = ?', [$name, $description, Clock::Stamp(), $id]);
            }
            foreach ($tasks as $t)
                $this->DeclareTask($id, $t);
            return ['app' => $this->Get($id), 'key' => $issued, 'new' => $new];
        });
    }

    /** The app a key belongs to, or null. */
    public function ByKey(?string $key): ?array
    {
        if ($key === null || $key === '')
            return null;
        $row = $this->db->One('SELECT * FROM apps WHERE key_hash = ?', [self::Hash($key)]);
        return $row === null ? null : self::View($row);
    }

    public function Get(int $id): ?array
    {
        $row = $this->db->One('SELECT * FROM apps WHERE id = ?', [$id]);
        return $row === null ? null : self::View($row);
    }

    /** @return list<array> newest-seen first, waiting ones on top */
    public function List(): array
    {
        $rows = $this->db->All("SELECT * FROM apps ORDER BY status = 'pending' DESC, COALESCE(seen_at, created_at) DESC");
        return array_map([self::class, 'View'], $rows);
    }

    public function SetStatus(int $id, string $status): void
    {
        if (!in_array($status, self::STATUSES, true))
            throw new \InvalidArgumentException('No such status.');
        $this->db->Exec('UPDATE apps SET status = ? WHERE id = ?', [$status, $id]);
    }

    /** Daily limits: $usd (null or 0 = no limit on spending), $requests (0 = no limit). */
    public function SetLimits(int $id, mixed $usd, int $requests): void
    {
        $micros = $usd === null || $usd === '' ? 0 : Agents::Micros($usd);
        if ($micros === null)
            throw new \InvalidArgumentException('The daily limit is an amount in US dollars (0 = none).');
        $this->db->Exec('UPDATE apps SET limit_micros = ?, limit_requests = ? WHERE id = ?', [$micros, max(0, min(1_000_000, $requests)), $id]);
    }

    public function Delete(int $id): void
    {
        $this->db->Exec('DELETE FROM apps WHERE id = ?', [$id]);
    }

    /** @return list<array> an app's tasks, with what's in force (effective_*) */
    public function Tasks(int $appId): array
    {
        $rows = $this->db->All('SELECT * FROM tasks WHERE app_id = ? ORDER BY name', [$appId]);
        return array_map([self::class, 'TaskView'], $rows);
    }

    public function Task(int $appId, string $name): ?array
    {
        $row = $this->db->One('SELECT * FROM tasks WHERE app_id = ? AND name = ?', [$appId, $name]);
        return $row === null ? null : self::TaskView($row);
    }

    public function TaskById(int $id): ?array
    {
        $row = $this->db->One('SELECT * FROM tasks WHERE id = ?', [$id]);
        return $row === null ? null : self::TaskView($row);
    }

    /** The person's choices for a task: effort (null = the app's), strict (null = the app's), agent_id (null = any). */
    public function SetTask(int $id, ?string $effort, ?bool $strict, ?int $agentId): void
    {
        if ($effort !== null && !Effort::Valid($effort))
            throw new \InvalidArgumentException('No such effort level.');
        $this->db->Exec('UPDATE tasks SET effort = ?, strict = ?, agent_id = ? WHERE id = ?',
            [$effort, $strict === null ? null : ($strict ? 1 : 0), $agentId ?: null, $id]);
    }

    /** Whether xe-agent asks the person before running this task: 'always', 'never' or null (by cost, and the app's costly). */
    public function SetAsk(int $id, ?string $ask): void
    {
        if ($ask !== null && !in_array($ask, ['always', 'never'], true))
            throw new \InvalidArgumentException('Ask is always, never or by cost.');
        $this->db->Exec('UPDATE tasks SET ask = ? WHERE id = ?', [$ask, $id]);
    }

    /** A task an app asks for: added when new, its defaults updated (the person's own choices are kept). */
    public function DeclareTask(int $appId, array $t): array
    {
        self::CheckTask($t);
        $name = (string)$t['name'];
        $effort = Effort::Valid($t['effort'] ?? null) ? $t['effort'] : Effort::DEFAULT;
        $strict = !empty($t['strict']) ? 1 : 0;
        $label = trim(mb_substr((string)($t['label'] ?? ''), 0, 80));
        $description = trim(mb_substr((string)($t['description'] ?? ''), 0, 300));
        $needs = json_encode(array_values(array_unique($t['needs'] ?? [])));
        $costly = !empty($t['costly']) ? 1 : 0;
        $have = $this->db->One('SELECT id FROM tasks WHERE app_id = ? AND name = ?', [$appId, $name]);
        if ($have === null)
        {
            if ((int)$this->db->Value('SELECT COUNT(*) FROM tasks WHERE app_id = ?', [$appId]) >= self::MAX_TASKS)
                throw new ApiError('bad_request', 'An app can have up to ' . self::MAX_TASKS . ' tasks.', 422);
            $this->db->Exec('INSERT INTO tasks (app_id, name, label, description, app_effort, app_strict, needs, app_costly, created_at, seen_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$appId, $name, $label, $description, $effort, $strict, $needs, $costly, Clock::Stamp(), Clock::Stamp()]);
        }
        else
            $this->db->Exec('UPDATE tasks SET label = ?, description = ?, app_effort = ?, app_strict = ?, needs = ?, app_costly = ?, seen_at = ? WHERE id = ?',
                [$label, $description, $effort, $strict, $needs, $costly, Clock::Stamp(), $have['id']]);
        return $this->Task($appId, $name);
    }

    private static function CheckTask(mixed $t): void
    {
        if (!is_array($t) || !is_string($t['name'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,59}$/', $t['name']))
            throw new ApiError('bad_request', 'Each task needs a "name": lowercase letters, digits, dots, dashes (e.g. "caption").', 422);
        if (isset($t['effort']) && !Effort::Valid($t['effort']))
            throw new ApiError('bad_request', 'A task\'s "effort" is one of ' . implode(', ', Effort::LEVELS) . '.', 422);
        if (isset($t['needs']) && (!is_array($t['needs']) || !array_is_list($t['needs']) || array_diff($t['needs'], array_keys(Models::ABILITIES))))
            throw new ApiError('bad_request', 'A task\'s "needs" is a list of: ' . implode(', ', array_keys(Models::ABILITIES)) . '.', 422);
    }

    private static function NewKey(): string
    {
        return 'xa_' . bin2hex(random_bytes(24));
    }

    private static function Hash(string $key): string
    {
        return hash('sha256', $key);
    }

    private static function View(array $row): array
    {
        unset($row['key_hash']);
        foreach (['id', 'limit_micros', 'limit_requests'] as $k)
            $row[$k] = (int)$row[$k];
        $row['group_id'] = $row['group_id'] === null ? null : (int)$row['group_id'];
        return $row;
    }

    private static function TaskView(array $row): array
    {
        foreach (['id', 'app_id', 'app_strict', 'app_costly'] as $k)
            $row[$k] = (int)$row[$k];
        $row['app_costly'] = (bool)$row['app_costly'];
        $row['needs'] = json_decode((string)$row['needs'], true) ?: [];
        $row['app_strict'] = (bool)$row['app_strict'];
        $row['strict'] = $row['strict'] === null ? null : (bool)$row['strict'];
        $row['agent_id'] = $row['agent_id'] === null ? null : (int)$row['agent_id'];
        $row['effective_effort'] = $row['effort'] ?? $row['app_effort'];
        $row['effective_strict'] = $row['strict'] ?? $row['app_strict'];
        return $row;
    }
}
