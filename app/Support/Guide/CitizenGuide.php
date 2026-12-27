<?php

namespace App\Support\Guide;

use App\Support\Locale\Locales;

/**
 * The citizen guide (issue #1249): how to file a grievance, follow it,
 * answer the office, and appeal, step by step, on the citizen site.
 *
 * Every text is a key of lang/*.json under "guide." (i18n.md §2): English
 * and Amharic are written, Harari and Afaan Oromoo stay empty until a human
 * translator gives them, and fall back as every other text does. A step
 * names a button through a placeholder filled with the button's own key
 * (GuideText), so the guide always quotes the words the reader sees, in
 * the reader's language, and in bold.
 *
 * The pictures are in public/img/guide/citizen/<language>, at a phone's
 * size, taken from staging (scripts/guide/README.md). A language with no
 * pictures of its own uses those of the first language of its fallback
 * chain that has them, as its texts do.
 *
 * @phpstan-type Line array{text: string, values: array<string, string>, shot: ?string}
 * @phpstan-type Section array{key: string, steps: list<Line>, notes: list<Line>, go: list<array{route: string, label: string}>, stages: bool}
 */
final class CitizenGuide
{
    /** Where the pictures are, under public/. */
    public const SHOTS = 'img/guide/citizen';

    /** The languages the pictures are taken in. */
    public const PICTURE_LOCALES = ['en', 'am', 'har'];

    /** The page's own texts, and the links to the guide from the rest of the site. */
    public const PAGE_KEYS = ['guide.title', 'guide.eyebrow', 'guide.lead', 'guide.contents', 'guide.pictures', 'guide.note', 'guide.top', 'guide.nav', 'guide.home_link', 'guide.hand', 'guide.hand_link'];

    /** The public stages, in order, as the tracking page names them (track.stage.*). */
    public const STAGES = ['received', 'initial_review', 'being_looked_into', 'decision_made', 'appeal', 'closed'];

    /**
     * Every section, in order.
     *
     * @return list<Section>
     */
    public static function sections(): array
    {
        return [
            self::section('start', [
                self::line('guide.start.1', [], 'home'),
                self::line('guide.start.2'),
                self::line('guide.start.3'),
                self::line('guide.start.4', ['emergency' => 'site.emergency_link']),
            ]),
            self::section('file', [
                self::line('guide.file.1', ['file' => 'home.file']),
                self::line('guide.file.2', ['place' => 'file.title', 'office' => 'file.choice.office'], 'file_place'),
                self::line('guide.file.3', ['online' => 'file.ways.online']),
                self::line('guide.file.4', ['anonymous' => 'filing.how.mode.anonymous', 'confidential' => 'filing.how.mode.confidential', 'identified' => 'filing.how.mode.identified'], 'filing_how'),
                self::line('guide.file.5', [], 'filing_what'),
                self::line('guide.file.6', ['none' => 'filing.kind.none'], 'filing_kind'),
                self::line('guide.file.7', [], 'filing_where'),
                self::line('guide.file.8', ['review' => 'filing.review.title', 'send' => 'filing.review.send'], 'filing_review'),
            ], notes: [self::line('guide.file.note')], go: [['citizen.file', 'home.file']]),
            self::section('receipt', [
                self::line('guide.receipt.1', ['code' => 'filing.receipt.code'], 'receipt'),
                self::line('guide.receipt.2', ['pdf' => 'filing.receipt.pdf']),
                self::line('guide.receipt.3', ['copy' => 'filing.copy.title']),
                self::line('guide.receipt.4', ['done' => 'filing.receipt.done']),
            ], notes: [self::line('guide.receipt.note')]),
            self::section('track', [
                self::line('guide.track.1', ['track' => 'home.track']),
                self::line('guide.track.2', ['receipt' => 'track.receipt', 'pin' => 'track.pin', 'open' => 'track.open'], 'track'),
                self::line('guide.track.3', [], 'tracked_case'),
                self::line('guide.track.4', ['leave' => 'track.leave']),
            ], notes: [self::line('guide.track.note')], go: [['citizen.track', 'home.track']]),
            self::section('stages', [], notes: [self::line('guide.stages.note')], stages: true),
            self::section('reply', [
                self::line('guide.reply.1', ['answer' => 'track.question.send']),
                self::line('guide.reply.2', ['write' => 'track.message.label', 'send' => 'track.message.send'], 'messages'),
                self::line('guide.reply.3', ['files' => 'track.files.title', 'add' => 'track.files.send']),
                self::line('guide.reply.4', ['notices' => 'track.notices.title']),
            ], notes: [self::line('guide.reply.note')]),
            self::section('decision', [
                self::line('guide.decision.1', ['letters' => 'track.letters.title', 'download' => 'track.letters.download'], 'decision'),
                self::line('guide.decision.2', ['rate' => 'track.rate.send']),
                self::line('guide.decision.3', ['appeal' => 'track.appeal.title', 'send' => 'track.appeal.send']),
                self::line('guide.decision.4'),
            ], notes: [self::line('guide.decision.note')]),
            self::section('account', [
                self::line('guide.account.1'),
                self::line('guide.account.2', ['create' => 'site.create_account', 'submit' => 'account.create.submit'], 'account_create'),
                self::line('guide.account.3', ['sign_in' => 'site.sign_in'], 'sign_in'),
                self::line('guide.account.4', ['mine' => 'account.cases.title']),
                self::line('guide.account.5', ['forgot' => 'account.forgot.link']),
                self::line('guide.account.6', ['sign_out' => 'account.sign_out']),
            ], go: [['citizen.account.create', 'site.create_account'], ['citizen.sign-in', 'site.sign_in']]),
            self::section('safe', [
                self::line('guide.safe.1'),
                self::line('guide.safe.2'),
                self::line('guide.safe.3', ['checkins' => 'track.checkins.choose', 'where' => 'track.checkins.title']),
                self::line('guide.safe.4', ['withdraw' => 'track.withdraw.title']),
                self::line('guide.safe.5', ['rights' => 'track.rights.title']),
                self::line('guide.safe.6', ['identity' => 'track.identity.title']),
            ]),
            self::section('help', [
                self::line('guide.help.1', ['walk_in' => 'walk_in.title']),
                self::line('guide.help.2', ['numbers' => 'emergency.title']),
                self::line('guide.help.3', ['where_else' => 'referrals.title']),
                self::line('guide.help.4', ['rights' => 'rights.title']),
            ], go: [['citizen.walk-in', 'walk_in.title'], ['citizen.emergency', 'emergency.title'], ['citizen.referrals', 'referrals.title']]),
        ];
    }

