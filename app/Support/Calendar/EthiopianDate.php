<?php

/*
 * Ported from obssa/harari-pp-portal@6af9413b6fc4ceeb35a81f5b16f3ee4ffe316f53:app/Services/Calendar/EthiopianDate.php.
 * Changes: namespace App\Support\Calendar; month names use the key of
 * i18n.md §6.1 (common.month.ec.N) (port-list.md part 1).
 */

namespace App\Support\Calendar;

/**
 * A day in the Ethiopian calendar (13 months; Pagume has 5 or 6 days).
 */
final readonly class EthiopianDate
{
    public function __construct(
        public int $year,
        public int $month,
        public int $day,
    ) {}

    public function monthName(?string $locale = null): string
    {
        return __("common.month.ec.{$this->month}", [], $locale);
    }

    /**
     * @return array{year: int, month: int, day: int}
     */
    public function toArray(): array
    {
        return ['year' => $this->year, 'month' => $this->month, 'day' => $this->day];
    }
}
