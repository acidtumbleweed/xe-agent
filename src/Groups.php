<?php

namespace XeAgent;

/**
 * Profiles and groups.
 *
 * A profile is a set of agents (each agent belongs to one; every agent made before profiles is in Default, id 1). A
 * group is a name for some apps + the profile their requests use + daily limits SHARED by its apps (on top of each
 * app's own limits). An app in no group uses Default.
 *
 * An app may suggest a group for itself in its hello (`group`: name, description, limit_usd, agents = model + effort +
 * budget_usd). It's only a suggestion: it waits on the app's page until the person creates it (choosing the key its
 * agents use: a new one, or one an agent already has) or dismisses it. One per app: once used or dismissed, later
 * suggestions are ignored. An app never sees keys and never sets its own agents or limits.
 */
final class Groups
{
    public const DEFAULT_PROFILE = 1;
    public const MAX_NAME = 40;
    public const MAX_SUGGESTED_AGENTS = 6;

    public function __construct(private Db $db, private Agents $agents)
    {
    }

    // region profiles

    /** @return list<array{id: int, name: string, agents: int, groups: int}> */
    public function Profiles(): array
    {
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'agents' => (int)$r['agents'], 'groups' => (int)$r['groups']],
            $this->db->All('SELECT p.id, p.name, (SELECT COUNT(*) FROM agents a WHERE a.profile_id = p.id) AS agents,
                (SELECT COUNT(*) FROM groups g WHERE g.profile_id = p.id) AS groups FROM profiles p ORDER BY p.id = 1 DESC, p.name'));
    }

    public function SaveProfile(string $name, ?int $id = null): int
    {
        $name = self::Name($name, 'profile');
        if ($this->db->Value('SELECT id FROM profiles WHERE name = ? AND id IS NOT ?', [$name, $id]) !== null)
            throw new \InvalidArgumentException("There's a profile called $name already.");
        if ($id === null)
            return $this->db->Exec('INSERT INTO profiles (name, created_at) VALUES (?, ?)', [$name, Clock::Stamp()]);
        $this->db->Exec('UPDATE profiles SET name = ? WHERE id = ?', [$name, $id]);
        return $id;
    }

    /** Only an empty profile (no agents, no groups) goes, and never Default. */
    public function DeleteProfile(int $id): void
    {
        if ($id === self::DEFAULT_PROFILE)
            throw new \InvalidArgumentException('Default stays: apps in no group use it.');
        if ($this->db->Value('SELECT 1 FROM agents WHERE profile_id = ?', [$id]) || $this->db->Value('SELECT 1 FROM groups WHERE profile_id = ?', [$id]))
            throw new \InvalidArgumentException('Move or delete its agents, and give its groups another profile, first.');
        $this->db->Exec('DELETE FROM profiles WHERE id = ?', [$id]);
    }

    // endregion

    // region groups

    /** @return list<array<string, mixed>> */
    public function List(): array
    {
        return array_map([self::class, 'View'], $this->db->All('SELECT g.*, p.name AS profile FROM groups g JOIN profiles p ON p.id = g.profile_id ORDER BY g.name'));
    }

    public function Get(?int $id): ?array
    {
        if ($id === null)
            return null;
        $row = $this->db->One('SELECT g.*, p.name AS profile FROM groups g JOIN profiles p ON p.id = g.profile_id WHERE g.id = ?', [$id]);
        return $row === null ? null : self::View($row);
    }

