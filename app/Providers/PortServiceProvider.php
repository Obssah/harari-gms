<?php

namespace App\Providers;

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Adapters\KeyManager\LocalKeyManager;
use App\Ports\EvidenceStore;
use App\Ports\KeyManager;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Binds each port to its adapter (architecture.md §4). Every port fails
 * closed: without a configured adapter, resolving it throws.
 */
final class PortServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(KeyManager::class, function (): KeyManager {
            return match (config('gms.key_manager')) {
                'local' => $this->localKeyManager(),
                default => throw new RuntimeException('GMS_KEY_MANAGER must be set (local in development and tests; OpenBao comes with staging).'),
            };
        });

        $this->app->singleton(EvidenceStore::class, function (): EvidenceStore {
            if ($this->app->isProduction()) {
                throw new RuntimeException('The filesystem evidence store is for development and tests only; the in-country object store adapter comes with staging.');
            }

            return new FilesystemEvidenceStore(storage_path('app/evidence'));
        });
    }

    private function localKeyManager(): LocalKeyManager
    {
        if ($this->app->isProduction()) {
            throw new RuntimeException('The local key manager is for development and tests only.');
        }

        $appKey = (string) config('app.key');
        $root = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;

        return new LocalKeyManager((string) $root);
    }
}
