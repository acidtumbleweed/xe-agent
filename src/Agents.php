<?php

namespace XeAgent;

/**
 * Agents = a provider + its API key + a model + the effort level it works at (its lane) + a daily budget (its pool)
 * + a priority inside its lane (lower goes first). Several agents may share a model and differ in effort ("Opus,
 * high" and "Opus, low") or share a lane as each other's backup.
 *
 * API keys live in keys.json in the data folder (0600, this OS user only), never in the database or a page:
 * pages only see `key_hint` (the last 4 characters).
 */
final class Agents
{
    public const PROVIDERS = ['claude' => 'Claude (Anthropic API key)'];
    public const MAX_NAME = 60;

    public function __construct(private Db $db, private string $keysFile)
    {
    }

    /** @return list<array<string, mixed>> every agent, by lane (low first), then priority */
    public function List(): array
    {
        $rows = $this->db->All('SELECT * FROM agents ORDER BY priority, id');
        usort($rows, fn($a, $b) => [Effort::Rank($a['effort']), $a['priority'], $a['id']] <=> [Effort::Rank($b['effort']), $b['priority'], $b['id']]);
        return array_map([$this, 'View'], $rows);
    }

    public function Get(int $id): ?array
    {
        $row = $this->db->One('SELECT * FROM agents WHERE id = ?', [$id]);
        return $row === null ? null : $this->View($row);
    }

    public function ByName(string $name): ?array
    {
        $row = $this->db->One('SELECT * FROM agents WHERE name = ? COLLATE NOCASE', [$name]);
        return $row === null ? null : $this->View($row);
    }

    /**
     * Adds or changes one. $in: name, model, effort, budget_usd, priority, enabled, key (only when given: an empty or
     * missing key keeps the one saved). Throws \InvalidArgumentException with what's wrong.
     */
    public function Save(array $in, ?int $id = null): array
    {
        $old = $id === null ? null : $this->db->One('SELECT * FROM agents WHERE id = ?', [$id]);
        if ($id !== null && $old === null)
            throw new \InvalidArgumentException('There\'s no such agent.');
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > self::MAX_NAME)
            throw new \InvalidArgumentException('Give it a name (up to ' . self::MAX_NAME . ' characters).');
        $same = $this->db->Value('SELECT id FROM agents WHERE name = ? COLLATE NOCASE AND id IS NOT ?', [$name, $id]);
        if ($same !== null)
            throw new \InvalidArgumentException("There's an agent called $name already.");
        $model = (string)($in['model'] ?? '');
        if (!Models::Known($model))
            throw new \InvalidArgumentException('Pick a model.');
        $effort = (string)($in['effort'] ?? '');
        if (!Effort::Valid($effort))
            throw new \InvalidArgumentException('Pick an effort level.');
        $budget = self::Micros($in['budget_usd'] ?? null);
        if ($budget === null || $budget <= 0)
            throw new \InvalidArgumentException('Give it a daily budget in US dollars (more than 0).');
        $priority = (int)($in['priority'] ?? 10);
        $priority = max(0, min(999, $priority));
        $enabled = !array_key_exists('enabled', $in) || !empty($in['enabled']);
        $key = trim((string)($in['key'] ?? ''));
        if ($key !== '' && !preg_match('/^[A-Za-z0-9_\-]{20,300}$/', $key))
            throw new \InvalidArgumentException('That doesn\'t look like an API key.');
        // A new agent may take the key another agent already has (`key_from`: its id), so a key is pasted once.
        $from = isset($in['key_from']) && $in['key_from'] !== '' && $in['key_from'] !== null ? (int)$in['key_from'] : null;
        if ($key === '' && $from !== null)
            $key = $this->Key($from) ?? throw new \InvalidArgumentException('That agent has no key to share.');
        if ($key === '' && ($old === null || $this->Key((int)$old['id']) === null))
            throw new \InvalidArgumentException('Paste its API key (from console.anthropic.com → API keys).');
        $hint = $key !== '' ? substr($key, -4) : (string)$old['key_hint'];
        $profile = (int)($in['profile_id'] ?? $old['profile_id'] ?? 1);
        if ($this->db->Value('SELECT id FROM profiles WHERE id = ?', [$profile]) === null)
            throw new \InvalidArgumentException('Pick a profile.');
        if ($old === null)
            $id = $this->db->Exec('INSERT INTO agents (name, provider, model, effort, budget_micros, priority, enabled, key_hint, profile_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$name, 'claude', $model, $effort, $budget, $priority, $enabled ? 1 : 0, $hint, $profile, Clock::Stamp()]);
        else
            $this->db->Exec('UPDATE agents SET name = ?, model = ?, effort = ?, budget_micros = ?, priority = ?, enabled = ?, key_hint = ?, profile_id = ? WHERE id = ?',
                [$name, $model, $effort, $budget, $priority, $enabled ? 1 : 0, $hint, $profile, $id]);
        if ($key !== '')
        {
            $this->SetKey($id, $key);
            $this->db->Exec('UPDATE agents SET last_error = NULL, last_error_at = NULL WHERE id = ?', [$id]);
        }
        return $this->Get($id);
    }

