<?php

namespace XeAgent;

/**
 * The app's SQLite database (agent.sqlite in its data folder), through the sqlite3 extension (the bundled PHP has no
 * pdo_sqlite). WAL + a busy timeout: several PHP workers answer at once. The schema is created and upgraded in place
 * by `VERSION` steps in Migrate().
 */
final class Db
{
    public const VERSION = 5;
    private \SQLite3 $db;

    public function __construct(string $file)
    {
        @mkdir(dirname($file), 0700, true);
        $this->db = new \SQLite3($file);
        @chmod($file, 0600);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(10000);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->Migrate();
    }

    private function Migrate(): void
    {
        $have = (int)$this->db->querySingle('PRAGMA user_version');
        if ($have >= self::VERSION)
            return;
        $this->db->exec('BEGIN IMMEDIATE');
        $have = (int)$this->db->querySingle('PRAGMA user_version');
        if ($have < 1)
        {
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS apps (
                    id INTEGER PRIMARY KEY,
                    slug TEXT NOT NULL UNIQUE,
                    name TEXT NOT NULL,
                    description TEXT NOT NULL DEFAULT '',
                    key_hash TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    limit_micros INTEGER NOT NULL DEFAULT 0,
                    limit_requests INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL,
                    seen_at TEXT
                );
                CREATE TABLE IF NOT EXISTS tasks (
                    id INTEGER PRIMARY KEY,
                    app_id INTEGER NOT NULL REFERENCES apps(id) ON DELETE CASCADE,
                    name TEXT NOT NULL,
                    label TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    app_effort TEXT NOT NULL DEFAULT 'medium',
                    app_strict INTEGER NOT NULL DEFAULT 0,
                    effort TEXT,
                    strict INTEGER,
                    agent_id INTEGER REFERENCES agents(id) ON DELETE SET NULL,
                    created_at TEXT NOT NULL,
                    seen_at TEXT,
                    UNIQUE (app_id, name)
                );
                CREATE TABLE IF NOT EXISTS agents (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL,
                    provider TEXT NOT NULL DEFAULT 'claude',
                    model TEXT NOT NULL,
                    effort TEXT NOT NULL,
                    budget_micros INTEGER NOT NULL,
                    priority INTEGER NOT NULL DEFAULT 10,
                    enabled INTEGER NOT NULL DEFAULT 1,
                    key_hint TEXT NOT NULL DEFAULT '',
                    last_error TEXT,
                    last_error_at TEXT,
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS requests (
                    id INTEGER PRIMARY KEY,
                    app_id INTEGER NOT NULL REFERENCES apps(id) ON DELETE CASCADE,
                    task TEXT NOT NULL,
                    agent_id INTEGER REFERENCES agents(id) ON DELETE SET NULL,
                    agent_name TEXT NOT NULL DEFAULT '',
                    model TEXT NOT NULL DEFAULT '',
                    asked_effort TEXT NOT NULL,
                    effort TEXT NOT NULL DEFAULT '',
                    status TEXT NOT NULL,
                    reason TEXT NOT NULL DEFAULT '',
                    reserved_micros INTEGER NOT NULL DEFAULT 0,
                    cost_micros INTEGER NOT NULL DEFAULT 0,
                    input_tokens INTEGER NOT NULL DEFAULT 0,
                    output_tokens INTEGER NOT NULL DEFAULT 0,
                    cache_read INTEGER NOT NULL DEFAULT 0,
                    cache_write INTEGER NOT NULL DEFAULT 0,
                    stop TEXT NOT NULL DEFAULT '',
                    day TEXT NOT NULL,
                    started_at TEXT NOT NULL,
                    finished_at TEXT,
                    ms INTEGER NOT NULL DEFAULT 0
                );
                CREATE INDEX IF NOT EXISTS requests_app_day ON requests (app_id, day);
                CREATE INDEX IF NOT EXISTS requests_agent_day ON requests (agent_id, day);
                CREATE INDEX IF NOT EXISTS requests_status ON requests (status);
                CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                SQL);
        }
        if ($have < 2)
        {
            // Abilities a task needs, whether the app calls it costly, the person's "ask me first" choice, and the
            // requests waiting for the person to approve them.
            $this->db->exec(<<<SQL
                ALTER TABLE tasks ADD COLUMN needs TEXT NOT NULL DEFAULT '[]';
                ALTER TABLE tasks ADD COLUMN app_costly INTEGER NOT NULL DEFAULT 0;
                ALTER TABLE tasks ADD COLUMN ask TEXT;
                CREATE TABLE IF NOT EXISTS approvals (
                    id INTEGER PRIMARY KEY,
                    app_id INTEGER NOT NULL REFERENCES apps(id) ON DELETE CASCADE,
                    task TEXT NOT NULL,
                    summary TEXT NOT NULL DEFAULT '',
                    pictures INTEGER NOT NULL DEFAULT 0,
                    asked_effort TEXT NOT NULL,
                    options TEXT NOT NULL,
                    best TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'waiting',
                    effort TEXT,
                    dont_ask INTEGER NOT NULL DEFAULT 0,
                    window TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL,
                    decided_at TEXT
                );
                CREATE INDEX IF NOT EXISTS approvals_status ON approvals (status);
                SQL);
        }
        if ($have < 3)
        {
            // Apps' requests to save to or load from the drive vault, waiting for the person's password (VaultDesk).
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS vault_requests (
                    id INTEGER PRIMARY KEY,
                    app_id INTEGER NOT NULL REFERENCES apps(id) ON DELETE CASCADE,
                    kind TEXT NOT NULL,
                    name TEXT NOT NULL,
                    label TEXT NOT NULL DEFAULT '',
                    bytes INTEGER NOT NULL DEFAULT 0,
                    protect INTEGER NOT NULL DEFAULT 0,
                    drive TEXT NOT NULL DEFAULT '',
                    public_key TEXT NOT NULL,
                    sealed TEXT,
                    status TEXT NOT NULL DEFAULT 'waiting',
                    window TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL,
                    decided_at TEXT
                );
                CREATE INDEX IF NOT EXISTS vault_requests_status ON vault_requests (status);
                SQL);
        }
        if ($have < 4)
        {
            // Profiles (sets of agents; every agent so far is in Default), groups of apps (a profile + limits shared
            // by its apps), and the group an app suggests for itself. No REFERENCES on added columns: SQLite refuses
            // one with a non-NULL default while foreign keys are on (Groups keeps them right: a profile with agents or
            // groups can't be deleted, a deleted group's apps get NULL).
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS profiles (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    created_at TEXT NOT NULL
                );
                INSERT OR IGNORE INTO profiles (id, name, created_at) VALUES (1, 'Default', datetime('now'));
                ALTER TABLE agents ADD COLUMN profile_id INTEGER NOT NULL DEFAULT 1;
                CREATE TABLE IF NOT EXISTS groups (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    profile_id INTEGER NOT NULL REFERENCES profiles(id),
                    limit_micros INTEGER NOT NULL DEFAULT 0,
                    limit_requests INTEGER NOT NULL DEFAULT 0,
                    from_app TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL
                );
                ALTER TABLE apps ADD COLUMN group_id INTEGER;
                ALTER TABLE apps ADD COLUMN suggestion TEXT;
                ALTER TABLE apps ADD COLUMN suggestion_status TEXT NOT NULL DEFAULT '';
                SQL);
        }
        if ($have < 5)
        {
            // Web searches: how many a request made, and how many one waiting for the person may make.
            $this->db->exec(<<<SQL
                ALTER TABLE requests ADD COLUMN searches INTEGER NOT NULL DEFAULT 0;
                ALTER TABLE approvals ADD COLUMN searches INTEGER NOT NULL DEFAULT 0;
                SQL);
        }
        $this->db->exec('PRAGMA user_version = ' . self::VERSION);
        $this->db->exec('COMMIT');
    }

    /** @return list<array<string, mixed>> */
    public function All(string $sql, array $args = []): array
    {
        $r = $this->Run($sql, $args);
        $rows = [];
        while (($row = $r->fetchArray(SQLITE3_ASSOC)) !== false)
            $rows[] = $row;
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function One(string $sql, array $args = []): ?array
    {
        $row = $this->Run($sql, $args)->fetchArray(SQLITE3_ASSOC);
        return $row === false ? null : $row;
    }

    public function Value(string $sql, array $args = []): mixed
    {
        $row = $this->Run($sql, $args)->fetchArray(SQLITE3_NUM);
        return $row === false ? null : $row[0];
    }

    /** Runs a change; returns the new row's id for an INSERT. */
    public function Exec(string $sql, array $args = []): int
    {
        $this->Run($sql, $args);
        return $this->db->lastInsertRowID();
    }

    public function Changes(): int
    {
        return $this->db->changes();
    }

    /**
     * $fn inside BEGIN IMMEDIATE (one writer at a time, from the start): what reads then writes (a budget check and
     * its reservation) can't interleave with another worker's.
     */
    public function Write(callable $fn): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try
        {
            $out = $fn($this);
            $this->db->exec('COMMIT');
            return $out;
        }
        catch (\Throwable $e)
        {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function Setting(string $key, mixed $default = null): mixed
    {
        $v = $this->Value('SELECT value FROM settings WHERE key = ?', [$key]);
        return $v === null ? $default : json_decode($v, true);
    }

    public function SetSetting(string $key, mixed $value): void
    {
        if ($value === null)
            $this->Exec('DELETE FROM settings WHERE key = ?', [$key]);
        else
            $this->Exec('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value', [$key, json_encode($value)]);
    }

    private function Run(string $sql, array $args): \SQLite3Result
    {
        $st = $this->db->prepare($sql);
        foreach (array_values($args) as $i => $v)
            $st->bindValue($i + 1, $v, match (true) {
                is_int($v), is_bool($v) => SQLITE3_INTEGER,
                is_float($v) => SQLITE3_FLOAT,
                $v === null => SQLITE3_NULL,
                default => SQLITE3_TEXT,
            });
        return $st->execute();
    }
}
