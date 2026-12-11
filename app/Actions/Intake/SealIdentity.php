<?php

namespace App\Actions\Intake;

use App\Domain\Intake\ConfidentialIdentity;
use App\Support\Crypto\VaultCipher;

/**
 * Seals a confidential filer before anything leaves this process (#74):
 * the name, and the represented person for a representative, under
 * vault-kek; the contact, if any, under contact-kek. The result is the
 * p_vault argument of citizen.register_case and
 * intake.register_assisted_case.
 */
final class SealIdentity
{
    public function __construct(private readonly VaultCipher $vault) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(ConfidentialIdentity $identity): array
    {
        $entry = $this->vault->seal(
            ['name_enc' => $identity->name, 'represented_person_enc' => $identity->representedPerson],
            VaultCipher::VAULT_KEK,
            'identity.vault_entries',
        );

        $vault = array_filter($entry['fields'], fn (?string $v): bool => $v !== null) + ['wrapped_dek' => $entry['wrapped_dek']];

        if ($identity->contactChannel !== null && $identity->contact !== null) {
            $contact = $this->vault->seal(['contact_enc' => $identity->contact], VaultCipher::CONTACT_KEK, 'identity.vault_contacts');
            $vault['contact'] = [
                'channel' => $identity->contactChannel,
                'contact_enc' => $contact['fields']['contact_enc'],
                'wrapped_dek' => $contact['wrapped_dek'],
            ];
        }

        return $vault;
    }
}
