<?php

namespace XeAgent;

/**
 * Requests waiting for the person: a costly one (the app calls its task costly, or says `confirm`, or it could cost
 * more than the person's "ask me over" amount) is held until the person approves it, at an effort level they choose,
 * or rejects it. The app's call waits (WAIT seconds at most, then it's refused as not confirmed).
 *
 * `options` = every effort level with whether it can take the request now, the agent that would and the most it could
 * cost there; `best` = the level offered first: the highest one at or below what was asked that has room, else the
 * lowest above it.
 */
final class Approvals
{
    public const WAIT = 300;
    public const STATUSES = ['waiting', 'approved', 'rejected', 'expired'];

    public function __construct(private Db $db)
    {
    }

    public function Create(int $appId, string $task, string $summary, int $pictures, string $asked, array $options, string $best, int $searches = 0): int
    {
        return $this->db->Exec('INSERT INTO approvals (app_id, task, summary, pictures, asked_effort, options, best, searches, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$appId, $task, $summary, $pictures, $asked, json_encode($options), $best, $searches, Clock::Stamp()]);
    }

    public function SetWindow(int $id, string $label): void
    {
        $this->db->Exec('UPDATE approvals SET window = ? WHERE id = ?', [$label, $id]);
    }

    /** With the app's name and the task's label. */
    public function Get(int $id): ?array
    {
        $row = $this->db->One('SELECT p.*, a.name AS app_name, t.label AS task_label, t.description AS task_description
            FROM approvals p JOIN apps a ON a.id = p.app_id LEFT JOIN tasks t ON t.app_id = p.app_id AND t.name = p.task WHERE p.id = ?', [$id]);
        return $row === null ? null : self::View($row);
    }

    /** @return list<array> the ones still waiting, oldest first */
    public function Waiting(): array
    {
        $this->Expire();
        $ids = $this->db->All("SELECT id FROM approvals WHERE status = 'waiting' ORDER BY id");
        return array_values(array_filter(array_map(fn($r) => $this->Get((int)$r['id']), $ids)));
    }

    /**
     * The person's answer. $effort must be a level that can take it now (from the options). Returns false when it's
     * no longer waiting (answered in another window, or too late).
     */
    public function Decide(int $id, bool $approve, ?string $effort = null, bool $dontAsk = false): bool
    {
        $p = $this->Get($id) ?? throw new \InvalidArgumentException('There\'s no such request.');
        if ($approve)
        {
            $ok = array_filter($p['options'], fn($o) => $o['level'] === $effort && $o['available']);
            if (!$ok)
                throw new \InvalidArgumentException('Pick an effort level that can take it now.');
        }
        $this->db->Exec("UPDATE approvals SET status = ?, effort = ?, dont_ask = ?, decided_at = ? WHERE id = ? AND status = 'waiting'",
            [$approve ? 'approved' : 'rejected', $approve ? $effort : null, $dontAsk ? 1 : 0, Clock::Stamp(), $id]);
        return $this->db->Changes() === 1;
    }

    /**
     * Waits for the person, checking every $poll seconds, at most $seconds. @return array the approval as it ended
     * (an unanswered one is marked expired).
     */
    public function Wait(int $id, int $seconds = self::WAIT, float $poll = 0.25, ?\Closure $tick = null): array
    {
        $until = microtime(true) + $seconds;
        while (true)
        {
            if ($tick !== null)
                $tick($id);
            $p = $this->Get($id);
            if ($p === null || $p['status'] !== 'waiting')
                return $p ?? ['status' => 'rejected'];
            if (microtime(true) >= $until)
                break;
            usleep((int)($poll * 1e6));
        }
        $this->db->Exec("UPDATE approvals SET status = 'expired', decided_at = ? WHERE id = ? AND status = 'waiting'", [Clock::Stamp(), $id]);
        return $this->Get($id);
    }

    /** Ones nobody waits for any more (their app's call gave up, xe-agent was stopped). */
    public function Expire(): void
    {
        $this->db->Exec("UPDATE approvals SET status = 'expired', decided_at = ? WHERE status = 'waiting' AND created_at < ?",
            [Clock::Stamp(), Clock::Stamp(Clock::Now() - self::WAIT - 30)]);
    }

    private static function View(array $row): array
    {
        foreach (['id', 'app_id', 'pictures', 'searches', 'dont_ask'] as $k)
            $row[$k] = (int)$row[$k];
        $row['dont_ask'] = (bool)$row['dont_ask'];
        $row['options'] = json_decode((string)$row['options'], true) ?: [];
        $row['task_label'] = (string)($row['task_label'] ?? '');
        $row['task_description'] = (string)($row['task_description'] ?? '');
        return $row;
    }
}
