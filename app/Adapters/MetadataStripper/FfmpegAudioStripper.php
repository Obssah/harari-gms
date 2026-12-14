<?php

namespace App\Adapters\MetadataStripper;

use App\Domain\Evidence\SafeCopy;
use App\Domain\Evidence\ScannerUnavailable;
use App\Ports\MetadataStripper;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The cleaned copy of a sound file or voice note (ADR-0038 point 4; issue
 * #968): FFmpeg re-encodes its first audio stream to Ogg/Opus, mono,
 * 16 kHz, about 24 kbit/s. Nothing else survives: no tags, chapters,
 * cover picture, video or the encoder's name, so nothing in the copy
 * names the phone or the person. Staff listen to this copy; the original
 * stays behind the logged, step-up download.
 *
 * FFmpeg (LGPL, a Debian package on the worker host) reads only the
 * container the bytes were detected as, and only from the scratch file:
 * no other demuxer and no network or other protocol. A file it cannot
 * decode, or one without sound, gets no copy. When FFmpeg itself does not
 * run, the item stays pending (ScannerUnavailable) rather than lose its
 * copy, and the health check "audio_tool" fails.
 *
 * The copy's length is read from its last Ogg page, so the worker can
 * refuse a voice note that is too long (Q283).
 */
final readonly class FfmpegAudioStripper implements MetadataStripper
{
    public const TIMEOUT_SECONDS = 120;

    public const MIME_TYPE = 'audio/ogg';

    /** The stored type => the only FFmpeg demuxer that may read it. */
    private const DEMUXERS = [
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'mov',
        'audio/ogg' => 'ogg',
        'audio/webm' => 'matroska',
    ];

    /** Opus timestamps count 48,000 per second, whatever the sample rate (RFC 7845 §4). */
    private const OPUS_GRANULE_RATE = 48000;

    public function __construct(private string $binary = 'ffmpeg') {}

    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy
    {
        $demuxer = self::DEMUXERS[$mimeType] ?? null;
        if ($demuxer === null) {
            return null;
        }

        $in = self::scratchFile('in');
        $out = self::scratchFile('ogg');

        try {
            // The plaintext is on disk only while this runs, readable by
            // this user alone.
            if (! self::writePrivate($in, $bytes)) {
                return null;
            }

            $process = new Process([
                $this->binary, '-nostdin', '-hide_banner', '-loglevel', 'error',
                '-protocol_whitelist', 'file', '-f', $demuxer, '-i', $in,
                '-map', '0:a:0', '-vn', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1',
                '-ac', '1', '-ar', '16000', '-c:a', 'libopus', '-b:a', '24k', '-application', 'voip',
                '-fflags', '+bitexact', '-flags:a', '+bitexact', '-f', 'ogg', $out,
            ], null, null, null, self::TIMEOUT_SECONDS);

            try {
                $process->run();
            } catch (ProcessStartFailedException $e) {
                throw new ScannerUnavailable('FFmpeg does not run.', previous: $e);
            }

            // 127: the shell found no such program.
            if ($process->getExitCode() === 127) {
                throw new ScannerUnavailable('FFmpeg does not run.');
            }
            if ($process->getExitCode() !== 0 || ! is_file($out)) {
                return null;
            }

            $copy = file_get_contents($out);
            $seconds = $copy === false ? null : self::opusSeconds($copy);

            return $copy === false || $seconds === null ? null : new SafeCopy($copy, self::MIME_TYPE, $seconds);
        } catch (ScannerUnavailable $e) {
            throw $e;
        } catch (Throwable) {
            return null;
        } finally {
            foreach ([$in, $out] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * How long an Ogg/Opus file plays: the last page's granule position
     * less the pre-skip in the OpusHead (RFC 7845 §4, §5.1); null when the
     * file is not one. The pages are walked from the start by their
     * headers (RFC 3533 §6), so "OggS" inside the sound is never taken for
     * a page.
     */
    public static function opusSeconds(string $ogg): ?float
    {
        $length = strlen($ogg);
        $skip = null;
        $granule = null;

        for ($at = 0; $at < $length;) {
            if ($at + 27 > $length || substr($ogg, $at, 4) !== 'OggS') {
                return null;
            }
            $segments = ord($ogg[$at + 26]);
            if ($at + 27 + $segments > $length) {
                return null;
            }
            $body = 0;
            for ($i = 0; $i < $segments; $i++) {
                $body += ord($ogg[$at + 27 + $i]);
            }
            $data = $at + 27 + $segments;
            if ($data + $body > $length) {
                return null;
            }

            if ($skip === null) {
                if ($body < 19 || substr($ogg, $data, 8) !== 'OpusHead') {
                    return null;
                }
                /** @var array{skip: int} $head */
                $head = unpack('vskip', $ogg, $data + 10);
                $skip = $head['skip'];
            }

            /** @var array{low: int, high: int} $position */
            $position = unpack('Vlow/Vhigh', $ogg, $at + 6);
            $granule = $position['high'] << 32 | $position['low'];
            $at = $data + $body;
        }

        if ($granule === null) {
            return null;
        }
        $samples = $granule - $skip;

        return $samples > 0 ? $samples / self::OPUS_GRANULE_RATE : null;
    }

    private static function writePrivate(string $path, #[\SensitiveParameter] string $bytes): bool
    {
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            return false;
        }
        chmod($path, 0600);
        $written = fwrite($handle, $bytes);
        fclose($handle);

        return $written === strlen($bytes);
    }

    private static function scratchFile(string $extension): string
    {
        return sys_get_temp_dir().'/gms-audio-'.bin2hex(random_bytes(16)).'.'.$extension;
    }
}
