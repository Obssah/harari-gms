<?php

namespace App\Domain\Intake;

/**
 * The anonymous filer's receipt (ADR-0017; threat-model.md §6.1 control 1).
 *
 * 16 Crockford base32 characters from a CSPRNG (80 bits), plus a check
 * character: the 80-bit value mod 37, written in Crockford's check alphabet.
 * Because 37 is a prime larger than 32, every single wrong character and
 * every swap of two neighbouring characters changes the check, so typos are
 * caught on the device, before any lookup.
 *
 * Input is forgiving, as Crockford intends: case, spaces and dashes are
 * ignored, O reads as 0, and I and L read as 1.
 */
final readonly class ReceiptCode
{
    public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** Crockford's check alphabet: the 32 symbols, then * ~ $ = U. */
    public const CHECK_ALPHABET = self::ALPHABET.'*~$=U';

    public const LENGTH = 16;

    private function __construct(private string $body) {}

    public static function generate(): self
    {
        $body = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $body .= self::ALPHABET[random_int(0, 31)];
        }

        return new self($body);
    }

    /**
     * The receipt the citizen typed, or null when it is not 16 characters
     * and a check character, or the check does not match.
     */
    public static function fromInput(string $input): ?self
    {
        $clean = strtr(strtoupper((string) preg_replace('/[\s\-]+/u', '', $input)), ['O' => '0', 'I' => '1', 'L' => '1']);

        if (strlen($clean) !== self::LENGTH + 1) {
            return null;
        }

        $body = substr($clean, 0, self::LENGTH);
        if (strspn($body, self::ALPHABET) !== self::LENGTH || self::check($body) !== $clean[self::LENGTH]) {
            return null;
        }

        return new self($body);
    }

    public static function check(string $body): string
    {
        $mod = 0;
        foreach (str_split($body) as $char) {
            $mod = ($mod * 32 + (int) strpos(self::ALPHABET, $char)) % 37;
        }

        return self::CHECK_ALPHABET[$mod];
    }

    /** The form that is hashed for lookup: 16 characters and the check. */
    public function normalised(): string
    {
        return $this->body.self::check($this->body);
    }

    /** As shown on screen A15: four groups of four, then the check character. */
    public function display(): string
    {
        return implode('-', str_split($this->body, 4)).'-'.self::check($this->body);
    }
}
