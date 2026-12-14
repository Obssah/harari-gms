<?php

namespace App\Domain\Intake;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * What a citizen files (domain-model.md §3.1; data-model.md §3.1). It lives
 * only in memory and on the way to citizen.register_case (data-model.md §2:
 * the Submission is never stored as such).
 *
 * Anonymous filing only, for now (#66). A clerk at a desk (C14; #230) files
 * the same form with $atDesk, on the assisted or paper channel only.
 * $party names whom the grievance is about (A09; ADR-0035).
 */
final readonly class Submission
{
    public const CHANNELS = ['web', 'app', 'sms', 'telegram'];

    public const DESK_CHANNELS = ['assisted', 'paper'];

    public const LOCALES = ['har', 'om', 'am', 'en'];

    public const TEXT_LANGUAGES = ['har', 'om', 'am', 'en', 'und'];

    public const DESCRIPTION_MAX = 20000;

    /**
     * @param  array<string, scalar|list<scalar>|null>  $answers  question key => answer
     */
    public function __construct(
        public string $channel,
        public string $locale,
        public string $description,
        public string $descriptionLanguage,
        public ?string $categoryId = null,
        public ?string $questionnaireVersionId = null,
        public ?DateTimeInterface $incidentDate = null,
        public ?string $woredaId = null,
        public ?string $kebeleId = null,
        public bool $isUrgent = false,
        public array $answers = [],
        public bool $atDesk = false,
        public ?FilingParty $party = null,
    ) {
        if (! in_array($channel, $atDesk ? self::DESK_CHANNELS : self::CHANNELS, true)) {
            throw new InvalidArgumentException($atDesk ? "Unknown desk channel {$channel}." : "Unknown citizen channel {$channel}.");
        }
        if (! in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException("Unknown locale {$locale}.");
        }
        if (! in_array($descriptionLanguage, self::TEXT_LANGUAGES, true)) {
            throw new InvalidArgumentException("Unknown text language {$descriptionLanguage}.");
        }
        $length = mb_strlen(trim($description));
        if ($length === 0 || $length > self::DESCRIPTION_MAX) {
            throw new InvalidArgumentException('The description must be 1 to '.self::DESCRIPTION_MAX.' characters.');
        }
        foreach (array_keys($answers) as $key) {
            if (preg_match('/^[a-z][a-z0-9_.]*$/', $key) !== 1) {
                throw new InvalidArgumentException("Bad question key {$key}.");
            }
        }
    }

    /**
     * The JSON object citizen.register_case and intake.register_assisted_case read.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $answers = [];
        foreach ($this->answers as $key => $value) {
            $answers[] = ['key' => $key, 'value' => $value];
        }

        return array_filter([
            'identity_mode' => 'anonymous',
            'channel' => $this->channel,
            'locale' => $this->locale,
            'description' => $this->description,
            'description_language' => $this->descriptionLanguage,
            'category_id' => $this->categoryId,
            'questionnaire_version_id' => $this->questionnaireVersionId,
            'incident_date' => $this->incidentDate?->format('Y-m-d'),
            'woreda_id' => $this->woredaId,
            'kebele_id' => $this->kebeleId,
            'is_urgent' => $this->isUrgent,
            'answers' => $answers,
            'party' => $this->party?->toPayload(),
        ], fn (mixed $v): bool => $v !== null);
    }
}
