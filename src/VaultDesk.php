<?php

namespace XeAgent;

/**
 * xe-agent as the bridge between apps and the drive vault (`Vault`). An app asks to save or load one of its items; the
 * call waits (`WAIT` at most) while xe-agent's own window (/vault?id=, opened by `onAsk`) shows the person what it
 * wants and takes the vault's password (and an item's own password, when it has one). An app never sees a password,
 * another app's items or the vault key.
 *
 * The key never touches xe-agent's disk either: the waiting call makes a one-off key pair and keeps its secret half in
 * memory; the window, once the passwords check out, seals what's needed (the vault key, an item's key part) to its
 * public half (`sodium_crypto_box_seal`) in `vault_requests.sealed`, and the waiting call opens it, does the work and
 * wipes the row. A save's contents stay in the waiting call's memory the whole time.
 */
final class VaultDesk
{
    public const WAIT = 300;
    public const KINDS = ['save', 'load'];

    public ?\Closure $onAsk = null;
    public ?\Closure $onEnded = null;
    /** Tests: called while waiting (the window's part). */
    public ?\Closure $whileWaiting = null;
    public int $wait = self::WAIT;

    public function __construct(private Db $db)
    {
    }

    // region for apps (/v1/vault/…)

    /** The drives plugged in: [{path, name, writable, vault}]. */
    public function Drives(): array
    {
        return array_map(fn($d) => ['path' => $d['path'], 'name' => $d['name'], 'writable' => $d['writable'], 'vault' => $d['vault']], Vault::Drives());
    }

    /** The app's own items on every vault plugged in (or one drive): [{drive, drive_name, name, label, saved, bytes, locked}]. */
    public function List(array $app, array $in): array
    {
        $out = [];
        foreach ($this->VaultDrives($in) as $d)
            foreach (Vault::Items($d['path'], $app['slug']) as $i)
                $out[] = ['drive' => $d['path'], 'drive_name' => $d['name']] + array_diff_key($i, ['app' => 1]);
        return $out;
    }

    /**
     * Saves {name, data (base64), label?, drive?, protect?} once the person has opened the vault in xe-agent's window.
     * @return array {saved: {drive, name, label, saved, bytes, locked}}
     */
    public function Save(array $app, array $in): array
    {
        $name = $this->Name($in);
        $data = base64_decode((string)($in['data'] ?? ''), true);
        if ($data === false || !isset($in['data']))
            throw new ApiError('bad_request', '`data` is the item\'s contents in base64.', 400);
        if (strlen($data) > Vault::MAX_ITEM)
            throw new ApiError('too_large', 'An item can hold ' . (Vault::MAX_ITEM >> 20) . ' MB at most.', 413);
        $label = mb_substr(trim((string)($in['label'] ?? '')), 0, 120);
        $p = $this->Ask($app, 'save', $name, $label, strlen($data), !empty($in['protect']), $this->AskedDrive($in));
        try
        {
            $saved = Vault::Seal($p['drive'], $p['key'], $app['slug'], $name, $label !== '' ? $label : $name, $data, $p['lock']);
        }
        catch (\InvalidArgumentException | \RuntimeException $e)
        {
            throw new ApiError('drive_error', $e->getMessage(), 500);
        }
        finally
        {
            $this->Wipe($p);
        }
        return ['saved' => ['drive' => $p['drive'], 'name' => $saved['name'], 'label' => $saved['label'], 'saved' => $saved['saved'], 'bytes' => $saved['bytes'], 'locked' => $saved['locked']]];
    }

    /** Loads {name, drive?}: {data (base64), name, label, saved, bytes, locked, drive}. */
    public function Load(array $app, array $in): array
    {
        $name = $this->Name($in);
        $drive = $this->AskedDrive($in);
        $has = array_filter($this->VaultDrives($drive === '' ? [] : ['drive' => $drive]), fn($d) => Vault::Meta($d['path'], $app['slug'], $name) !== null);
        if (!$has)
            throw new ApiError('not_found', "There's no \"$name\" of this app in a vault plugged in.", 404);
        $p = $this->Ask($app, 'load', $name, '', 0, false, $drive);
        try
        {
            $r = Vault::Unseal($p['drive'], $p['key'], $app['slug'], $name, null, $p['lock']['part'] ?? null);
        }
        catch (\InvalidArgumentException | \RuntimeException $e)
        {
            throw new ApiError('drive_error', $e->getMessage(), 500);
        }
        finally
        {
            $this->Wipe($p);
        }
        $m = $r['meta'];
        return ['data' => base64_encode($r['data']), 'name' => $m['name'], 'label' => $m['label'], 'saved' => $m['saved'], 'bytes' => $m['bytes'],
            'locked' => $m['locked'], 'drive' => $p['drive']];
    }

    private function Name(array $in): string
    {
        try
        {
            return Vault::CheckName((string)($in['name'] ?? ''));
        }
        catch (\InvalidArgumentException $e)
        {
            throw new ApiError('bad_request', $e->getMessage(), 400);
        }
    }