    /** $in: name, profile_id, limit_usd (0 = none), limit_requests (0 = none). */
    public function Save(array $in, ?int $id = null): int
    {
        $name = self::Name((string)($in['name'] ?? ''), 'group');
        if ($this->db->Value('SELECT id FROM groups WHERE name = ? AND id IS NOT ?', [$name, $id]) !== null)
            throw new \InvalidArgumentException("There's a group called $name already.");
        $profile = (int)($in['profile_id'] ?? self::DEFAULT_PROFILE);
        if ($this->db->Value('SELECT id FROM profiles WHERE id = ?', [$profile]) === null)
            throw new \InvalidArgumentException('Pick a profile.');
        $usd = $in['limit_usd'] ?? 0;
        $micros = $usd === null || $usd === '' ? 0 : Agents::Micros($usd);
        if ($micros === null)
            throw new \InvalidArgumentException('The daily limit is an amount in US dollars (0 = none).');
        $requests = max(0, min(1_000_000, (int)($in['limit_requests'] ?? 0)));
        if ($id === null)
            return $this->db->Exec('INSERT INTO groups (name, profile_id, limit_micros, limit_requests, from_app, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$name, $profile, $micros, $requests, (string)($in['from_app'] ?? ''), Clock::Stamp()]);
        $this->db->Exec('UPDATE groups SET name = ?, profile_id = ?, limit_micros = ?, limit_requests = ? WHERE id = ?', [$name, $profile, $micros, $requests, $id]);
        return $id;
    }

    /** Its apps go back to no group (Default); its profile and agents stay. */
    public function Delete(int $id): void
    {
        $this->db->Exec('UPDATE apps SET group_id = NULL WHERE group_id = ?', [$id]);
        $this->db->Exec('DELETE FROM groups WHERE id = ?', [$id]);
    }

    public function Assign(int $appId, ?int $groupId): void
    {
        if ($groupId !== null && $this->Get($groupId) === null)
            throw new \InvalidArgumentException("There's no such group.");
        $this->db->Exec('UPDATE apps SET group_id = ? WHERE id = ?', [$groupId, $appId]);
    }

    /** The profile an app's requests use. */
    public function ProfileOf(array $app): int
    {
        return (int)($this->Get($app['group_id'] ?? null)['profile_id'] ?? self::DEFAULT_PROFILE);
    }

    // endregion

    // region what apps suggest

    /**
     * Checks the `group` an app's hello carries and keeps it on the app while it may still suggest one. Throws ApiError
     * (422) when it's malformed, so the app's developer hears about it.
     */
    public function Suggest(int $appId, mixed $g): void
    {
        if ($g === null)
            return;
        if (!is_array($g))
            throw new ApiError('bad_request', '"group" is an object: name, description, limit_usd, agents.', 422);
        $name = trim((string)($g['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > self::MAX_NAME)
            throw new ApiError('bad_request', '"group.name" is up to ' . self::MAX_NAME . ' characters.', 422);
        $list = $g['agents'] ?? null;
        if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MAX_SUGGESTED_AGENTS)
            throw new ApiError('bad_request', '"group.agents" is a list of 1 to ' . self::MAX_SUGGESTED_AGENTS . ' agents (model, effort, budget_usd).', 422);
        $agents = [];
        foreach ($list as $a)
        {
            if (!is_array($a) || !Models::Known((string)($a['model'] ?? '')) || !Effort::Valid((string)($a['effort'] ?? '')))
                throw new ApiError('bad_request', '"group.agents": each has a known "model" and an "effort" (' . implode(', ', Effort::LEVELS) . ').', 422);
            $budget = Agents::Micros($a['budget_usd'] ?? null);
            if ($budget === null || $budget <= 0 || $budget > 100_000_000)
                throw new ApiError('bad_request', '"group.agents": "budget_usd" is a daily amount over 0 (up to 100).', 422);
            $agents[] = ['model' => (string)$a['model'], 'effort' => (string)$a['effort'], 'budget_usd' => $budget / 1e6];
        }
        $limit = Agents::Micros($g['limit_usd'] ?? 0) ?? 0;
        $suggestion = [
            'name' => $name,
            'description' => trim(mb_substr((string)($g['description'] ?? ''), 0, 300)),
            'limit_usd' => min($limit, 1_000_000_000) / 1e6,
            'agents' => $agents,
        ];
        // Only while it's waiting (or new): one per app.
        $this->db->Exec("UPDATE apps SET suggestion = ?, suggestion_status = 'waiting' WHERE id = ? AND suggestion_status IN ('', 'waiting')",
            [json_encode($suggestion), $appId]);
    }

    /** The suggestion waiting on an app, or null. */
    public function Suggestion(array $app): ?array
    {
        return ($app['suggestion_status'] ?? '') === 'waiting' ? json_decode((string)$app['suggestion'], true) : null;
    }

    public function Dismiss(int $appId): void
    {
        $this->db->Exec("UPDATE apps SET suggestion_status = 'dismissed' WHERE id = ? AND suggestion_status = 'waiting'", [$appId]);
    }

    /**
     * Makes the group an app suggested: a profile of the same name with its agents, then the group, with the app in
     * it. $in: name (the person may rename it), limit_usd, and the key its agents use: `key` (a new one) or `key_from`
     * (an agent's id whose key they share). Returns the group's id.
     */
    public function Accept(array $app, array $in): int
    {
        $s = $this->Suggestion($app) ?? throw new \InvalidArgumentException('There\'s no suggestion waiting from this app.');
        $name = self::Name((string)($in['name'] ?? $s['name']), 'group');
        $key = trim((string)($in['key'] ?? ''));
        $from = isset($in['key_from']) && $in['key_from'] !== '' && $in['key_from'] !== null ? (int)$in['key_from'] : null;
        if ($key === '' && $from === null)
            throw new \InvalidArgumentException('Its agents need a key: paste one, or use one your agents have.');
        return $this->db->Write(function () use ($app, $s, $name, $key, $from, $in) {
            $profile = $this->SaveProfile($this->FreeName('profiles', $name));
            $first = null;
            foreach ($s['agents'] as $a)
            {
                $label = Models::CLAUDE[$a['model']]['label'] ?? $a['model'];
                $agent = $this->agents->Save([
                    'name' => $this->FreeName('agents', mb_substr("$name: $label, " . (Effort::LABELS[$a['effort']] ?? $a['effort']), 0, Agents::MAX_NAME - 4)),
                    'model' => $a['model'], 'effort' => $a['effort'], 'budget_usd' => $a['budget_usd'], 'profile_id' => $profile,
                    // The first takes the key given; the others share it, so it's pasted once.
                    'key' => $first === null ? $key : '', 'key_from' => $first ?? $from,
                ]);
                $first ??= $agent['id'];
            }
            $group = $this->Save(['name' => $this->FreeName('groups', $name), 'profile_id' => $profile,
                'limit_usd' => $in['limit_usd'] ?? $s['limit_usd'], 'from_app' => $app['slug']]);
            $this->db->Exec("UPDATE apps SET group_id = ?, suggestion_status = 'used' WHERE id = ?", [$group, $app['id']]);
            return $group;
        });
    }

    // endregion

    /** $name, or "$name 2", "$name 3"… when the table has it. */
    private function FreeName(string $table, string $name): string
    {
        $try = $name;
        for ($n = 2; $this->db->Value("SELECT 1 FROM $table WHERE name = ? COLLATE NOCASE", [$try]); $n++)
            $try = "$name $n";
        return $try;
    }

    private static function Name(string $name, string $what): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME)
            throw new \InvalidArgumentException("Give the $what a name (up to " . self::MAX_NAME . ' characters).');
        return $name;
    }

    private static function View(array $row): array
    {
        foreach (['id', 'profile_id', 'limit_micros', 'limit_requests'] as $k)
            $row[$k] = (int)$row[$k];
        return $row;
    }
}
