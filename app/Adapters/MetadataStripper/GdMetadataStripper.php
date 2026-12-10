<?php

namespace App\Adapters\MetadataStripper;

use App\Domain\Evidence\SafeCopy;
use App\Ports\MetadataStripper;

/**
 * Re-encodes JPEG, PNG and WebP images with GD, which writes pixels only:
 * no EXIF, GPS, XMP, IPTC, comments or text chunks survive. The pixel
 * count is checked before decoding, so a small file cannot expand into a
 * huge image (a decompression bomb).
 *
 * ADR-0011 names libvips for production, which also applies the EXIF
 * orientation before stripping it. GD does not, so a photo taken sideways
 * shows sideways in the safe copy; the original is still there. A libvips
 * adapter can replace this one behind the same port.
 */
final class GdMetadataStripper implements MetadataStripper
{
    public const MAX_PIXELS = 50_000_000;

    public function safeCopy(#[\SensitiveParameter] string $bytes, string $mimeType): ?SafeCopy
    {
        if (! in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true) || ! extension_loaded('gd')) {
            return null;
        }

        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            return null;
        }

        try {
            ob_start();
            $written = match ($mimeType) {
                'image/jpeg' => imagejpeg($image, null, 90),
                'image/png' => imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, 90),
            };
            $copy = (string) ob_get_clean();
        } finally {
            imagedestroy($image);
        }

        return $written && $copy !== '' ? new SafeCopy($copy, $mimeType) : null;
    }
}