    private function AskedDrive(array $in): string
    {
        $drive = (string)($in['drive'] ?? '');
        if ($drive === '')
            return '';
        try
        {
            return Vault::Drive($drive);
        }
        catch (\InvalidArgumentException $e)
        {
            throw new ApiError('no_drive', $e->getMessage(), 404);
        }
    }

    /** Drives with a vault (only $in['drive'] when it names one). */
    private function VaultDrives(array $in): array
    {
        $drive = (string)($in['drive'] ?? '');
        return array_values(array_filter(Vault::Drives(), fn($d) => $d['vault'] && ($drive === '' || $d['path'] === $drive)));
    }

    /** Asks the person and waits; returns what the window sealed for this call: {drive, key, lock}. */
    private function Ask(array $app, string $kind, string $name, string $label, int $bytes, bool $protect, string $drive): array
    {
        $pair = sodium_crypto_box_keypair();
        $id = $this->db->Exec('INSERT INTO vault_requests (app_id, kind, name, label, bytes, protect, drive, public_key, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$app['id'], $kind, $name, $label, $bytes, $protect ? 1 : 0, $drive, bin2hex(sodium_crypto_box_publickey($pair)), Clock::Stamp()]);
        if ($this->onAsk !== null)
            try { ($this->onAsk)($this->Get($id)); } catch (\Throwable) { }
        $r = $this->Wait($id);
        if ($this->onEnded !== null)
            try { ($this->onEnded)($r); } catch (\Throwable) { }
        $sealed = $this->db->Value('SELECT sealed FROM vault_requests WHERE id = ?', [$id]);
        $this->db->Exec("UPDATE vault_requests SET sealed = NULL, status = CASE status WHEN 'ready' THEN 'done' ELSE status END WHERE id = ?", [$id]);
        if ($r['status'] === 'rejected')
            throw new ApiError('rejected', 'The person said no.', 403);
        if ($r['status'] !== 'ready' || !is_string($sealed))
            throw new ApiError('not_confirmed', 'Nobody opened the vault in time.', 408);
        $json = sodium_crypto_box_seal_open(hex2bin($sealed), $pair);
        sodium_memzero($pair);
        $p = $json === false ? null : json_decode($json, true);
        if ($json !== false)
            sodium_memzero($json);
        if (!is_array($p))
            throw new ApiError('drive_error', 'The vault\'s answer couldn\'t be opened.', 500);
        $lock = $p['lock'] === null ? null : ['salt' => hex2bin($p['lock']['salt']), 'ops' => (int)$p['lock']['ops'], 'mem' => (int)$p['lock']['mem'], 'part' => hex2bin($p['lock']['part'])];
        return ['drive' => (string)$p['drive'], 'key' => hex2bin($p['key']), 'lock' => $lock];
    }

    private function Wipe(array &$p): void
    {
        sodium_memzero($p['key']);
        if ($p['lock'] !== null)
            sodium_memzero($p['lock']['part']);
    }

    private function Wait(int $id): array
    {
        $until = microtime(true) + $this->wait;
        while (true)
        {
            if ($this->whileWaiting !== null)
                ($this->whileWaiting)($id);
            $r = $this->Get($id);
            if ($r === null || $r['status'] !== 'waiting')
                return $r ?? ['status' => 'rejected'];
            if (microtime(true) >= $until)
                break;
            usleep(250_000);
        }
        $this->db->Exec("UPDATE vault_requests SET status = 'expired', decided_at = ? WHERE id = ? AND status = 'waiting'", [Clock::Stamp(), $id]);
        return $this->Get($id);
    }

    // endregion

    // region for the window

    /** A request with its app's name and folder (never the sealed answer or the public key). */
    public function Get(int $id): ?array
    {
        $r = $this->db->One('SELECT v.*, a.name AS app_name, a.slug AS app_slug FROM vault_requests v JOIN apps a ON a.id = v.app_id WHERE v.id = ?', [$id]);
        if ($r === null)
            return null;
        unset($r['sealed'], $r['public_key']);
        foreach (['id', 'app_id', 'bytes'] as $k)
            $r[$k] = (int)$r[$k];
        $r['protect'] = (bool)$r['protect'];
        return $r;
    }

    /** @return list<array> the ones still waiting, oldest first */
    public function Waiting(): array
    {
        $this->Expire();
        return array_values(array_filter(array_map(fn($r) => $this->Get((int)$r['id']), $this->db->All("SELECT id FROM vault_requests WHERE status = 'waiting' ORDER BY id"))));
    }

    public function SetWindow(int $id, string $label): void
    {
        $this->db->Exec('UPDATE vault_requests SET window = ? WHERE id = ?', [$label, $id]);
    }

    /** What the window shows beside a request: the drives, and on each vault the item asked about (if it's there). */
    public function Choices(array $r): array
    {
        return array_map(function ($d) use ($r) {
            $item = null;
            if ($d['vault'])
                try { $item = Vault::Meta($d['path'], $r['app_slug'], $r['name']); } catch (\Throwable) { }
            return $d + ['item' => $item];
        }, Vault::Drives());
    }

    /**
     * The person's answer from the window: {approve, drive, password, create?, item_password?, protect?}. A wrong password
     * throws (the request keeps waiting, so they can try again). Returns false when it's no longer waiting.
     */
    public function Decide(int $id, array $b): bool
    {
        $r = $this->Get($id) ?? throw new \InvalidArgumentException('There\'s no such request.');
        if ($r['status'] !== 'waiting')
            return false;
        if (empty($b['approve']))
        {
            $this->db->Exec("UPDATE vault_requests SET status = 'rejected', decided_at = ? WHERE id = ? AND status = 'waiting'", [Clock::Stamp(), $id]);
            return $this->db->Changes() === 1;
        }
        $drive = Vault::Drive((string)($b['drive'] ?? ''));
        if ($r['drive'] !== '' && $drive !== $r['drive'])
            throw new \InvalidArgumentException("{$r['app_name']} asked for the vault on " . basename($r['drive']) . '.');
        $password = (string)($b['password'] ?? '');
        $itemPassword = (string)($b['item_password'] ?? '');
        $key = !empty($b['create']) ? Vault::Create($drive, $password) : Vault::Open($drive, $password);
        $lock = null;
        try
        {
            $app = $r['app_slug'];
            $have = Vault::Meta($drive, $app, $r['name']);
            if ($r['kind'] === 'load')
            {
                if ($have === null)
                    throw new \InvalidArgumentException("There's no \"{$r['name']}\" of {$r['app_name']} in that vault.");
                if ($have['locked'] && $itemPassword === '')
                    throw new \InvalidArgumentException('It has a password of its own too: type that one as well.');
                $lock = Vault::CheckItem($drive, $key, $app, $r['name'], $itemPassword);
                if ($lock === null)
                    Vault::Unseal($drive, $key, $app, $r['name']);
            }
            else
            {
                if ($have !== null && $have['locked'])
                {
                    if ($itemPassword === '')
                        throw new \InvalidArgumentException('The copy there has a password of its own: type it to replace it.');
                    Vault::CheckItem($drive, $key, $app, $r['name'], $itemPassword);
                }
                $protect = array_key_exists('protect', $b) ? !empty($b['protect']) : ($r['protect'] || ($have['locked'] ?? false));
                if ($protect)
                {
                    if ($itemPassword === '')
                        throw new \InvalidArgumentException('Type the item\'s own password too (or untick it).');
                    $lock = Vault::NewItemLock($itemPassword);
                }
            }
            $payload = json_encode(['drive' => $drive, 'key' => bin2hex($key), 'lock' => $lock === null ? null
                : ['salt' => bin2hex($lock['salt']), 'ops' => $lock['ops'], 'mem' => $lock['mem'], 'part' => bin2hex($lock['part'])]]);
            $public = hex2bin((string)$this->db->Value('SELECT public_key FROM vault_requests WHERE id = ?', [$id]));
            $sealed = bin2hex(sodium_crypto_box_seal($payload, $public));
            sodium_memzero($payload);
        }
        finally
        {
            sodium_memzero($key);
            if ($lock !== null)
                sodium_memzero($lock['part']);
        }
        $this->db->Exec("UPDATE vault_requests SET status = 'ready', drive = ?, sealed = ?, decided_at = ? WHERE id = ? AND status = 'waiting'",
            [$drive, $sealed, Clock::Stamp(), $id]);
        return $this->db->Changes() === 1;
    }

    /** Ones nobody waits for any more. */
    public function Expire(): void
    {
        $this->db->Exec("UPDATE vault_requests SET status = 'expired', sealed = NULL, decided_at = ? WHERE status IN ('waiting', 'ready') AND created_at < ?",
            [Clock::Stamp(), Clock::Stamp(Clock::Now() - self::WAIT - 30)]);
    }

    // endregion

    // region the vault page in the window

    /** Every drive, and on each vault every app's items (with the app's name when xe-agent knows it). */
    public function Overview(): array
    {
        $names = [];
        foreach ($this->db->All('SELECT slug, name FROM apps') as $a)
            $names[strtolower($a['slug'])] = $a['name'];
        return array_map(function ($d) use ($names) {
            $items = [];
            $problem = '';
            if ($d['vault'])
                try
                {
                    $items = array_map(fn($i) => $i + ['app_name' => $names[$i['app']] ?? $i['app']], Vault::Items($d['path']));
                }
                catch (\Throwable $e)
                {
                    $problem = $e->getMessage();
                }
            return $d + ['items' => $items, 'problem' => $problem];
        }, Vault::Drives());
    }

    /** Deletes an item: the vault's password, and its own when it has one. */
    public function Delete(string $drive, string $app, string $name, string $password, string $itemPassword = ''): void
    {
        $drive = Vault::Drive($drive);
        $key = Vault::Open($drive, $password);
        try
        {
            $m = Vault::Meta($drive, $app, $name) ?? throw new \InvalidArgumentException('There\'s no such item in that vault.');
            if ($m['locked'])
                Vault::CheckItem($drive, $key, $app, $name, $itemPassword);
            else
                Vault::Unseal($drive, $key, $app, $name);
        }
        finally
        {
            sodium_memzero($key);
        }
        Vault::Delete($drive, $app, $name);
    }

    // endregion
}
