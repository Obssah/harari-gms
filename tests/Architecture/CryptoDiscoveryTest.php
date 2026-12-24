<?php

/*
| The crypto discovery rule (threat model §7.2 "Discovery", §11 item 7;
| ASVS V11.1.3; issue #669). Every call to openssl_*, sodium_*, hash_hmac,
| hash_hkdf, random_bytes, random_int, password_hash or password_verify,
| and every use of the KeyManager port, is listed here by file. A call in
| any other file, or a new kind of call in a listed one, fails the test
| until it is reviewed and added. Plain digests (hash, hash_equals) are
| not listed: they hold no key and make no secret.
*/

const CDR_DIRS = ['app', 'bootstrap', 'config', 'database', 'routes'];

const CDR_PREFIXES = ['openssl_', 'sodium_'];

const CDR_FUNCTIONS = ['hash_hmac', 'hash_hkdf', 'random_bytes', 'random_int', 'password_hash', 'password_verify'];

/** The reviewed inventory: file => what it calls (KeyManager: it uses the port). */
const CDR_INVENTORY = [
    'app/Actions/Access/StaffAccountRequests.php' => ['random_bytes'],
    'app/Actions/Audit/AnchorAuditChain.php' => ['KeyManager'],
    'app/Actions/Audit/CheckAnchorExport.php' => ['KeyManager'],
    'app/Actions/Audit/VerifyAuditChain.php' => ['KeyManager'],
    // The blind indexes a citizen account is found by: its number and its email address (ADR-0046).
    'app/Actions/Citizen/AccountKeys.php' => ['KeyManager'],
    // Session tokens for citizen accounts: 32 random bytes.
    'app/Actions/Citizen/AccountSessions.php' => ['random_bytes'],
    // The random object key of a stored evidence file.
    'app/Actions/Citizen/AddEvidence.php' => ['random_bytes'],
    // The desk display's token, and a check that its public key is a valid P-256 key.
    'app/Actions/Citizen/CitizenDeskDisplay.php' => ['openssl_pkey_get_public', 'random_bytes'],
    'app/Actions/Citizen/FaydaSignIn.php' => ['KeyManager'],
    // The six-digit code sent to an account's email address, and its keyed hash (ADR-0046; issue #1127).
    'app/Actions/Citizen/MailCodes.php' => ['KeyManager', 'random_int'],
    // The six-digit phone code (TM-3.5).
    'app/Actions/Citizen/PhoneSignIn.php' => ['KeyManager', 'random_int'],
    // The proof-of-work salt and secret number (ADR-0014).
    'app/Actions/Citizen/ProofOfWork.php' => ['KeyManager', 'random_bytes', 'random_int'],
    'app/Actions/Citizen/ReceiptCopies.php' => ['KeyManager'],
    // The random object key of a safe copy, and of a staff upload.
    'app/Actions/Evidence/ScanEvidence.php' => ['random_bytes'],
    'app/Actions/Evidence/UploadEvidence.php' => ['random_bytes'],
    // A dummy PIN hash, so an unknown receipt takes as long as a known one (DEV-1 control 3).
    'app/Actions/Intake/OpenReceipt.php' => ['KeyManager', 'random_bytes'],
    'app/Actions/Intake/RegisterAssistedCase.php' => ['KeyManager'],
    'app/Actions/Intake/RegisterCase.php' => ['KeyManager'],
    // The six-digit PIN the system makes for a filing by text (ADR-0036 part c1; Q292).
    'app/Actions/Sms/FileBySms.php' => ['random_int'],
    // The keyed hash of an SMS message id in the 24-hour replay record (ADR-0036 part a).
    'app/Actions/Sms/ReceiveSms.php' => ['KeyManager'],
    'app/Support/Messaging/SmsStopList.php' => ['KeyManager'],
    // A citizen password's verifier: Argon2id by libsodium under a random salt, then keyed with blind-index (ADR-0046; threat model §14).
    'app/Support/Auth/PasswordVerifier.php' => ['KeyManager', 'random_bytes', 'sodium_crypto_pwhash', 'sodium_memzero'],
    // A unique file name for the exported kit, not a secret.
    'app/Actions/Translation/ExportTranslationKit.php' => ['random_bytes'],
    // A unique temporary file name, not a secret.
    'app/Adapters/EvidenceStore/FilesystemEvidenceStore.php' => ['random_bytes'],
    // The client key pair for Fayda's private_key_jwt (eSignet).
    'app/Adapters/Fayda/EsignetClient.php' => ['openssl_pkey_export', 'openssl_pkey_get_details', 'openssl_pkey_get_private', 'openssl_pkey_new'],
    // The development and test stand-in for OpenBao Transit (§7.1).
    'app/Adapters/KeyManager/LocalKeyManager.php' => [
        'KeyManager', 'hash_hkdf', 'hash_hmac', 'random_bytes',
        'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt', 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt',
        'sodium_crypto_sign_detached', 'sodium_crypto_sign_publickey', 'sodium_crypto_sign_secretkey',
        'sodium_crypto_sign_seed_keypair', 'sodium_crypto_sign_verify_detached',
    ],
    // A unique scratch file name for the Office safe copy, not a secret (TM-6.2).
    'app/Adapters/MetadataStripper/OfficeMetadataStripper.php' => ['random_bytes'],
    // Unique scratch file names for the PDF safe copy, not a secret (TM-6.2).
    'app/Adapters/MetadataStripper/QpdfMetadataStripper.php' => ['random_bytes'],
    // Unique scratch file names for the cleaned sound copy, not a secret (ADR-0038).
    'app/Adapters/MetadataStripper/FfmpegAudioStripper.php' => ['random_bytes'],
    // Tests and staging only: the fake SMS aggregator's signature over the webhook body (ADR-0036 part a).
    'app/Adapters/SmsGateway/FakeSmsGateway.php' => ['hash_hmac'],
    // Receipt codes: a CSPRNG with a check character (DEV-1 control 1).
    'app/Domain/Intake/ReceiptCode.php' => ['random_int'],
    // The key that lets a form be sent twice and take effect once (A14; Q270).
    'app/Http/Support/SentOnce.php' => ['random_bytes'],
    'app/Ports/KeyManager.php' => ['KeyManager'],
    'app/Providers/PortServiceProvider.php' => ['KeyManager'],
    // The desk display's one-time enrolment code.
    'app/Support/Crypto/DisplayCode.php' => ['random_bytes'],
    // ECDH P-256, HKDF-SHA256 and AES-256-GCM to a desk display (ADR-0030).
    'app/Support/Crypto/DisplaySeal.php' => [
        'hash_hkdf', 'openssl_encrypt', 'openssl_pkey_derive', 'openssl_pkey_get_details', 'openssl_pkey_get_public',
        'openssl_pkey_new', 'random_bytes', 'sodium_memzero',
    ],
    // Envelope encryption of P2 fields, evidence objects and the vault (§7.4).
    'app/Support/Crypto/FieldCipher.php' => ['KeyManager', 'openssl_decrypt', 'openssl_encrypt', 'random_bytes', 'sodium_memzero'],
    'app/Support/Crypto/ObjectCipher.php' => ['KeyManager', 'openssl_decrypt', 'openssl_encrypt', 'random_bytes', 'sodium_memzero'],
    'app/Support/Crypto/VaultCipher.php' => ['KeyManager', 'openssl_decrypt', 'openssl_encrypt', 'random_bytes', 'sodium_memzero'],
    // A unique temporary file name, not a secret.
    'app/Support/Reports/ReportDocx.php' => ['random_bytes'],
];

