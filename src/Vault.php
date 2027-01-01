<?php

namespace XeAgent;

/**
 * The drive vault: an encrypted place on a removable drive that every xe app can keep things in (a backup of its
 * settings to move to another computer, keys, anything), opened by one password. It's a folder `xe-vault/` on the
 * drive:
 *
 *   vault.json           the format, the Argon2id settings + salt, and the vault's own random key, locked with the key
 *                        the password makes (so the password can change without touching the items)
 *   <app>/<name>.xev     one item per file: a header, its clear facts (app, name, label, saved, bytes, locked) and the
 *                        contents encrypted with XChaCha20-Poly1305 (the facts are its additional data, so they can't
 *                        be swapped or edited). An item `locked` with a password of its own needs both: its key =
 *                        BLAKE2b(vault key ‖ Argon2id(item password, its salt)).
 *   README.txt           what this is, for anyone who finds the drive
 *
 * Names, labels, dates and sizes can be read without the password; contents never. Nothing here keeps a password or a
 * key anywhere but in memory. Tests set $mounts, $root, $ops and $mem.
 */
final class Vault
{
    public const FOLDER = 'xe-vault';
    public const FORMAT = 'xe-vault v1';
    public const ITEM_HEADER = 'xe-vault item v1';
    public const MIN_PASSWORD = 10;
    public const MAX_ITEM = 20 * 1024 * 1024;

    /** Argon2id cost for new vaults and item passwords (kept in the files, so it can change later). */
    public static int $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
    public static int $mem = 128 * 1024 * 1024;
    /** Tests: a /proc/mounts-like text. */
    public static ?string $mounts = null;
    /** Tests: where /run/media and /media are. */
    public static string $root = '';
    /** Tests: the folders to take for Windows' drive letters (each "X:/" there). */
    public static ?array $letters = null;

    // region drives

    /**
     * Removable drives and other mounted media: [{path, name, writable, vault (bool), id (the vault's, or '')}].
     * Linux: mount points under /run/media/<user>, /media/<user> and /media. Windows: `LetterDrives()`.
     */
    public static function Drives(): array
    {
        if (self::$letters !== null || (self::$mounts === null && PHP_OS_FAMILY === 'Windows'))
            return self::LetterDrives();
        $text = self::$mounts ?? (string)@file_get_contents('/proc/mounts');
        $out = [];
        foreach (preg_split('~\R~', $text) as $line)
        {
            $parts = preg_split('~\s+~', trim($line));
            if (count($parts) < 2)
                continue;
            $path = preg_replace_callback('~\\\\([0-7]{3})~', fn($m) => chr(octdec($m[1])), $parts[1]);
            $rel = str_starts_with($path, self::$root . '/') ? substr($path, strlen(self::$root)) : '';
            if (!preg_match('~^/(run/media/[^/]+|media/[^/]+|media)/[^/]+$~', $rel) || isset($out[$path]) || !is_dir($path))
                continue;
            $out[$path] = self::Place($path);
        }
        return array_values($out);
    }

    /**
     * Windows: every drive letter from D on that has something in it, but the one Windows is on (%SystemDrive%).
     * PHP can't ask which drives are removable, and an external disk often says it's fixed anyway, so any other
     * drive counts: a USB stick, an external disk, a second partition. Paths are "E:/", names "E:".
     */
    public static function LetterDrives(): array
    {
        $system = strtoupper(substr((string)(getenv('SystemDrive') ?: 'C:'), 0, 1));
        $roots = self::$letters ?? array_map(fn($l) => "$l:/", array_filter(range('D', 'Z'), fn($l) => $l !== $system));
        $out = [];
        foreach ($roots as $root)
            if (@is_dir($root))
                $out[] = self::Place($root);
        return $out;
    }

    public static function Place(string $path): array
    {
        $head = self::Head($path);
        $name = preg_match('~^([A-Za-z]:)[/\\\\]?$~', $path, $m) ? strtoupper($m[1]) : basename($path);
        return ['path' => $path, 'name' => $name, 'writable' => is_writable($path), 'vault' => $head !== null, 'id' => $head['id'] ?? ''];
    }

    /** The vault's folder on a drive ("E:/" and "/run/media/me/stick" alike: one separator). */
    public static function Dir(string $drive): string
    {
        return rtrim($drive, '/\\') . '/' . self::FOLDER;
    }

    /** A drive the person or an app named: it must be one of Drives(). */
    public static function Drive(string $path): string
    {
        foreach (self::Drives() as $d)
            if ($d['path'] === $path)
                return $path;
        throw new \InvalidArgumentException('That drive isn\'t plugged in (or isn\'t a removable drive).');
    }

