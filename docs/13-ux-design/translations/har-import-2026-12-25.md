# Harari texts: the first delivery (2026-12-25)

This is the record of how the first Harari texts came into `lang/har.json` (issue #1153). It says where the texts came from, how they were read, what was corrected, what was left out, and what a Harari reader still has to check. The full sheet, one line per text, is [har-import-2026-12-25.csv](har-import-2026-12-25.csv).

## 1. What came in

- **The delivery:** a PDF of 45 pages, handed over by obssa on 2026-12-25. It is one table with two columns, Amharic and Harari, and 906 rows. The Amharic column is the text of `lang/am.json`; the Harari column is a person's translation of it.
- **Who wrote the Harari:** a human translator. No Harari word in `lang/har.json` was written or changed by a machine (i18n.md §4.1 rule 1). The translator's name is not kept in the repository (Q03).
- **Not in the repository:** the PDF itself. Its text is in the CSV sheet, in the column "Harari as delivered".

## 2. How the PDF was read

1. The text was taken from the PDF's own text layer, cell by cell. Nobody retyped it and no text recognition (OCR) was used.
2. The PDF's main font ("Power Geez Unicode1") stores two rows of the Ethiopic alphabet one code too low: the ለ row (ለ … ሗ) and the ደ row (ደ … ዷ). So "ለ" comes out of the file as "ሇ" and "ደ" as "ዯ". These letters were moved back by one code, in that font only. Text in the other fonts (Arial, Ebrima) was left as it is.
3. **The proof that the reading is right:** after this step, 852 of the Amharic cells are the same, letter for letter, as a text in `lang/am.json`. The same correction was applied to the Harari column. Letters were also checked by eye on enlarged page pictures.
4. The table was read twice with two different methods (by table cell, and by character position). Both readings agree in all 906 rows.
5. The rows follow the text keys in alphabetical order. Each row was matched to its key through the Amharic cell: 850 rows match one key exactly, 2 more after joining a cell that ran over a row, 18 after joining a cell cut by a page end, and 8 by hand, where the Amharic cell has a typing slip but is clearly the key's text.

## 3. What went into `lang/har.json`

| | Keys |
|---|---|
| Keys in the language files | 1029 |
| **With a Harari text now** | **872** |
| Still empty (shown in Amharic, then English) | 157 |
| of these: not in the delivery, because the key is newer than the list the translator worked from | 144 |
| of these: in the delivery, but the Amharic has changed since | 6 |
| of these: in the delivery, but the text cannot be used as it stands (§5) | 7 |

41 of the Harari texts are the same as the Amharic, as the translator delivered them: month names, "ፖሊስ", "አምቡላንስ", "ኢሜይል", "ቀበሌ", "ወረዳ" and texts made only of placeholders. They are listed in §6, question 12.

## 4. What was corrected

Only typing was corrected: spaces, punctuation marks and damaged placeholders. **No Harari word was added, removed or changed**, with one exception that removes Amharic words left in a cell (`paper_form.category` below). Every change is in the CSV sheet beside its text.

### 4.1 The same correction in many texts

| Correction | Texts |
|---|---|
| Two colons “፡፡” typed for a full stop, written as “።” | 364 |
| A space before “።”, “፣”, “፤”, “፦”, “?” or “!” removed | 26 |
| “‹‹ ››” written as “« »” | 7 |
| A full stop typed twice made one | 3 |
| A space put after “፣”, “፤”, “።” or “፦” where the next word was glued to it | 9 |
| A full stop put at the end, because the Amharic text has one | 15 |
| A full stop at the end removed, because the Amharic text (a title, a label or a choice) has none | 19 |

Full stop put at the end: `filing.questions.required`, `filing.what.prompt.what`, `filing.what.prompt.who`, `home.file_text`, `letter.pdf.check`, `paper_form.what`, `referrals.kind.court.text`, `referrals.kind.police.text`, `rights.lead`, `sla.shutdown.both`, `track.checkins.not_yet`, `track.identity.name_needed`, `track.identity.represented_needed`, `track.rate.given`, `track.rights.outcome.refused`.

Full stop at the end removed: `account.fayda.use_name`, `emergency.eyebrow`, `file.choice.corruption.also`, `file.choice.unsure`, `file.ways.numbers`, `filing.official.unknown`, `filing.where.place_none`, `filing.who.office_none`, `home.how.2`, `home.promise.anonymous`, `home.promise.appeal`, `site.error.other.title`, `site.error.track`, `sms.reply.help_site`, `sms.reply.status_refused`, `stats.hidden_cell`, `track.identity.title`, `track.letters.kind.t18`, `track.letters.kind.t4`.

### 4.2 Single corrections

| Key | As delivered | As stored | What changed |
|---|---|---|---|
| `account.cases.filed` | ዚቦኣቤው አያም፤ date | ዚቦኣቤው አያም፦ :date | The placeholder was typed as “፤ date”: written as “፦ :date”, as the Amharic has it |
| `account.details.ends` | ዪትቦረድባዛል፤ date | ዪትቦረድባዛል :date | The placeholder was typed as “፤ date”: written as “:date” |
| `account.details.started` | ዚትቴገሌው፤ date | ዚትቴገሌው :date | The placeholder was typed as “፤ date”: written as “:date” |
| `account.details.used` | ኣኺር ዚትናፋኡቦ፤ date | ኣኺር ዚትናፋኡቦ :date | The placeholder was typed as “፤ date”: written as “:date” |
| `api.filing.party` | ዪ ቢሮ አዊኑም መስኡል ዙርዙርዞ ኡስጡቤ ኤሉም፡፡ ዙርዙርዞቤ ሐጂስቤ ሚለሑ፡፡ አዊኑም "ሱምዞው ኡቃሜኽ ዪልዛሉ ሚለሑ፡፡ | ዪ ቢሮ አዊኑም መስኡል ዙርዙርዞ ኡስጡቤ ኤሉም። ዙርዙርዞቤ ሐጂስቤ ሚለሑ። አዊኑም "ሱምዞው ኡቃሜኽ" ዪልዛሉ ሚለሑ። | The closing quotation mark was missing |
| `api.open_data.not_found` | ዪ ወርሒቤ ዚትገፈራ ኩፉት ማእሉማት ኤሉም፡፡ ዙርዙርዞ ወርሒ ሚለሑ፡ | ዪ ወርሒቤ ዚትገፈራ ኩፉት ማእሉማት ኤሉም። ዙርዙርዞ ወርሒ ሚለሑ። | “፡” at the end written as “።” |
| `api.sign_in.wrong_code` | ዪ ኮድ ሰሕ አልታም፡፤ የቂን ሞሻቤ ሐጂስቤ ጌብቱ፡፡ | ዪ ኮድ ሰሕ አልታም። የቂን ሞሻቤ ሐጂስቤ ጌብቱ። | “፡፤” written as “።” |
| `desk_display.enrol.failed` | ኮድዞ ዪደልጉሜል፡፤ ሐጂስ ኮድ አትሔበሩ፡፡ | ኮድዞ ዪደልጉሜል። ሐጂስ ኮድ አትሔበሩ። | “፡፤” written as “።” |
| `desk_display.enrol.intro` | ዪ ስክሪን ዊሊእ ጠብ አላያም፡፡ አትሒዳድሪዞ አሐድ ጊር ዛጥ ኮድ ዪስጠኾሖል‹፡፡ ኢድዴቤ ኤስቡ፡፡ | ዪ ስክሪን ዊሊእ ጠብ አላያም። አትሒዳድሪዞ አሐድ ጊር ዛጥ ኮድ ዪስጠኾሖል። ኢድዴቤ ኤስቡ። | A stray “‹” removed |
| `file.choice.office.text` | ኪሌሔር መቅራ፣ መትኻተር፣ ዘልአድሊ ሊሓዶት አዊኑም ዚደልላጊ ሲና- አኽላቅ ቂብላን፡፡ ኢድዴቤ መቅረብ ዪፈርካሉ፡፡ | ኪሌሔር መቅራ፣ መትኻተር፣ ዘልአድሊ ሊሓዶት አዊኑም ዚደልላጊ ሲና-አኽላቅ ቂብላን። ኢድዴቤ መቅረብ ዪፈርካሉ። | Space after the hyphen removed |
| `filing.how.signed_out` | መቦኣኾ ተቦረዳ‹‹ ሱምኾቤ መቅረብሌ ሐጂስቤ ቦኡ፤ አዊኑም አላይ የቀርቡቦዛል ኡጋው ሚለሑ፡፡ | መቦኣኾ ተቦረዳ። ሱምኾቤ መቅረብሌ ሐጂስቤ ቦኡ፤ አዊኑም አላይ የቀርቡቦዛል ኡጋው ሚለሑ። | “‹‹” was typed where the Amharic has a full stop |
| `filing.official.choose` | መስኡል ሚለሑ፣ አዊኑም ሱምዞው ኡቃሜኽ ዪልዛሉ ሚለሑ፡፡ | መስኡል ሚለሑ፣ አዊኑም "ሱምዞው ኡቃሜኽ" ዪልዛሉ ሚለሑ። | Quotation marks put around the name of the choice, as the Amharic has them |
| `filing.official.hint_hint` | "ሱምዞው ኡቃሜኽ " ዚለመለሑሳ ሙጥጢ ። ሚሳልሌ ዲላጋዚዩው አዊኑም ዪደልጉቦዛል ሚዝ አዊኑም ሹብባኽ፣ ኢላ :max ሐርፊያች። ሱምኾው አይኪተቡ፡፡ | "ሱምዞው ኡቃሜኽ" ዚለመለሑሳ ሙጥጢ። ሚሳልሌ ዲላጋዚዩው አዊኑም ዪደልጉቦዛል ሚዝ አዊኑም ሹብባኽ፣ ኢላ :max ሐርፊያች። ሱምኾው አይኪተቡ። | Space inside the quotation marks removed |
| `filing.official.lead` | መስኡልዞው ዩቅዛሉ ኻናጊር ሚለሑ፡፡ ሱምዞው አላቁጊር ዙርዙር ኡስጡቤ ዘሌል ኻናጊር "ሱምዞው ኡቃሜኽ " ዪልዛሉ ሚለሑ፤ ፈረክኹጊር በያን ኡሹ፡፡ | መስኡልዞው ዩቅዛሉ ኻናጊር ሚለሑ። ሱምዞው አላቁጊር ዙርዙር ኡስጡቤ ዘሌል ኻናጊር "ሱምዞው ኡቃሜኽ" ዪልዛሉ ሚለሑ፤ ፈረክኹጊር በያን ኡሹ። | Space inside the quotation marks removed |
| `filing.official.none_listed` | ዪ ቢሮ መስኡላች ዊሊእ ዙርዙርዞቤ ኤሉም፡፡ ሱምዞው ኡቃሜኽ ዪልዛሉ ሚለሑ፤ ፈረክኹጊር በያን ኡሹ፡፡ | ዪ ቢሮ መስኡላች ዊሊእ ዙርዙርዞቤ ኤሉም። "ሱምዞው ኡቃሜኽ" ዪልዛሉ ሚለሑ፤ ፈረክኹጊር በያን ኡሹ። | Quotation marks put around the name of the choice, as the Amharic has them |
| `filing.official.title` | ዋይዞ ኣይ መስኡሉ ዪነካል | ዋይዞ ኣይ መስኡሉ ዪነካል? | The question mark of the Amharic put at the end |
| `filing.receipt.pin_hint` | ፒንኾ ኢድዴቤም ኻና አላይ አትታይቤ ዪትሪኡሜል፡፡ ተቀበዶትኾ ኮድቤ መላያቤ ኡርዶ፡፤ | ፒንኾ ኢድዴቤም ኻና አላይ አትታይቤ ዪትሪኡሜል። ተቀበዶትኾ ኮድቤ መላያቤ ኡርዶ። | “፡፤” at the end written as “።” |
| `filing.review.still_sending` | ዚጋልኾ አኽኻእዞም መትገፈርቤ ሐል፡፡ ጢት ኤብቁ፤ አዝዞ ቤሔርሌ « ዚጋልኾው ጊፈሩ» ዪልዛሉ ሐጂስቤ ጤኑ፤ አሐድ ጊር ሙጥጥ ተስጂል ያሻል፡፡ | ዚጋልኾ አኽኻእዞም መትገፈርቤ ሐል። ጢት ኤብቁ፤ አዝዞ ቤሔርሌ «ዚጋልኾው ጊፈሩ» ዪልዛሉ ሐጂስቤ ጤኑ፤ አሐድ ጊር ሙጥጥ ተስጂል ያሻል። | Space inside the quotation marks removed |
| `filing.what.urgent_hint` | ሚሳልሌ ወቅቲ ሑዱድ፣ ጋርኾው አዊኑም አኽኻእ የትኺሸኹዛል ኢባሮቱ መቅበጥ፤ አሐድ ኡሱእ ቂፊኝኛ ለአይቤ ኻናጊር አኽኻእዞ ሲልኪ ኡሹ፡፡ | ሚሳልሌ ወቅቲ ሑዱድ፣ ጋርኾው አዊኑም አኽኻእ የትኺሸኹዛል ኢባሮቱ መቅበጥ፤ አሐድ ኡሱእ ቂፊኝኛ ለአይቤ ኻናጊር አኽኻእዞ ሲልኪ ኡሹ፦ | The end written as “፦”, as the Amharic ends: the telephone numbers follow it |
| `filing.who.changed` | ዚመለሖ ቢሮ አዊኑም መስኡል ዪ ቤሔርሌ ዙርዙርዞ ኡስጡቤ ኤሉም፡፡ ሐጂስቤ ሚለሑ፤ አዊኑም ሱምዞው ኡቃሜኽ›› ዪልዛሉ ሚለሑ። | ዚመለሖ ቢሮ አዊኑም መስኡል ዪ ቤሔርሌ ዙርዙርዞ ኡስጡቤ ኤሉም። ሐጂስቤ ሚለሑ፤ አዊኑም "ሱምዞው ኡቃሜኽ" ዪልዛሉ ሚለሑ። | One quotation mark was missing; both written as the Amharic has them |
| `home.file_text` | ሱም - ዘሌልባ፣ ሲርሪቤ አዊኑም ሱምኾቤ | ሱም-ዘሌልባ፣ ሲርሪቤ አዊኑም ሱምኾቤ። | Spaces around the hyphen removed |
| `letter.pdf.hash` | መጥለሕቲዞ ሊሕዳኝ አሻራ (SHA- 256)፦ :hash | መጥለሕቲዞ ሊሕዳኝ አሻራ (SHA-256)፦ :hash | A space inside “SHA-256” removed |
| `letter.t12.corrective_action` | ዪነሳዛል ሚጅጃ | ዪነሳዛል ሚጅጃ፦ | The “፦” of the Amharic put at the end: the action follows it |
| `open_data.column.grouping` | ተርተዞ ዚትረመዳቤው ኡጋ ፦ region (ሑስ)፣ woreda (ወረዳ)፣ category (አይና ) አዊኑም channel (ኡጋች)። | ተርተዞ ዚትረመዳቤው ኡጋ፦ region (ሑስ)፣ woreda (ወረዳ)፣ category (አይና) አዊኑም channel (ኡጋች)። | Space inside the brackets removed |
| `paper_form.anonymous_title` | ሱም- ዘሌልባ | ሱም-ዘሌልባ | Space after the hyphen removed |
| `paper_form.category` | 2. ዚጋልዞ ሚንዛጥ ኢንታ? አሐድዞቤ አስጣ ኡሹ፡፡ ምልክት ያድርጉ። | 2. ዚጋልዞ ሚንዛጥ ኢንታ? አሐድዞቤ አስጣ ኡሹ። | The Amharic words “ምልክት ያድርጉ።” left at the end of the cell removed |
| `report.period` | :start ቤ ኢላ:end | :start ቤ ኢላ :end | Space put before the placeholder |
| `site.outbox.busy` | መትገፈርቤ ሐል …. | መትገፈርቤ ሐል… | “ ….” written as “…” |
| `site.outbox.waiting` | ኢንተርኔት በሕ አልቲራኡም፡፡ ዚከተቦ ዪ ሰፍሓ ለአይቤ ተጌባ፤ ተራኦትዞ ዚርገገበሳ ዪትገፈራል፡፡ ዪ ሰፍሓው ኩፉት ኡሹ፤ | ኢንተርኔት በሕ አልቲራኡም። ዚከተቦ ዪ ሰፍሓ ለአይቤ ተጌባ፤ ተራኦትዞ ዚርገገበሳ ዪትገፈራል። ዪ ሰፍሓው ኩፉት ኡሹ። | “፤” at the end written as “።”, as the Amharic ends |
| `sms.reply.file_limit` | ዚሀረሪ ዚጋል፦ ዪ ሒልቂቤ ሖጂ 3 ዚጋል ቦኣ። ዲባያቤ :siteቤ | ዚሀረሪ ዚጋል፦ ዪ ሒልቂቤ ሖጂ 3 ዚጋል ቦኣ። ዲባያቤ :site ቤ | A space put between the site address and the suffix “ቤ”, as the Amharic writes “በ :site”: a phone makes the address a link, and the suffix would become part of it |
| `sms.reply.filed` | ዚጋልኾ ቦኣ ተቀበዶት:receipt ፒን :pin ኪተቡ፤ አዝዞ ቤሔርዞ ዪው ማሹ፡፡ | ዚጋልኾ ቦኣ ተቀበዶት :receipt ፒን :pin ኪተቡ፤ አዝዞ ቤሔርዞ ዪው ማሹ። | Space put before the placeholder |
| `sms.reply.help_site` | ዚሀረሪ ዚጋል፦ :ዚጋልኾው :site ለአይቤ መቅረብ የትኺታተሉ፡፡ | ዚሀረሪ ዚጋል፦ ዚጋልኾው :site ለአይቤ መቅረብ የትኺታተሉ | A stray colon before a word removed |
| `staff.alert` | ሀረሪ GMS፦ ቤጆት ዪኸሽዛሉ:count ሐጃች ሐለኹ። | ሀረሪ GMS፦ ቤጆት ዪኸሽዛሉ :count ሐጃች ሐለኹ። | Space put before the placeholder |
| `stats.by.channel` | ዚቀረባቤው ኡጋ፤ | ዚቀረባቤው ኡጋ | A stray “፤” at the end removed |
| `stats.notes` | ወርሓች ዪትሔለቆዛል ግሪጎሪያን ሒልቂቤንታ። "ዚትለመዳ አያም " ዚጉትቲዞንታ፦ ኒስፊዚዩ ሓጃች ዘነሳ ወቅቲ ነሰኡ፡፡ | ወርሓች ዪትሔለቆዛል ግሪጎሪያን ሒልቂቤንታ። "ዚትለመዳ አያም" ዚጉትቲዞንታ፦ ኒስፊዚዩ ሓጃች ዘነሳ ወቅቲ ነሰኡ። | Space inside the quotation marks removed |
| `track.ended` | ሓጃዞው ቲሒጅቦዛኹ ወቅቲኾ ተቦረዳ። ተቀበዶት ኮድኾዋ ፒኾቤ ሐጂስቤ ኪፈቱ፡ | ሓጃዞው ቲሒጅቦዛኹ ወቅቲኾ ተቦረዳ። ተቀበዶት ኮድኾዋ ፒኾቤ ሐጂስቤ ኪፈቱ። | “፡” at the end written as “።” |
| `track.files.failed` | መለፍዞ አልቆረራም፡፤ ሐጂስ ጌብቱ፡፡ | መለፍዞ አልቆረራም። ሐጂስ ጌብቱ። | “፡፤” written as “።” |
| `track.files.hint` | ሱራ፣ PDF፣ ጠባ አዊኑም ቪዲዮ ሚቅዳሕ፣ አዊኑም Word አዊኑም Excel ሰነድ፣ ኢላ:mb MB። ዱምሙምቤ ኢላ :cap መለፋች ። | ሱራ፣ PDF፣ ጠባ አዊኑም ቪዲዮ ሚቅዳሕ፣ አዊኑም Word አዊኑም Excel ሰነድ፣ ኢላ :mb MB። ዱምሙምቤ ኢላ :cap መለፋች። | Space put before the placeholder |
| `track.identity.lead` | ዪ ዚጋሉ ዘቀረብኾ ማንነትኾው ዘልገለጥኹቤንታ፡፡ አኽኻእ ሱምኾው መድበል ዪፈርካሉ፡- ሲርሪ ዚጋልኩትቤ ዪትቆፈሊማ ዪትጌባል፡፡ ደልላጊያች ሱምኾው ዘልሔጁቤ ዚጋልዞ ለአይቤ ዪደልጋሉ፡፡ ሲልኪ ሒልቂ አዊኑም ኢሜይል ሰጡጊር አሐድ ሺኢ ዚትናወጠሳ ነትቲውቃኾሖና፡፡ | ዪ ዚጋሉ ዘቀረብኾ ማንነትኾው ዘልገለጥኹቤንታ። አኽኻእ ሱምኾው መድበል ዪፈርካሉ፦ ሲርሪ ዚጋልኩትቤ ዪትቆፈሊማ ዪትጌባል። ደልላጊያች ሱምኾው ዘልሔጁቤ ዚጋልዞ ለአይቤ ዪደልጋሉ። ሲልኪ ሒልቂ አዊኑም ኢሜይል ሰጡጊር አሐድ ሺኢ ዚትናወጠሳ ነትቲውቃኾሖና። | “፡-” written as “፦” |
| `track.letters.hint` | መጥለሕቲዞው ዛረኦ አይዪ ኡሱኡም መዬቀንቲ ኮድዞቤ ሰሕ መኽናዞው «መጥለሕቲቤ የቂን ኡሹ » ሰፍሓ ለአይቤ መዬቀን ዪትፈረካል፡፡ | መጥለሕቲዞው ዛረኦ አይዪ ኡሱኡም መዬቀንቲ ኮድዞቤ ሰሕ መኽናዞው «መጥለሕቲቤ የቂን ኡሹ» ሰፍሓ ለአይቤ መዬቀን ዪትፈረካል። | Space inside the quotation marks removed |
| `track.voice.limit` | ሚቅዳሕዞ ወቅቲ ሑዱድ ለአይቤ ቃነና፡ | ሚቅዳሕዞ ወቅቲ ሑዱድ ለአይቤ ቃነና። | “፡” at the end written as “።” |
| `track.voice.understood_needed` | ጠበኾ ማንነትኾው መትቴወቅ ዩፈርኪዛልነቱ ሞቃኾው ሞረእሌ ሰንዱቅዞቤ አስጣ ኡሹ፤፤ | ጠበኾ ማንነትኾው መትቴወቅ ዩፈርኪዛልነቱ ሞቃኾው ሞረእሌ ሰንዱቅዞቤ አስጣ ኡሹ። | “፤፤” at the end written as “።” |
| `walk_in.hours` | :opens ቤ ኢላ:closes፣ አዲስ አበባ ሰኣቤ፣ 24 ሰኣ ሒልቂቤ | :opens ቤ ኢላ :closes፣ አዲስ አበባ ሰኣቤ፣ 24 ሰኣ ሒልቂቤ | Space put before the placeholder |

## 5. What was left out

These keys stay empty, so the page shows the Amharic text. Each needs a new Harari text from the translator.

| Key | Amharic now | Harari in the delivery | Why it was not used |
|---|---|---|---|
| `account.cases.failed_tries` | ከእርስዎ በፊት አንድ ሰው በተሳሳተ የይለፍ ቃል ወይም ኮድ ወደዚህ መለያ ለመግባት ሞክሯል። እርስዎ ካልሆኑ የይለፍ ቃልዎንና ስልክዎን በጥንቃቄ ይያዙ። | መቦአኾ ቤቀድሌ አሐድ ኡሱእ ዪ ሒልቂቤ ኸጠእ ዚታ ኮድ ከተባ፡፡ አኻኹ አልኻንኹጊር መውጠእቤ ሲልኪኾው አማንቤ ለሐዱ፡፡ | The Amharic changed since the kit (now speaks of a password) |
| `account.sign_in.lead` | ወደ ቁጥርዎ ባለ 6 አሃዝ ኮድ በአጭር መልእክት እንልካለን። | ሲልኪኾ ሒልቂቤ ኤሰብኹጊር ኩልሉ ዚጋላችኾው አሐድ አትታይቤ መሔጃሌ ቦኡ፡፡ ኪል ሒልቂዞ አቡ 6 ሒልቂ ሐጪር ሉኽ ኒገፍራና፡፡ | The Amharic changed since the kit |
| `account.sign_in.title` | ይግቡ | ሲልኺኾቤ ቦኡ | The Amharic changed since the kit ("በስልክዎ ይግቡ" is now "ይግቡ") |
| `brand.region` | የሐረሪ ሕዝብ ክልላዊ መንግሥት | ሀረሪ ሑስኒ | The Amharic changed since the kit ("ሐረሪ ክልል" is now "የሐረሪ ሕዝብ ክልላዊ መንግሥት") |
| `filing.how.mode.identified.sign_in` | በራስዎ ስም ለማቅረብ መጀመሪያ ይግቡ ወይም መለያ ይፍጠሩ። እዚህ የጻፉት ይቀመጣል። | ሩሕኾ ሱምቤ መቅረብሌ ሜገል ሲልኪኾቤ ቦኡ፡፡ አዝዞደቤ ዚከተቦ ዪትጌበላል፡፡ | The Amharic changed since the kit (now "sign in or create an account") |
| `filing.how.sign_in_link` | ይግቡ | ሲልኪኾቤ ቦኡ | The Amharic changed since the kit ("በስልክዎ ይግቡ" is now "ይግቡ") |
| `filing.step` | ደረጃ :n፦ :name | xደረጃ :n፦ :name | The Harari cell repeats the Amharic with a stray "x" |
| `home.sample_code` | HR7K · 4QXM · 92PD · TB6W | HR7K · 4QXM · 92PD · TB6W | A sample code in Latin letters, the same in every language; nothing to translate |
| `letter.pdf.reference` | ማጣቀሻ፦ :reference | ፦ :reference | The cell holds only “፦ :reference”: the Harari word for “ማጣቀሻ” (reference) is missing |
| `sms.reply.file_ask` | ቅሬታ በአንድ SMS ወይም CALL ይላኩ። ቁጥሩ ይታሸጋል፤ ያለስም :site | ዚጋል አሐድ SMSቤ አዊኑም CALL ጊፈሩ። ሒልቂዞ ዪትቆፈላል፤ ሱም ቢላይ :site | Too long for one text message: 72 characters with the longest site name, and the limit is 67; it needs to be 5 shorter |
| `sms.reply.help` | የሐረሪ ቅሬታ፦ በ:hotline ይደውሉ ወይም :site ላይ ያቅርቡ | ዚሀረሪ ዚጋል፦ :hotlineቤ ሲልኪ ኡሹ አዊኑም :site ለአይቤ አቅሪቡ | Too long for one text message: 68 characters with the longest telephone number and site name, and the limit is 67; it needs to be 1 shorter |
| `sms.reply.status_by` | ቅሬታ፦ :stage። ውሳኔ በ:date :site | ዚጋል፦ :stage። ዌሰኖት :date :siteቤ | Too long for one text message: 68 characters with the longest stage name, date and site name, and the limit is 67; it needs to be 1 shorter |
| `stats.percent` | :n% | :%ቤ | The cell holds “:%ቤ”: the placeholder :n is damaged, and the figure would read “45%ቤ”; left to the translator |

The limit of 67 characters for a text message in Ethiopic script is the linter's rule (notifications.md §5.2; `TemplateLinter`). It counts the text with the longest values put in: a site name of 24 characters, a telephone number of 10 digits, the longest stage name and the longest date.

## 6. Questions for the translator and the reader

Nothing below was changed. Each line is something a Harari reader should look at.

| # | Text | Question |
|---|---|---|
| 1 | `calendar.ethiopian.date` | The Amharic "ዓ.ም." (Ethiopian calendar year) is given as "ሚላድ": ":month :day, :year ሚላድ". Is "ሚላድ" the word readers know for the Ethiopian calendar, and not for the Gregorian one? |
| 2 | `track.voice.hint` | The Amharic "ወይም" is still in the text ("Ogg ወይም WebM"). The other 97 texts use "አዊኑም". |
| 3 | `api.filing.pin`, `api.receipt.mistyped`, `open_data.notes` | An Amharic word is kept inside quotation marks: «ቁምፊዎች», «ቁምፊ», «ሕዋስ». Is there a Harari word for "character" and for "cell"? |
| 4 | `filing.receipt.save` | After "ኪተቦ አዊኑም" ("write it down, or") the words for "download it" seem to be missing. |
| 5 | `open_data.column.grouping` | The region is "(ሑስ)" here and "ሑስኒ" in 13 other texts. |
| 6 | `track.ended` | "ፒኾቤ" here, "ፒንኾቤ" in 4 other texts. |
| 7 | `account.cases.title` and five others | The page "My grievances" is named "ኣን ዛጥ ዚጋል" in its own title, "ኣንዛጥ ዚጋላች" where four other texts name it (`filing.how.mode.identified.signed_in`, `filing.receipt.account`, `filing.receipt.account_link`, `track.identity.account_lead`), and "ኣን ዛጥ ዚጋልች" in `account.details.back`. A page name should be written one way. |
| 8 | `letters.check.title`, `track.letters.hint` | The page "Check a letter" is "መጥለሕቲዞው የቂን ኡሹ" in its title and «መጥለሕቲቤ የቂን ኡሹ» where the other text names it. |
| 9 | `sms.reply.filed` | There is no full stop after "ዚጋልኾ ቦኣ"; the Amharic has one ("ቅሬታዎ ገብቷል።"). A full stop adds one character, and the text is at 66 of 67. |
| 10 | `paper_form.category` | The Amharic words "ምልክት ያድርጉ።" stood after the Harari sentence and were removed (§4.2). Is the Harari sentence complete without them? |
| 11 | `account.cases.filed`, `account.details.ends`, `account.details.started`, `account.details.used` | The date placeholder was typed as "፤ date" and was written back as ":date" (§4.2). Is the punctuation before the date right? |
| 12 | The 41 texts that are the same as the Amharic | Are these meant to be the same in Harari? `api.hotline.ambulance`, `api.hotline.police`, `calendar.datetime`, `calendar.dual`, `calendar.gregorian.date`, `common.month.ec.1`, `common.month.ec.10`, `common.month.ec.11`, `common.month.ec.12`, `common.month.ec.2`, `common.month.ec.5`, `common.month.ec.6`, `common.month.ec.7`, `common.month.ec.8`, `common.month.ec.9`, `common.month.gc.1`, `common.month.gc.10`, `common.month.gc.11`, `common.month.gc.12`, `common.month.gc.2`, `common.month.gc.3`, `common.month.gc.4`, `common.month.gc.5`, `common.month.gc.6`, `common.month.gc.7`, `common.month.gc.8`, `common.month.gc.9`, `paper_form.email`, `paper_form.kebele`, `track.pin`, `referrals.kind.police`, `walk_in.kebele`, `stats.by.woreda`, `stats.month`, `stats.channel.sms`, `stats.channel.telegram`, `filing.how.contact.email`, `filing.language.om`, `filing.language.am`, `filing.language.en`, `filing.review.pin`. |
| 13 | `common.month.ec.3`, `common.month.ec.4`, `common.month.ec.13` | Three Ethiopian month names are spelt differently from the Amharic file: "ህዳር" (Amharic file: "ኅዳር"), "ታህሣሥ" ("ታኅሣሥ"), "ጳጉሜ" ("ጳጉሜን"). Kept as delivered. The month names are also part of Q33. |
| 14 | `filing.language.har` | The name of the language is written "ሀረሪ" here; the language switcher shows "ሐረሪ" (`config/gms.php`, `locale_names`). Which spelling should both use? |
| 15 | Length | Four texts are more than one and a half times as long as the English, which can crowd a small screen: `file.ways.title`, `paper_form.sms`, `stats.channel.app`, `walk_in.days`. To be looked at on a phone. |

## 7. Keys with no Harari text yet

These 144 keys were added after the list the translator worked from. They are in the next translator kit (Admin → Translations → Download translator kit; translator-kit.md).

By first word of the key: account (88), api (2), brand (1), credits (8), harar (14), home (5), mail (6), photo (5), rights (1), site (14).

```text
site.test_banner
home.rights_go
account.sign_in.sms_off
api.sms_off
site.app_short
site.install
site.install_title
site.install_lead
site.install_privacy
site.install_ios
site.install_mac
site.install_go
site.install_close
rights.built_in
account.create.title
account.create.lead
account.create.name
account.create.name_hint
account.create.email
account.create.optional
account.create.email_hint
account.create.password
account.create.password_hint
account.create.show
account.create.hide
account.create.no_email
account.create.submit
account.create.have_account
account.create.email_invalid
account.create.password_length
account.create.password_breached
account.create.taken
account.create.limit
account.create.made
account.sign_in.password_lead
account.sign_in.login
account.sign_in.login_hint
account.sign_in.login_needed
account.sign_in.wrong_password
account.sign_in.no_account
account.sign_in.sms_way
site.sign_in
site.create_account
brand.office
mail.account.confirm.subject
mail.account.confirm.text
mail.account.reset.subject
mail.account.reset.text
mail.account.changed.subject
mail.account.changed.text
site.menu
site.nav_rights
home.headline
home.headline_mark
home.account
home.hero_credit
harar.eyebrow
harar.title
harar.text
harar.gates
harar.mosques
harar.shrines
harar.listed
harar.source
harar.credit
harar.values
harar.values_text
harar.peace
harar.fairness
harar.open
photo.wall
photo.gate
photo.house
photo.wall_road
credits.title
credits.lead
credits.by
credits.licence
credits.source
credits.changes
credits.outside
credits.drawings
account.forgot.link
account.forgot.title
account.forgot.lead
account.forgot.submit
account.forgot.login_needed
account.forgot.email_off
account.forgot.no_email
account.forgot.back
account.reset.title
account.reset.lead
account.reset.code
account.reset.password
account.reset.submit
account.reset.wrong
account.reset.ended
account.reset.done
account.reset.again
account.reset.again_link
account.email.title
account.email.hint
account.email.none
account.email.confirmed_chip
account.email.unconfirmed_chip
account.email.unconfirmed
account.email.send
account.email.off
account.email.limit
account.email.confirm_title
account.email.confirm_lead
account.email.made
account.email.confirm_submit
account.email.later
account.email.wrong
account.email.ended
account.email.taken
account.email.confirmed
account.email.spam
photo.gate_tall
account.email.add
account.email.change
account.email.new
account.email.new_hint
account.email.save
account.email.remove
account.email.remove_hint
account.email.invalid
account.email.same
account.email.change_limit
account.email.saved
account.email.removed
account.password.title
account.password.hint
account.password.none
account.password.current
account.password.new
account.password.submit
account.password.submit_first
account.password.wrong
account.password.paused
account.password.same
account.password.changed
api.account.email_nothing
```

## 8. What is still owed

1. **A second Harari reader.** i18n.md §4.1 rule 3 says a second person approves every translated text. These texts have had one person, the translator. Until a language reviewer has read and approved them in Admin → Translations, Harari stays a hidden language where the public is served: it is not in the language switcher, not in `hreflang` links, and is marked `noindex` (i18n.md §4.4; Q305).
2. **The answers to the questions in §6**, and new texts for the keys in §5.
3. **The 144 keys of §7.**
4. **The plural rule for Harari** (Q33) and the Afaan Oromoo texts (Q03) are separate and still open.
