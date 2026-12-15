<?php

namespace App\Providers;

use App\Adapters\EvidenceStore\FilesystemEvidenceStore;
use App\Adapters\Fayda\EsignetClient;
use App\Adapters\Fayda\FakeFaydaClient;
use App\Adapters\KeyManager\LocalKeyManager;
use App\Adapters\MalwareScanner\ClamdScanner;
use App\Adapters\MetadataStripper\FfmpegAudioStripper;
use App\Adapters\MetadataStripper\GdMetadataStripper;
use App\Adapters\MetadataStripper\MetadataStrippers;
use App\Adapters\MetadataStripper\OfficeMetadataStripper;
use App\Adapters\MetadataStripper\QpdfMetadataStripper;
use App\Ports\EvidenceStore;
use App\Ports\FaydaClient;
use App\Ports\KeyManager;
use App\Ports\MalwareScanner;
use App\Ports\MetadataStripper;
use App\Support\Messaging\InboundSmsGateway;
use App\Support\Messaging\NoticeGateways;
use App\Support\Messaging\NoticeRenderer;
use App\Support\Messaging\TemplateTexts;
use Illuminate\Contracts\Mail\Mailer;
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

        $this->app->singleton(MalwareScanner::class, function (): MalwareScanner {
            $address = (string) config('gms.clamd');

            if ($address === '') {
                throw new RuntimeException('GMS_CLAMD must be set on the worker (ADR-0011).');
            }

            return new ClamdScanner($address);
        });

        // Images by GD; DOCX and XLSX without their properties (TM-6.2);
        // sound re-encoded by FFmpeg (ADR-0038).
        $this->app->singleton(MetadataStripper::class, fn (): MetadataStripper => new MetadataStrippers(
            new GdMetadataStripper,
            new OfficeMetadataStripper,
            new QpdfMetadataStripper(config()->string('gms.qpdf', 'qpdf')),
            new FfmpegAudioStripper(config()->string('gms.ffmpeg', 'ffmpeg')),
        ));

        // Fayda is optional (DPIA §4.2): unconfigured, isConfigured() is
        // false and every other call throws.
        $this->app->singleton(FaydaClient::class, function (): FaydaClient {
            if (config('gms.fayda.adapter') === 'fake') {
                if ($this->app->isProduction()) {
                    throw new RuntimeException('The fake Fayda client is for tests and staging only.');
                }

                return new FakeFaydaClient;
            }

            /** @var array{issuer?: ?string, client_id?: ?string, private_key_path?: ?string, acr_values?: ?string} $config */
            $config = (array) config('gms.fayda');

            return new EsignetClient($config);
        });

        // Notice gateways (issue #148): none unless configured per channel.
        $this->app->singleton(NoticeGateways::class, function (): NoticeGateways {
            /** @var array<string, ?string> $config */
            $config = (array) config('gms.notice_gateways');

            return new NoticeGateways($config, $this->app->isProduction(), $this->app->make(Mailer::class), (string) config('mail.from.address'));
        });

        // The SMS aggregator's webhook (ADR-0036 part a): none unless configured.
        $this->app->singleton(InboundSmsGateway::class, fn (): InboundSmsGateway => new InboundSmsGateway(
            ($adapter = config('gms.sms_inbound.gateway')) === null ? null : (string) $adapter,
            (string) config('gms.sms_inbound.secret'),
            $this->app->isProduction(),
        ));

        $this->app->singleton(NoticeRenderer::class, fn (): NoticeRenderer => new NoticeRenderer(
            $this->app->make(TemplateTexts::class),
            (string) config('gms.citizen_host'),
        ));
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
