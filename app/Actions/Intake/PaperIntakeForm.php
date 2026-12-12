<?php

namespace App\Actions\Intake;

use App\Actions\Directory\CitizenDirectory;
use App\Support\Letters\LetterPdf;
use Dompdf\Dompdf;
use InvalidArgumentException;

/**
 * The printable paper intake form (E05; FM-004; issue #340; Q130): the
 * shutdown fallback, and the paper side of assisted filing (C14; Q83). A
 * clerk enters it later and adds its scan as a paper_scan (Q75).
 *
 * Each field carries the key of POST /api/v1/cases, printed small beside
 * it, so data entry maps one to one. The category tree and the woredas are
 * the active ones the citizen site offers, in the form's language. There is
 * no PIN on paper: the citizen chooses it at the desk. Every fixed text
 * goes through __() in the form's language, so an untranslated Harari text
 * falls back as the citizen site does.
 *
 * dompdf draws it on portrait A4 with the letters' options (ADR-0026): the
 * bundled Noto fonts only, no remote file, no PHP and no JavaScript.
 */
final class PaperIntakeForm
{
    /** The fixed texts, by the name the view uses. */
    private const TEXTS = [
        'title', 'free', 'how', 'keys_note', 'identity', 'anonymous_title', 'anonymous', 'confidential_title',
        'confidential', 'name', 'represented', 'contact_channel', 'sms', 'email', 'contact', 'category', 'when',
        'date', 'where', 'kebele', 'urgent', 'what', 'language', 'papers', 'privacy', 'office_use', 'office',
        'received_by', 'received_on', 'reference',
    ];

    /** The field keys of POST /api/v1/cases, by the name the view uses. */
    public const KEYS = [
        'identity' => 'confidential',
        'name' => 'confidential.name',
        'represented' => 'confidential.represented_person',
        'contact_channel' => 'confidential.contact_channel',
        'contact' => 'confidential.contact',
        'category' => 'category_id',
        'date' => 'incident_date',
        'where' => 'woreda_id',
        'kebele' => 'kebele_id',
        'urgent' => 'is_urgent',
        'what' => 'description',
        'language' => 'description_language',
    ];

    /** The languages a description may be written in on paper, in the order printed. */
    public const LANGUAGES = ['har', 'om', 'am', 'en'];

    /** Ruled lines for the description. */
    public const LINES = 14;

    public function __construct(private readonly CitizenDirectory $directory) {}

    /**
     * @return array{locale: string, system: string, texts: array<string, string>, keys: array<string, string>, categories: list<array{name: string, lang: string, depth: int}>, woredas: list<array{name: string, lang: string}>, languages: list<array{code: string, name: string}>, lines: int}
     */
    public function layout(string $locale): array
    {
        $texts = [];
        foreach (self::TEXTS as $name) {
            $texts[$name] = self::text('paper_form.'.$name, $locale);
        }

        $categories = [];
        foreach ($this->directory->categories($locale) as $row) {
            $categories[] = ['name' => $row->name, 'lang' => $row->name_lang, 'depth' => $row->depth];
        }

        $woredas = [];
        foreach ($this->directory->geography($locale) as $row) {
            $woredas[$row->woreda_id] ??= ['name' => $row->woreda_name, 'lang' => $row->woreda_name_lang];
        }

        $languages = [];
        foreach (self::LANGUAGES as $code) {
            $languages[] = ['code' => $code, 'name' => (string) config("gms.locale_names.{$code}")];
        }

        return [
            'locale' => $locale,
            'system' => self::text('brand.system', $locale),
            'texts' => $texts,
            'keys' => self::KEYS,
            'categories' => $categories,
            'woredas' => array_values($woredas),
            'languages' => $languages,
            'lines' => self::LINES,
        ];
    }

    /**
     * @param  array{locale: string, system: string, texts: array<string, string>, keys: array<string, string>, categories: list<array{name: string, lang: string, depth: int}>, woredas: list<array{name: string, lang: string}>, languages: list<array{code: string, name: string}>, lines: int}  $layout
     */
    public function html(array $layout): string
    {
        return view('intake.paper-form', ['layout' => $layout, 'fonts' => resource_path('fonts')])->render();
    }

    /** The form as a PDF, in $locale. */
    public function pdf(string $locale): string
    {
        $pdf = new Dompdf(LetterPdf::options());
        $pdf->loadHtml($this->html($this->layout($locale)), 'UTF-8');
        $pdf->setPaper('a4', 'portrait');
        $pdf->render();

        return (string) $pdf->output();
    }

    private static function text(string $key, string $locale): string
    {
        $text = __($key, [], $locale);
        if (! is_string($text)) {
            throw new InvalidArgumentException("The form text {$key} is not a single text.");
        }

        return $text;
    }
}