/**
 * What $source calls from the list, and whether it uses the KeyManager port, sorted.
 *
 * @return list<string>
 */
function cdrCalls(string $source): array
{
    $tokens = array_values(array_filter(PhpToken::tokenize($source), fn (PhpToken $token): bool => ! $token->isIgnorable()));
    $found = [];

    foreach ($tokens as $i => $token) {
        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && ($token->text === 'KeyManager' || str_ends_with($token->text, '\KeyManager'))) {
            $found['KeyManager'] = true;

            continue;
        }
        if (! $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || ($tokens[$i + 1]->text ?? '') !== '(') {
            continue;
        }
        $before = $tokens[$i - 1] ?? null;
        if ($before !== null && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])) {
            continue;
        }
        $name = strtolower(ltrim($token->text, '\\'));
        $prefixed = array_filter(CDR_PREFIXES, fn (string $prefix): bool => str_starts_with($name, $prefix)) !== [];
        if ($prefixed || in_array($name, CDR_FUNCTIONS, true)) {
            $found[$name] = true;
        }
    }

    $names = array_keys($found);
    sort($names);

    return $names;
}

/**
 * Every PHP file under CDR_DIRS with something from the list, and what.
 *
 * @return array<string, list<string>>
 */
function cdrInventory(): array
{
    $root = dirname(__DIR__, 2);
    $inventory = [];

    foreach (CDR_DIRS as $dir) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $calls = cdrCalls((string) file_get_contents($file->getPathname()));
            if ($calls !== []) {
                $inventory[substr($file->getPathname(), strlen($root) + 1)] = $calls;
            }
        }
    }

    ksort($inventory);

    return $inventory;
}

it('finds crypto calls and the KeyManager port only in the reviewed files (threat model §7.2; V11.1.3)', function () {
    $expected = CDR_INVENTORY;
    ksort($expected);

    expect(cdrInventory())->toBe($expected);
});

it('finds each kind of call where one is made, and ignores methods, declarations and plain digests, so the scan can fail', function () {
    $source = <<<'PHP'
        <?php
        use App\Ports\KeyManager;
        $a = openssl_encrypt('x', 'aes-256-gcm', 'k');
        $b = \random_bytes(16);
        $c = SODIUM_CRYPTO_BOX_KEYPAIR();
        $d = hash_hmac('sha256', 'x', 'k') . random_int(0, 9) . password_hash('x', PASSWORD_ARGON2ID) . password_verify('x', 'y');
        $e = hash_hkdf('sha256', 'k');
        $f = $object->random_bytes(4) . Helper::openssl_sign() . hash('sha256', 'x') . hash_equals('a', 'b');
        function random_int_like() {}
        PHP;

    expect(cdrCalls($source))->toBe([
        'KeyManager', 'hash_hkdf', 'hash_hmac', 'openssl_encrypt', 'password_hash', 'password_verify', 'random_bytes', 'random_int',
        'sodium_crypto_box_keypair',
    ])
        ->and(cdrCalls("<?php\nfunction f(\\App\\Ports\\KeyManager \$keys) {}"))->toBe(['KeyManager'])
        ->and(cdrCalls("<?php\n\$x = hash('sha256', 'y');"))->toBe([]);
});
