<?php

namespace App\Support;

/**
 * The address of one of the site's own stylesheets or scripts, with a
 * version taken from the file's content (issue #1094).
 *
 * The files have no build step and keep their names, and a host or a
 * cache in front of it may keep a stylesheet for days. A deploy that
 * changed a file was then shown with the old one: new pages, old styles.
 * With the content's hash in the address, a changed file has a new
 * address, so every cache fetches it at once, and an unchanged file keeps
 * its address and stays cached across deploys.
 */
final class Assets
{
    /** @var array<string, string> */
    private static array $versions = [];

    /** The address of public/$path, ending in ?v= and the first 12 characters of its SHA-256 hash. */
    public static function url(string $path): string
    {
        if (! isset(self::$versions[$path])) {
            $file = public_path($path);
            $hash = is_file($file) ? hash_file('sha256', $file) : false;
            self::$versions[$path] = $hash === false ? '' : substr($hash, 0, 12);
        }

        return asset($path).(self::$versions[$path] === '' ? '' : '?v='.self::$versions[$path]);
    }
}
