# Translating the site with the translator kit

How a human translator brings a language (Harari `har`, Afaan Oromoo `om` or Amharic `am`) into the GMS. Machines do not write this text: every string comes from a person, and a second person approves it (i18n.md §4).

## Who can do it
A staff member with the **translator** or **language reviewer** role for that language, given on the admin console's role requests page (D11). A translator saves drafts. A language reviewer saves drafts and approves the drafts of **others**, never their own.

## Steps
1. Sign in to the admin console and open **Translations** (D14).
2. Press **Download translator kit**, choose the language and the file type (Excel is the easiest), and save the file.
3. Fill in the language's column (`har`, `om` or `am`) only. The other columns help:
   - `key`: the string's name in the system. **Never change it.**
   - `en`: the English to translate.
   - `reference_am`: the Amharic, as a reference for Harari.
   - `state`: `new` (not translated), `translated` (released with the system), `needs-review-translation` (a draft or the English changed), `final` (approved).
   - `note`: plural forms, glossary terms to use, and whether the English changed.
4. Keep every placeholder exactly as in the English: a word after a colon, such as `:date`, `:name` or `:count`. The system puts a value there.
5. Leave a row empty if you have not translated it yet; empty rows are skipped.
6. Back on **Translations**, press **Import translator kit**, choose the language and the file.
7. The system reports how many strings were saved as drafts, how many were unchanged, and which were not saved and why (placeholders differ, not in the language's script, a plural form empty).
8. A **different** language reviewer filters the page by **Draft** and approves each string. Citizens see a string only once it is approved.
9. A developer then runs `php artisan gms:translations:export har` and commits the updated `lang/har.json` in a pull request, so the approved text ships with the next release.

## Files
- Excel and CSV open in Excel, LibreOffice Calc or Google Sheets. Save CSV as **UTF-8**, or the Ethiopic letters are lost and the import is refused.
- XLIFF suits computer-assisted translation tools; JSON suits developers.
- The kit downloaded from the console is built for that request and not kept on the server. From the command line: `php artisan gms:translations:kit har --format=csv`.

## The first Harari delivery (2026-12-25)
The first Harari texts did not come through the console. They came as a PDF table, Amharic beside Harari, and went straight into `lang/har.json` in a pull request (issue #1153), so their state in the next kit is `translated`. [The record](../13-ux-design/translations/har-import-2026-12-25.md) lists what was corrected, what was left out and the questions for the translator; the CSV beside it has every text as delivered and as stored. A language reviewer still has to read these texts (step 8), and the keys with no Harari yet are in the next kit as `new` (Q305).
