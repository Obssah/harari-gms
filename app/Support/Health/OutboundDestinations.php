<?php

namespace App\Support\Health;

/**
 * Every network destination the application's configuration points to,
 * for the data-residency check on the system health page (D18; Q106).
 *
 * Each has a purpose key, its host and port, and its route: the private
 * network between the GMS VMs, a local socket, or the egress forward proxy
 * (architecture §6; hosting annex §7). An outside destination is compared
 * with the proxy's allow-list (`gms.egress_allowed_hosts`): `listed` is
 * false when the proxy would refuse it, and null for the private routes.
 * The page reports what is configured; it does not resolve or call
 * anything.
 */
final class OutboundDestinations
{
    public const PRIVATE_NETWORK = 'private_network';

    public const LOCAL_SOCKET = 'local_socket';

    public const EGRESS_PROXY = 'egress_proxy';

    /**
     * @return list<array{purpose: string, host: string, port: ?int, route: string, listed: ?bool}>
     */
    public static function list(): array
    {
        $destinations = [];

        $connection = config('database.connections.'.config('database.default'));
        if (is_array($connection) && is_string($connection['host'] ?? null) && $connection['host'] !== '') {
            $destinations[] = self::private('database', $connection['host'], $connection['port'] ?? null);
        }

        if (in_array('redis', [config('queue.default'), config('cache.default'), config('session.driver')], true)) {
            $redis = config('database.redis.default');
            if (is_array($redis) && is_string($redis['host'] ?? null) && $redis['host'] !== '') {
                $destinations[] = self::private('valkey', $redis['host'], $redis['port'] ?? null);
            }
        }

        $clamd = (string) config('gms.clamd');
        if ($clamd !== '') {
            $destinations[] = str_starts_with($clamd, 'unix://')
                ? ['purpose' => 'malware_scanner', 'host' => '', 'port' => null, 'route' => self::LOCAL_SOCKET, 'listed' => null]
                : self::private('malware_scanner', (string) parse_url($clamd, PHP_URL_HOST), parse_url($clamd, PHP_URL_PORT));
        }

        $mailer = config('mail.mailers.'.config('mail.default'));
        if (is_array($mailer) && ($mailer['transport'] ?? null) === 'smtp' && is_string($mailer['host'] ?? null) && $mailer['host'] !== '') {
            $destinations[] = self::private('mail_relay', $mailer['host'], $mailer['port'] ?? null);
        }

        $issuer = (string) config('gms.fayda.issuer');
        if (config('gms.fayda.adapter') === 'esignet' && $issuer !== '') {
            $port = parse_url($issuer, PHP_URL_PORT);
            $destinations[] = self::outside('fayda_esignet', (string) parse_url($issuer, PHP_URL_HOST), is_int($port) ? $port : 443);
        }

        return $destinations;
    }

    /** @return array{purpose: string, host: string, port: ?int, route: string, listed: ?bool} */
    private static function private(string $purpose, string $host, mixed $port): array
    {
        return ['purpose' => $purpose, 'host' => $host, 'port' => is_numeric($port) ? (int) $port : null, 'route' => self::PRIVATE_NETWORK, 'listed' => null];
    }

    /** @return array{purpose: string, host: string, port: ?int, route: string, listed: ?bool} */
    private static function outside(string $purpose, string $host, int $port): array
    {
        /** @var list<string> $allowed */
        $allowed = (array) config('gms.egress_allowed_hosts', []);

        return ['purpose' => $purpose, 'host' => $host, 'port' => $port, 'route' => self::EGRESS_PROXY, 'listed' => in_array(strtolower($host), $allowed, true)];
    }
}
