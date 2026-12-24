<?php

namespace App\Support;

/**
 * The photographs of Harar on the citizen site (ADR-0045; issue #1131).
 *
 * Every one is a freely licensed file from Wikimedia Commons with a named
 * author, cropped and re-encoded by tools/photos/prepare.py and served
 * from this site: nothing is fetched from elsewhere. The licence asks for
 * the author, the licence and the changes to be named, so this list feeds
 * the credit lines beside the pictures and the public "Photo credits"
 * page; docs/13-ux-design/photo-credits.md holds the same list.
 */
final class Photos
{
    /**
     * [name => author, licence, the licence's address, the file's page on
     * Wikimedia Commons, the widths made, and width and height of the largest].
     *
     * @var array<string, array{author: string, licence: string, licence_url: string, source: string, widths: list<int>, width: int, height: int}>
     */
    public const ALL = [
        'wall' => [
            'author' => 'Sailko',
            'licence' => 'CC BY 3.0',
            'licence_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'source' => 'https://commons.wikimedia.org/wiki/File:Harar,_mura_presso_la_porta_di_buda_06.jpg',
            'widths' => [800, 1440],
            'width' => 1440,
            'height' => 826,
        ],
        'gate' => [
            'author' => 'Sailko',
            'licence' => 'CC BY 3.0',
            'licence_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'source' => 'https://commons.wikimedia.org/wiki/File:Harar,_porta_shoa,_01.jpg',
            'widths' => [800],
            'width' => 800,
            'height' => 469,
        ],
        'house' => [
            'author' => 'Sailko',
            'licence' => 'CC BY 3.0',
            'licence_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'source' => 'https://commons.wikimedia.org/wiki/File:Harar,_casa_tradizionale_(anisa)_02.jpg',
            'widths' => [640],
            'width' => 640,
            'height' => 449,
        ],
        'wall-road' => [
            'author' => 'Sailko',
            'licence' => 'CC BY 3.0',
            'licence_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'source' => 'https://commons.wikimedia.org/wiki/File:Harar,_mura_presso_la_porta_sugudaat_01.jpg',
            'widths' => [640],
            'width' => 640,
            'height' => 500,
        ],
        // The top of the same gate, upright, beside the account forms and the staff sign-in (issue #1137).
        'gate-tall' => [
            'author' => 'Sailko',
            'licence' => 'CC BY 3.0',
            'licence_url' => 'https://creativecommons.org/licenses/by/3.0/',
            'source' => 'https://commons.wikimedia.org/wiki/File:Harar,_porta_shoa,_01.jpg',
            'widths' => [720],
            'width' => 720,
            'height' => 877,
        ],
    ];

    /** The address of one file of a photograph, with its version: 'webp' or 'jpg'. */
    public static function url(string $name, int $width, string $type): string
    {
        return Assets::url('img/harar/'.$name.'-'.$width.'.'.$type);
    }

    /** The srcset of a photograph in one format: each width made, smallest first. */
    public static function srcset(string $name, string $type): string
    {
        return implode(', ', array_map(
            fn (int $width): string => self::url($name, $width, $type).' '.$width.'w',
            self::ALL[$name]['widths'],
        ));
    }

    /** The language-file key of what a photograph shows: its description for a screen reader and its title on the credits page. */
    public static function key(string $name): string
    {
        return 'photo.'.str_replace('-', '_', $name);
    }

    /** "Sailko, CC BY 3.0": the authors and licences of the photographs named, each pair once. */
    public static function credit(string ...$names): string
    {
        $pairs = array_map(fn (string $name): string => self::ALL[$name]['author'].', '.self::ALL[$name]['licence'], $names);

        return implode(' · ', array_values(array_unique($pairs)));
    }
}