    public function SetEnabled(int $id, bool $on): void
    {
        $this->db->Exec('UPDATE agents SET enabled = ? WHERE id = ?', [$on ? 1 : 0, $id]);
    }

    /** Moves an agent one place up (-1) or down (+1) in its lane: priorities are renumbered 10, 20, 30… */
    public function Move(int $id, int $by): void
    {
        $agent = $this->Get($id);
        if ($agent === null)
            return;
        $lane = array_values(array_filter($this->List(), fn($a) => $a['effort'] === $agent['effort'] && $a['profile_id'] === $agent['profile_id']));
        $at = array_search($id, array_column($lane, 'id'), true);
        $to = max(0, min(count($lane) - 1, $at + $by));
        $item = array_splice($lane, $at, 1);
        array_splice($lane, $to, 0, $item);
        foreach ($lane as $i => $a)
            $this->db->Exec('UPDATE agents SET priority = ? WHERE id = ?', [($i + 1) * 10, $a['id']]);
    }

    public function Delete(int $id): void
    {
        $this->db->Exec('DELETE FROM agents WHERE id = ?', [$id]);
        $this->SetKey($id, null);
    }

    public function Key(int $id): ?string
    {
        $keys = $this->Keys();
        return isset($keys[(string)$id]) && is_string($keys[(string)$id]) ? $keys[(string)$id] : null;
    }

    public function Failed(int $id, string $why): void
    {
        $this->db->Exec('UPDATE agents SET last_error = ?, last_error_at = ? WHERE id = ?', [mb_substr($why, 0, 300), Clock::Stamp(), $id]);
    }

    public function Worked(int $id): void
    {
        $this->db->Exec('UPDATE agents SET last_error = NULL, last_error_at = NULL WHERE id = ? AND last_error IS NOT NULL', [$id]);
    }

    /** US dollars (a number or "1.50", "$2") as micro-dollars; null when it isn't one. */
    public static function Micros(mixed $usd): ?int
    {
        if (is_string($usd))
            $usd = trim(str_replace(['$', ','], '', $usd));
        if (!is_numeric($usd) || (float)$usd < 0 || (float)$usd > 100000)
            return null;
        return (int)round((float)$usd * 1_000_000);
    }

    private function View(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['priority'] = (int)$row['priority'];
        $row['budget_micros'] = (int)$row['budget_micros'];
        $row['enabled'] = (bool)$row['enabled'];
        $row['profile_id'] = (int)$row['profile_id'];
        $row['model_label'] = Models::CLAUDE[$row['model']]['label'] ?? $row['model'];
        $row['abilities'] = Models::Abilities($row['model']);
        $row['has_key'] = $this->Key($row['id']) !== null;
        return $row;
    }

    /** @return array<string, string> */
    private function Keys(): array
    {
        $data = is_file($this->keysFile) ? json_decode((string)file_get_contents($this->keysFile), true) : [];
        return is_array($data) ? $data : [];
    }

    private function SetKey(int $id, ?string $key): void
    {
        @mkdir(dirname($this->keysFile), 0700, true);
        $f = fopen($this->keysFile, 'c+');
        @chmod($this->keysFile, 0600);
        flock($f, LOCK_EX);
        $data = json_decode((string)stream_get_contents($f), true);
        $data = is_array($data) ? $data : [];
        if ($key === null)
            unset($data[(string)$id]);
        else
            $data[(string)$id] = $key;
        ftruncate($f, 0);
        rewind($f);
        fwrite($f, json_encode($data, JSON_PRETTY_PRINT) . "\n");
        fflush($f);
        flock($f, LOCK_UN);
        fclose($f);
    }
}
