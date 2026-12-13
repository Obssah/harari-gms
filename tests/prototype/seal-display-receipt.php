<?php

/*
 * Seals a receipt to a display's public key with the staff site's own code
 * (app/Support/Crypto/DisplaySeal.php), for desk-display-check.js (issue
 * #623). Arguments: the public key (base64 of the 65-byte point), the
 * display id, the receipt id and the receipt. Prints the sealed parts as
 * base64 JSON. Needs PHP with OpenSSL and Sodium; no Composer packages.
 */

require dirname(__DIR__, 2).'/app/Support/Crypto/DisplaySeal.php';

use App\Support\Crypto\DisplaySeal;

[, $publicKey, $displayId, $receiptId, $receipt] = $argv;
$sealed = (new DisplaySeal)->seal((string) base64_decode($publicKey, true), $displayId, $receiptId, $receipt);

echo json_encode(array_map(base64_encode(...), $sealed), JSON_THROW_ON_ERROR);
