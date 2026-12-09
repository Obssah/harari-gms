# Content style guide (plain language)

## Voice
- **Calm, respectful, protective.** The reader may be afraid of retaliation. Lead with safety ("You can stay anonymous").
- **Plain words, short sentences**: one idea per sentence, about 15 words or fewer, aimed at a grade-6 reading level. Avoid legal jargon. Where a legal term is needed, explain it ("Confidential — your name is sealed").
- **Second person, active voice:** "We send you a code", not "A code will be dispatched".
- **Say what happens next** on every confirmation screen.
- **Never blame:** errors say what to do ("Your text is safe. Please try again.").
- **Numbers in digits.** Dates follow the active calendar (Ethiopian by default).

## Rules that protect people
- Notifications (SMS, email, push, Telegram) **never** contain case details. The only allowed form is "Your case has an update" plus the case's **notice tag**: a random 4-character code shown with the receipt, not part of it (`docs/02-design/notifications.md` §1). The template linter in D08 enforces this. *Changed in Phase 1A: Gate D used the last 4 characters of the receipt, which would give away part of a secret in every SMS.*
- Never show the full receipt code once the citizen leaves the receipt screen. Mask it (`HR7K-••••-••••-D6WP`).
- Staff appear to citizens by **role**, not name, unless the client decides otherwise (Q18).
- Never say "rejected" without a reason and a next step (a referral or an appeal).

## Translation rules
- Every string is a **key** (`nav.file`), and keys never change once translated. Enums are stored as keys and shown as labels.
- Keep `{placeholders}` exactly as written.
- **Harari:** written only by the client's native translators, using the kit in `translations/` (JSON and XLIFF 1.2, with Amharic as reference). Until a key is translated it falls back to Amharic, then English. Turn on **Translation QA** in the prototype toolbar to see fallbacks highlighted.
- Afaan Oromoo uses Qubee. Write the glottal stop with an apostrophe (`ga'eera`) and double vowels for long sounds.
- Do not letter-space Ge'ez text.

## Key-term glossary (to be validated by client translators)

| Concept | English | አማርኛ (draft) | Afaan Oromoo (draft) | ሐረሪ |
|---|---|---|---|---|
| Grievance | grievance | ቅሬታ | komii | translator to supply |
| File / submit a grievance | File a grievance | ቅሬታ ያቅርቡ | Komii dhiyeessi | translator to supply |
| Track | Track my grievance | ቅሬታዬን ይከታተሉ | Komii koo hordofi | translator to supply |
| Receipt code | receipt code | የደረሰኝ ኮድ | koodii ragaa | translator to supply |
| PIN | PIN | ፒን | PIN | translator to supply |
| Anonymous | anonymous | ስም-አልባ | maqaa malee | translator to supply |
| Confidential | confidential | ሚስጥራዊ | iccitii | translator to supply |
| Identified (with my name) | with my name | በስሜ | maqaa kootiin | translator to supply |
| Official (public servant) | official | ኃላፊ | hojjetaa | translator to supply |
| Office | office | ተቋም / ጽሕፈት ቤት | waajjira | translator to supply |
| Woreda / Kebele | woreda / kebele | ወረዳ / ቀበሌ | aanaa / ganda | translator to supply |
| Investigation | investigation | ማጣራት | qorannoo | translator to supply |
| Resolution / decision | decision | ውሳኔ | murtii | translator to supply |
| Appeal | appeal | ይግባኝ | ol iyyannoo | translator to supply |
| Retaliation | retaliation | በቀል | haaloo ba'uu | translator to supply |
| Evidence | documents or photos | ሰነዶች ወይም ፎቶዎች | sanadoota ykn suuraa | translator to supply |
| Emergency | emergency | የአደጋ ጊዜ | yeroo balaa | translator to supply |
| Rights | your rights | መብቶችዎ | mirgoota kee | translator to supply |
| Privacy notice | privacy notice | የግላዊነት ማስታወቂያ | beeksisa dhuunfaa | translator to supply |
