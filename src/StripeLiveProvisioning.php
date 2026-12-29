<?php
declare(strict_types=1);

/** Initial-only configuration. No credential ever returns to the caller. */
final class StripeLiveProvisioning
{
    private function __construct(private string $dir){}
    public static function forProduction(string $root): self
    {
        $root = realpath($root);
        if ($root === false || basename($root) !== 'librairie.lepotager.org' ||
            basename(dirname($root)) !== 'public_html') {
            throw new RuntimeException('Configuration indisponible.');
        }
        return self::inPrivateDirectory(dirname($root, 2).'/.config/librairie-stripe-live');
    }

    /** Also permits a disposable, isolated directory in tests. */
    public static function inPrivateDirectory(string $dir): self
    {
        if (realpath($dir) !== $dir || !is_dir($dir) || is_link($dir) ||
            (fileperms($dir) & 0777) !== 0700) {
            throw new RuntimeException('Configuration indisponible.');
        }
        return new self($dir);
    }

    private function blank(): bool
    {
        $path = $this->dir.'/settings.php';
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || (fileperms($path) & 0777) !== 0600) {
            throw new RuntimeException('Configuration indisponible.');
        }
        if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
        $current = require $path;
        // Exact initial state only: never replace an existing or partial configuration.
        return is_array($current) && ($current['ready'] ?? null) === false &&
            ($current['enabled'] ?? null) === false && ($current['key'] ?? null) === '' &&
            ($current['snapshot'] ?? null) === '' && ($current['thin'] ?? null) === '';
    }

    public function available(): bool { return $this->blank(); }

    public function store(string $key, string $snapshot, string $thin): void
    {
        if (!preg_match('/\Ark_live_[A-Za-z0-9_]{16,480}\z/D', $key) ||
            !preg_match('/\Awhsec_[A-Za-z0-9_]{10,480}\z/D', $snapshot) ||
            !preg_match('/\Awhsec_[A-Za-z0-9_]{10,480}\z/D', $thin) ||
            hash_equals($snapshot, $thin)) {
            throw new InvalidArgumentException('Vérifiez les formats et utilisez deux secrets de signature distincts.');
        }
        $oldMask = umask(0077);
        $lock = null;
        $temp = null;
        try {
            $lockPath = $this->dir.'/provision.lock';
            if (is_link($lockPath)) throw new RuntimeException('Configuration indisponible.');
            $lock = @fopen($lockPath, 'c');
            if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Configuration indisponible.');
            if (!$this->blank()) throw new RuntimeException('Configuration déjà renseignée.');
            $temp = tempnam($this->dir, 'stripe-');
            if ($temp === false || dirname($temp) !== $this->dir || !chmod($temp, 0600)) {
                throw new RuntimeException('Configuration indisponible.');
            }
            $data = ['ready'=>false,'enabled'=>false,'key'=>$key,'snapshot'=>$snapshot,'thin'=>$thin];
            $payload = "<?php\ndeclare(strict_types=1);\nreturn ".var_export($data, true).";\n";
            if (file_put_contents($temp, $payload, LOCK_EX) !== strlen($payload) ||
                !rename($temp, $this->dir.'/settings.php')) {
                throw new RuntimeException('Configuration indisponible.');
            }
            $temp = null;
            if (function_exists('opcache_invalidate')) @opcache_invalidate($this->dir.'/settings.php', true);
        } finally {
            if (is_string($temp) && is_file($temp)) @unlink($temp);
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
            umask($oldMask);
        }
    }
}
