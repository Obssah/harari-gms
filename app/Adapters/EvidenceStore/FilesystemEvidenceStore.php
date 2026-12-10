<?php

namespace App\Adapters\EvidenceStore;

use App\Domain\Evidence\EvidenceMissing;
use App\Domain\Evidence\StorageArea;
use App\Ports\EvidenceStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * Development and tests only: objects as files under one root, one
 * directory per area, fanned out by the first two key bytes. Writes go to
 * a temporary file and are renamed into place, so a reader never sees half
 * an object. It refuses to start in production
 * (App\Providers\PortServiceProvider).
 */
final class FilesystemEvidenceStore implements EvidenceStore
{
    public function __construct(private readonly string $root) {}

    public function put(StorageArea $area, string $key, string $ciphertext): void
    {
        $path = $this->path($area, $key);
        $dir = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the evidence directory.');
        }

        $temp = $path.'.'.bin2hex(random_bytes(4)).'.part';

        if (file_put_contents($temp, $ciphertext, LOCK_EX) !== strlen($ciphertext) || ! chmod($temp, 0600) || ! rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException('Cannot write the evidence object.');
        }
    }

    public function get(StorageArea $area, string $key): string
    {
        $path = $this->path($area, $key);
        $bytes = is_file($path) ? file_get_contents($path) : false;

        if ($bytes === false) {
            throw new EvidenceMissing("No object {$key} in {$area->value}.");
        }

        return $bytes;
    }

    public function has(StorageArea $area, string $key): bool
    {
        return is_file($this->path($area, $key));
    }

    public function move(StorageArea $from, StorageArea $to, string $key): void
    {
        if ($this->has($to, $key) && ! $this->has($from, $key)) {
            return;
        }

        $target = $this->path($to, $key);

        if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0700, true) && ! is_dir(dirname($target))) {
            throw new RuntimeException('Cannot create the evidence directory.');
        }

        if (! $this->has($from, $key)) {
            throw new EvidenceMissing("No object {$key} in {$from->value}.");
        }

        if (! rename($this->path($from, $key), $target)) {
            throw new RuntimeException('Cannot move the evidence object.');
        }
    }

    public function delete(StorageArea $area, string $key): void
    {
        $path = $this->path($area, $key);

        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException('Cannot delete the evidence object.');
        }
    }

    private function path(StorageArea $area, string $key): string
    {
        if (preg_match('/^[0-9a-f]{64}$/', $key) !== 1) {
            throw new InvalidArgumentException('An object key is 64 lowercase hex characters.');
        }

        return implode('/', [rtrim($this->root, '/'), $area->value, substr($key, 0, 2), substr($key, 2, 2), $key]);
    }
}
