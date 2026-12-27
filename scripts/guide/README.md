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
- **No administrator pictures.** There is no demo administrator, on purpose (ADR-0048), so the administrator chapter has steps without pictures.