    /** vault.json, or null when the drive has no vault. Throws when it's there but damaged. */
    public static function Head(string $drive): ?array
    {
        $file = self::Dir($drive) . '/vault.json';
        if (!is_file($file))
            return null;
        $h = json_decode((string)@file_get_contents($file, false, null, 0, 100_000), true);
        if (!is_array($h) || ($h['format'] ?? '') !== self::FORMAT || ($h['kdf']['alg'] ?? '') !== 'argon2id13'
            || !self::Hex($h['kdf']['salt'] ?? null, SODIUM_CRYPTO_PWHASH_SALTBYTES) || !self::Hex($h['key']['nonce'] ?? null, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)
            || !self::Hex($h['key']['box'] ?? null) || (int)($h['kdf']['mem'] ?? 0) > 1024 * 1024 * 1024 || (int)($h['kdf']['ops'] ?? 0) < 1)
            throw new \RuntimeException('The vault on that drive is damaged (xe-vault/vault.json).');
        return $h;
    }

    // endregion

    // region the vault

    /** A new vault on a drive (refused when it has one). Returns the vault key (keep it in memory only). */
    public static function Create(string $drive, string $password): string
    {
        self::CheckPassword($password);
        if (self::Head($drive) !== null)
            throw new \RuntimeException('That drive has a vault already: open it with its password.');
        if (!is_writable($drive))
            throw new \RuntimeException('That drive can\'t be written (is it read-only?).');
        $dir = self::Dir($drive);
        @mkdir($dir, 0700, true);
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $head = ['format' => self::FORMAT, 'id' => bin2hex(random_bytes(8)), 'created' => gmdate('Y-m-d\TH:i:s\Z', Clock::Now())]
            + self::Wrap($key, $password);
        self::Put("$dir/vault.json", json_encode($head, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", false);
        self::Put("$dir/README.txt", self::Readme(), true);
        return $key;
    }

    /** The vault key, or a RuntimeException when the password doesn't open it. */
    public static function Open(string $drive, string $password): string
    {
        $h = self::Head($drive) ?? throw new \RuntimeException('That drive has no vault.');
        if ($password === '')
            throw new \RuntimeException('Type the vault\'s password.');
        $pw = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, hex2bin($h['kdf']['salt']), (int)$h['kdf']['ops'], (int)$h['kdf']['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $key = sodium_crypto_secretbox_open(hex2bin($h['key']['box']), hex2bin($h['key']['nonce']), $pw);
        sodium_memzero($pw);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES)
            throw new \RuntimeException('That password doesn\'t open the vault.');
        return $key;
    }

    /** A new password: the vault key is locked again with it (the items stay as they are). */
    public static function ChangePassword(string $drive, string $old, string $new): void
    {
        self::CheckPassword($new);
        $key = self::Open($drive, $old);
        $h = self::Head($drive);
        $h = array_merge($h, self::Wrap($key, $new), ['changed' => gmdate('Y-m-d\TH:i:s\Z', Clock::Now())]);
        sodium_memzero($key);
        self::Put(self::Dir($drive) . '/vault.json', json_encode($h, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", true);
    }

    private static function Wrap(string $key, string $password): array
    {
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $pw = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, $salt, self::$ops, self::$mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $box = sodium_crypto_secretbox($key, $nonce, $pw);
        sodium_memzero($pw);
        return ['kdf' => ['alg' => 'argon2id13', 'ops' => self::$ops, 'mem' => self::$mem, 'salt' => bin2hex($salt)], 'key' => ['nonce' => bin2hex($nonce), 'box' => bin2hex($box)]];
    }

    public static function CheckPassword(string $p): void
    {
        if (mb_strlen($p) < self::MIN_PASSWORD)
            throw new \InvalidArgumentException('Use a password of at least ' . self::MIN_PASSWORD . ' characters (a few words is good). Nothing can open the vault without it, so keep it somewhere safe too.');
    }

    // endregion

    // region items

    public static function CheckApp(string $app): string
    {
        $app = strtolower(trim($app));
        if (!preg_match('~^[a-z0-9][a-z0-9._-]{0,99}$~', $app))
            throw new \InvalidArgumentException('That app name can\'t be a folder.');
        return $app;
    }

    /** An item's name: letters, digits, . _ - (64 at most), lower case. */
    public static function CheckName(string $name): string
    {
        $name = strtolower(trim($name));
        if (!preg_match('~^[a-z0-9][a-z0-9._-]{0,63}$~', $name) || str_contains($name, '..'))
            throw new \InvalidArgumentException('An item\'s name is letters, digits, dots, dashes and underscores (64 at most), starting with a letter or digit.');
        return $name;
    }

    private static function File(string $drive, string $app, string $name): string
    {
        return self::Dir($drive) . '/' . self::CheckApp($app) . '/' . self::CheckName($name) . '.xev';
    }

    /** What the vault holds (every app's, or one app's): [{app, name, label, saved, bytes, locked}], newest first. */
    public static function Items(string $drive, ?string $app = null): array
    {
        $base = self::Dir($drive);
        $out = [];
        $apps = $app !== null ? [self::CheckApp($app)] : array_filter(@scandir($base) ?: [], fn($f) => $f[0] !== '.' && is_dir("$base/$f"));
        foreach ($apps as $a)
            foreach (glob("$base/$a/*.xev") ?: [] as $file)
                try
                {
                    $out[] = self::Read($file)['meta'];
                }
                catch (\RuntimeException)
                {
                }
        usort($out, fn($x, $y) => strcmp($y['saved'], $x['saved']));
        return $out;
    }

    /** One item's clear facts, or null when there's none. */
    public static function Meta(string $drive, string $app, string $name): ?array
    {
        $file = self::File($drive, $app, $name);
        return is_file($file) ? self::Read($file)['meta'] : null;
    }

    /** The extra key part an item password makes (with the item's own salt and costs). */
    public static function ItemPart(string $password, string $salt, int $ops, int $mem): string
    {
        if ($mem > 1024 * 1024 * 1024 || $ops < 1)
            throw new \RuntimeException('The item is damaged.');
        return sodium_crypto_pwhash(32, $password, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    /** A new salt and costs for an item password. */
    public static function NewItemLock(string $password): array
    {
        self::CheckPassword($password);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        return ['salt' => $salt, 'ops' => self::$ops, 'mem' => self::$mem, 'part' => self::ItemPart($password, $salt, self::$ops, self::$mem)];
    }

    private static function ItemKey(string $vaultKey, ?string $part): string
    {
        return $part === null ? $vaultKey : sodium_crypto_generichash($vaultKey . $part, '', 32);
    }

    /**
     * Writes an item. $lock = null (the vault's password is enough) or NewItemLock()'s {salt, ops, mem, part}.
     * @return array its facts
     */
    public static function Seal(string $drive, string $vaultKey, string $app, string $name, string $label, string $data, ?array $lock = null): array
    {
        if (strlen($data) > self::MAX_ITEM)
            throw new \InvalidArgumentException('An item can hold ' . (self::MAX_ITEM >> 20) . ' MB at most.');
        $file = self::File($drive, $app, $name);
        $meta = ['app' => self::CheckApp($app), 'name' => self::CheckName($name), 'label' => mb_substr(trim(preg_replace('~[\x00-\x1f]+~', ' ', $label)), 0, 120),
            'saved' => gmdate('Y-m-d\TH:i:s\Z', Clock::Now()), 'bytes' => strlen($data), 'locked' => $lock !== null];
        if ($lock !== null)
            $meta += ['salt' => bin2hex($lock['salt']), 'ops' => (int)$lock['ops'], 'mem' => (int)$lock['mem']];
        $line = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $key = self::ItemKey($vaultKey, $lock['part'] ?? null);
        $box = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($data, self::ITEM_HEADER . "\n" . $line, $nonce, $key);
        sodium_memzero($key);
        @mkdir(dirname($file), 0700, true);
        self::Put($file, self::ITEM_HEADER . "\n$line\n" . base64_encode($nonce) . "\n" . base64_encode($box) . "\n", true);
        return self::View($meta);
    }

    /** An item's contents. $itemPassword is needed (and checked) only for a locked item. */
    public static function Unseal(string $drive, string $vaultKey, string $app, string $name, ?string $itemPassword = null, ?string $part = null): array
    {
        $file = self::File($drive, $app, $name);
        if (!is_file($file))
            throw new \InvalidArgumentException('There\'s no such item in that vault.');
        $r = self::Read($file);
        $m = $r['raw'];
        if (!empty($m['locked']) && $part === null)
        {
            if ($itemPassword === null || $itemPassword === '')
                throw new \RuntimeException('That item has a password of its own.');
            if (!self::Hex($m['salt'] ?? null, SODIUM_CRYPTO_PWHASH_SALTBYTES))
                throw new \RuntimeException('The item is damaged.');
            $part = self::ItemPart($itemPassword, hex2bin($m['salt']), (int)($m['ops'] ?? 0), (int)($m['mem'] ?? 0));
        }
        $key = self::ItemKey($vaultKey, empty($m['locked']) ? null : $part);
        $data = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($r['box'], self::ITEM_HEADER . "\n" . $r['line'], $r['nonce'], $key);
        sodium_memzero($key);
        if ($data === false)
            throw new \RuntimeException(empty($m['locked']) ? 'That item doesn\'t open with this vault (it\'s damaged, or from another vault).' : 'That item password doesn\'t open it.');
        return ['meta' => $r['meta'], 'data' => $data];
    }

    /** The key part an item's password makes, checked by opening it (null for an item without one). */
    public static function CheckItem(string $drive, string $vaultKey, string $app, string $name, ?string $itemPassword): ?array
    {
        $m = self::Meta($drive, $app, $name);
        if ($m === null || !$m['locked'])
            return null;
        if ((string)$itemPassword === '')
            throw new \RuntimeException('That item has a password of its own: type it too.');
        $raw = self::Read(self::File($drive, $app, $name))['raw'];
        $part = self::ItemPart((string)$itemPassword, hex2bin($raw['salt']), (int)$raw['ops'], (int)$raw['mem']);
        self::Unseal($drive, $vaultKey, $app, $name, null, $part);
        return ['salt' => hex2bin($raw['salt']), 'ops' => (int)$raw['ops'], 'mem' => (int)$raw['mem'], 'part' => $part];
    }

    public static function Delete(string $drive, string $app, string $name): void
    {
        $file = self::File($drive, $app, $name);
        if (!is_file($file))
            throw new \InvalidArgumentException('There\'s no such item in that vault.');
        unlink($file);
        @rmdir(dirname($file));
    }

    private static function Read(string $file): array
    {
        $text = (string)@file_get_contents($file, false, null, 0, self::MAX_ITEM * 2);
        $lines = explode("\n", $text);
        $meta = json_decode($lines[1] ?? '', true);
        $nonce = base64_decode($lines[2] ?? '', true);
        $box = base64_decode($lines[3] ?? '', true);
        if (($lines[0] ?? '') !== self::ITEM_HEADER || !is_array($meta) || !is_string($meta['app'] ?? null) || !is_string($meta['name'] ?? null)
            || $nonce === false || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES || $box === false)
            throw new \RuntimeException('The item is damaged.');
        return ['meta' => self::View($meta), 'raw' => $meta, 'line' => $lines[1], 'nonce' => $nonce, 'box' => $box];
    }

    private static function View(array $m): array
    {
        return ['app' => (string)$m['app'], 'name' => (string)$m['name'], 'label' => (string)($m['label'] ?? ''), 'saved' => (string)($m['saved'] ?? ''),
            'bytes' => (int)($m['bytes'] ?? 0), 'locked' => !empty($m['locked'])];
    }

    // endregion

    private static function Hex(mixed $v, ?int $bytes = null): bool
    {
        return is_string($v) && preg_match('~^[0-9a-f]+$~', $v) && strlen($v) % 2 === 0 && ($bytes === null || strlen($v) === 2 * $bytes);
    }

    /** Writes a file whole (a temp name, then renamed): never a half-written vault on a drive pulled out. */
    private static function Put(string $file, string $text, bool $replace): void
    {
        if (!$replace && file_exists($file))
            throw new \RuntimeException("$file is there already.");
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $text) !== strlen($text))
        {
            @unlink($tmp);
            throw new \RuntimeException('It couldn\'t be written to the drive (is it full, or read-only?).');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file))
        {
            @unlink($tmp);
            throw new \RuntimeException('It couldn\'t be written to the drive.');
        }
    }

    private static function Readme(): string
    {
        return <<<TXT
            xe-vault
            ========

            This folder is an encrypted vault that xe apps (phpxe-desktop apps such as xe-tube and xe-deploy) keep
            things in through xe-agent. Plug the drive into a computer with xe-agent and an app can save to it or load
            from it; you type the vault's password in xe-agent's own window each time.

            vault.json      the vault's key, locked with your password (Argon2id + XSalsa20-Poly1305, libsodium)
            <app>/*.xev     each app's items (XChaCha20-Poly1305); some also have a password of their own

            Names, dates and sizes can be read without the password; what's inside can't. Without the password nothing
            can open it, so keep the password somewhere safe. Don't edit these files by hand.

            TXT;
    }
}
