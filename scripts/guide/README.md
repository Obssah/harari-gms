# The user guides' pictures

The staff user guide (issue #1248) and the citizen guide (issue #1249) show pictures of the real screens. They are taken from staging with `shots.cjs`, and turned into WebP with `webp.py`.

## When to retake them

Retake a picture when its screen changes: a button is renamed or moved, or a page gets a new part. `tests/Feature/Guide/StaffGuideContentTest.php` fails when the guide names a picture that is missing, or a picture is shipped that no step names.

## How

You need Node 20 or later with Playwright, and Python 3 with Pillow (built with WebP).

```sh
npm install --prefix /some/dir playwright && npx --prefix /some/dir playwright install chromium
export NODE_PATH=/some/dir/node_modules

# Staff: every picture, or only those named
node scripts/guide/shots.cjs staff /tmp/guide-staff
node scripts/guide/shots.cjs staff /tmp/guide-staff approval search
python scripts/guide/webp.py /tmp/guide-staff public/img/guide/staff
```

## Rules

- **Staging only, synthetic data only.** The staff pictures use the demo sign-in buttons (ADR-0048) and the TEST cases. No real person's name, e-mail address or IP address may appear in a picture. Look at every picture before you commit it.
- **Nothing is changed by the script.** It opens dialogs and closes them unsent. A picture that needs a case in a given state (such as a proposal waiting for approval) needs that state set up first, by a demo role, through the console.
- **What the real system never shows is hidden**: the demo banner, the staging banner, and the demo session's current-code hint under a code field.
- **The thing to press is outlined** in orange.
- **No administrator on staging.** There is no demo administrator, on purpose (ADR-0048), and a real administrator's account is never used for pictures. The administrator chapter's pictures come from a local copy (below).

## The citizen pictures

The citizen guide's pictures are phone screens in English, Amharic and Harari (`App\Support\Guide\CitizenGuide::PICTURE_LOCALES`). `tests/Feature/Guide/CitizenGuideContentTest.php` fails when one is missing in a language, or a picture is shipped that no step names.

```sh
# Two TEST cases: one being looked into, one with a decision not yet rated.
export CASE_RECEIPT=… CASE_PIN=… DECIDED_RECEIPT=… DECIDED_PIN=…
# Every walk; SEND=1 files one TEST grievance, needed for the receipt picture.
SEND=1 node scripts/guide/shots.cjs citizen /tmp/guide-citizen
# Or only some walks: filing, receipt (after filing), track, decision, account
node scripts/guide/shots.cjs citizen /tmp/guide-citizen track decision
for l in en am har; do python scripts/guide/webp.py /tmp/guide-citizen/$l public/img/guide/citizen/$l 600; done
```

- **What it sends:** the filing walk stops before "Send the grievance". Only with `SEND=1` does it send one anonymous TEST grievance (text starting "TEST:"), so the receipt page can be photographed in each language within its 30 minutes. The PIN it types is made up for that run and not kept. Nothing else is sent: the TEST cases are opened, read and left.
- **What is blanked:** receipt codes, notice tags, letter check codes and the PINs given, in the page itself before each picture; the test banner is hidden. Keep the receipt codes and PINs out of your shell history and out of any file you commit.

## The administrator pictures

The administrator chapter's pictures (issue #1258) are taken from a throwaway copy of the staff console on your own computer, never from staging or a real account. Synthetic people only.

1. An empty PostgreSQL 18 database: run `database/sql/roles.sql`, give the login roles passwords, then `php artisan migrate` and `php artisan db:seed --class=DirectorySeeder` with the migrator's settings.
2. A `.env` with `APP_ENV=local`, `GMS_SITE=staff`, `GMS_DEMO_SIGN_IN=true`, the staff role's database settings, file sessions and cache, and `GMS_STAFF_NETWORKS` covering your own address. For the invitation e-mail, `GMS_NOTICE_CHANNELS=email`, `GMS_EMAIL_GATEWAY=mail` and `MAIL_MAILER=sendmail` with `MAIL_SENDMAIL_PATH` writing to a local file (the log mailer hides the link on purpose).
3. As a new installation does: `gms:first-admin` (synthetic name, an `example.invalid` address), `gms:demo-staff --yes`, then `php artisan serve`.
4. Sign in as the first administrator and set up an authenticator; on **Account requests**, ask for a second synthetic administrator; run `gms:second-admin --yes`, then `gms:staff-invitations-send` as the sender; open the link from the local mail file, choose a password and set up an authenticator.
5. As the first administrator, ask for one more account and one sign-in reset, and leave them waiting: the pictures show them.
6. Run `php artisan health:check` once with the scheduler's settings, so System health has results.

```sh
export ADMIN1_EMAIL=… ADMIN1_PASSWORD=… ADMIN1_SECRET=… ADMIN2_EMAIL=… ADMIN2_PASSWORD=… ADMIN2_SECRET=…
GUIDE_ADMIN_URL=http://localhost:8081 node scripts/guide/shots.cjs admin /tmp/guide-admin
python scripts/guide/webp.py /tmp/guide-admin public/img/guide/staff
```

The secrets are the base32 authenticator secrets the set-up dialog shows. Delete the copy, its database and its mail file afterwards.
