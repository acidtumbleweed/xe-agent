<?php

namespace XeAgent;

/**
 * What has been spent: per agent and per app, today and the days before. A request row is `running` while its call is
 * out (its `reserved_micros` = the most it can cost, held against the budgets), then `ok` / `error` (with what it
 * really cost) or `refused` (never sent). A running row older than STALE (its PHP worker died) stops holding money.
 */
final class Usage
{
    public const STALE = 7200;
    public const KEEP_DAYS = 400;

    public function __construct(private Db $db)
    {
    }

    /**
     * Spent today + held by calls still out, for an agent, an app or a group of apps ($column 'group_id').
     * @return array{spent: int, held: int, requests: int}
     */
    public function Today(string $column, int $id): array
    {
        $this->Expire();
        $where = match ($column) {
            'agent_id', 'app_id' => "$column = ?",
            'group_id' => 'app_id IN (SELECT id FROM apps WHERE group_id = ?)',
        };
        $row = $this->db->One("SELECT
                COALESCE(SUM(CASE WHEN status != 'running' THEN cost_micros ELSE 0 END), 0) AS spent,
                COALESCE(SUM(CASE WHEN status = 'running' THEN reserved_micros ELSE 0 END), 0) AS held,
                COALESCE(SUM(CASE WHEN status IN ('ok', 'running') THEN 1 ELSE 0 END), 0) AS requests
            FROM requests WHERE $where AND day = ?", [$id, Clock::Today()]);
        return ['spent' => (int)$row['spent'], 'held' => (int)$row['held'], 'requests' => (int)$row['requests']];
    }

    /** Running rows whose worker is gone stop holding money. */
    public function Expire(): void
    {
        $this->db->Exec("UPDATE requests SET status = 'error', reason = 'It never finished (xe-agent was stopped?).', finished_at = ? WHERE status = 'running' AND started_at < ?",
            [Clock::Stamp(), Clock::Stamp(Clock::Now() - self::STALE)]);
    }

    /**
     * Per day for the last $days days: spent and requests, for one app or agent ($column/$id) or everything.
     * @return list<array{day: string, spent: int, requests: int}>
     */
    public function Days(int $days, ?string $column = null, ?int $id = null): array
    {
        $list = Clock::LastDays($days);
        $where = 'day >= ?';
        $args = [$list[0]];
        if ($column !== null)
        {
            $where .= " AND $column = ?";
            $args[] = $id;
        }
        $rows = $this->db->All("SELECT day, SUM(cost_micros) AS spent, SUM(status = 'ok') AS requests FROM requests WHERE $where GROUP BY day", $args);
        $by = array_column($rows, null, 'day');
        return array_map(fn($d) => ['day' => $d, 'spent' => (int)($by[$d]['spent'] ?? 0), 'requests' => (int)($by[$d]['requests'] ?? 0)], $list);
    }

    /** Today per task of an app. @return array<string, array{spent: int, requests: int}> */
    public function TasksToday(int $appId): array
    {
        $rows = $this->db->All("SELECT task, SUM(cost_micros) AS spent, SUM(status = 'ok') AS requests FROM requests WHERE app_id = ? AND day = ? GROUP BY task", [$appId, Clock::Today()]);
        $out = [];
        foreach ($rows as $r)
            $out[$r['task']] = ['spent' => (int)$r['spent'], 'requests' => (int)$r['requests']];
        return $out;
    }

    /** The latest requests, newest first (for one app/agent or all), before request id $before. */
    public function Recent(int $limit = 50, ?string $column = null, ?int $id = null, ?int $before = null): array
    {
        $where = ['1'];
        $args = [];
        if ($column !== null)
        {
            $where[] = "r.$column = ?";
            $args[] = $id;
        }
        if ($before !== null)
        {
            $where[] = 'r.id < ?';
            $args[] = $before;
        }
        $args[] = max(1, min(200, $limit));
        $rows = $this->db->All('SELECT r.*, a.name AS app_name FROM requests r LEFT JOIN apps a ON a.id = r.app_id WHERE ' . implode(' AND ', $where) . ' ORDER BY r.id DESC LIMIT ?', $args);
        foreach ($rows as &$r)
            foreach (['id', 'app_id', 'reserved_micros', 'cost_micros', 'input_tokens', 'output_tokens', 'cache_read', 'cache_write', 'searches', 'ms'] as $k)
                $r[$k] = (int)$r[$k];
        return $rows;
    }

    /** Old rows go (the history keeps KEEP_DAYS). */
    public function Prune(): void
    {
        $this->db->Exec('DELETE FROM requests WHERE day < ?', [Clock::Day(Clock::Now() - self::KEEP_DAYS * 86400)]);
    }

    /** Everything today: spent, requests, and the agents' budgets together. */
    public function Totals(): array
    {
        $row = $this->db->One("SELECT COALESCE(SUM(cost_micros), 0) AS spent, COALESCE(SUM(status = 'ok'), 0) AS requests, COALESCE(SUM(status = 'refused'), 0) AS refused FROM requests WHERE day = ?", [Clock::Today()]);
        $budget = (int)$this->db->Value('SELECT COALESCE(SUM(budget_micros), 0) FROM agents WHERE enabled = 1');
        return ['spent' => (int)$row['spent'], 'requests' => (int)$row['requests'], 'refused' => (int)$row['refused'], 'budget' => $budget];
    }
}