    /**
     * The placeholder values of a line, each translated: the words on the
     * button it names.
     *
     * @param  array<string, string>  $values  placeholder => translation key
     * @return array<string, string>
     */
    public static function values(array $values): array
    {
        return array_map(fn (string $key): string => (string) __($key), $values);
    }

    /** The language whose pictures $locale shows: its own, else the first of its fallback chain that has pictures. */
    public static function pictureLocale(string $locale): string
    {
        foreach (Locales::fallbackChain($locale) as $candidate) {
            if (in_array($candidate, self::PICTURE_LOCALES, true)) {
                return $candidate;
            }
        }

        return 'en';
    }

    /**
     * A picture's address and size, in the language the page is in.
     *
     * @return array{url: string, width: int, height: int}
     */
    public static function shot(string $name, string $locale): array
    {
        $path = self::SHOTS.'/'.self::pictureLocale($locale).'/'.$name.'.webp';
        $size = is_file(public_path($path)) ? getimagesize(public_path($path)) : false;

        return [
            'url' => asset($path),
            'width' => $size === false ? 390 : (int) round($size[0] / 2),
            'height' => $size === false ? 700 : (int) round($size[1] / 2),
        ];
    }

    /**
     * Every picture the guide names.
     *
     * @return list<string>
     */
    public static function shots(): array
    {
        $names = [];
        foreach (self::sections() as $section) {
            foreach ([...$section['steps'], ...$section['notes']] as $line) {
                if ($line['shot'] !== null) {
                    $names[] = $line['shot'];
                }
            }
        }

        return $names;
    }

    /**
     * Every "guide." key the guide uses: titles, leads, lines and the
     * pictures' alt texts.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        $keys = self::PAGE_KEYS;
        foreach (self::sections() as $section) {
            $keys[] = 'guide.'.$section['key'].'.title';
            $keys[] = 'guide.'.$section['key'].'.lead';
            foreach ([...$section['steps'], ...$section['notes']] as $line) {
                $keys[] = $line['text'];
            }
            if ($section['stages']) {
                foreach (self::STAGES as $stage) {
                    $keys[] = 'guide.stages.'.$stage;
                }
            }
        }
        foreach (self::shots() as $shot) {
            $keys[] = 'guide.shot.'.$shot;
        }

        return $keys;
    }

    /**
     * @param  list<Line>  $steps
     * @param  list<Line>  $notes
     * @param  list<array{0: string, 1: string}>  $go  route name and the key of its label
     * @return Section
     */
    private static function section(string $key, array $steps, array $notes = [], array $go = [], bool $stages = false): array
    {
        return [
            'key' => $key,
            'steps' => $steps,
            'notes' => $notes,
            'go' => array_map(fn (array $link): array => ['route' => $link[0], 'label' => $link[1]], $go),
            'stages' => $stages,
        ];
    }

    /**
     * @param  array<string, string>  $values  placeholder => translation key of the button it names
     * @return Line
     */
    private static function line(string $text, array $values = [], ?string $shot = null): array
    {
        return ['text' => $text, 'values' => $values, 'shot' => $shot];
    }
}
