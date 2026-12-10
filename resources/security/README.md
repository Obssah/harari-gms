# Breached-password list

`breached-passwords.txt` is the local list that staff passwords are checked against (ADR-0023: "checked against a local list of breached passwords, no calls to online services"; ASVS 5.0 V6.2.12).

## Source
- **List:** the UK NCSC list of the 100,000 most common passwords seen in breaches, taken from the "Have I Been Pwned" corpus. It is published in SecLists as `Passwords/Common-Credentials/100k-most-used-passwords-NCSC.txt`.
- **Downloaded:** 2026-12-10 from `https://raw.githubusercontent.com/danielmiessler/SecLists/master/Passwords/Common-Credentials/100k-most-used-passwords-NCSC.txt`.
  - SHA-256 of the download: `c2e5696882c603b76bb67a47ee970897e5a76fc4c3f5547abe3d0ca340c576e0`.
- **Licence:** SecLists is under the MIT licence (Copyright (c) 2018 Daniel Miessler). ⚠ The NCSC's own terms for the list are not stated in SecLists; confirm before go-live.

## How the file was made
Only entries of 8 characters or more are kept, because shorter passwords already fail the length rule. Entries are de-duplicated and sorted, one per line, in UTF-8. The result has 47,324 entries.

```bash
python3 -I - ncsc.txt breached-passwords.txt <<'PY'
import sys
lines = open(sys.argv[1], encoding='utf-8').read().split('\n')
keep = sorted({l for l in lines if len(l) >= 8})
open(sys.argv[2], 'w', encoding='utf-8', newline='\n').write('\n'.join(keep) + '\n')
PY
```

To refresh it, download again, re-run the command, and update this file with the new date and hash. Do not edit the list by hand.

## How it is used
`App\Rules\NotBreachedPassword` refuses a password that is on the list, either exactly or once lower-cased. `Password::defaults()` includes it, so every place where a staff password is set uses it:
- the profile page
- the administrator's joiner screen (D12)
