"""Throwaway: run SQL mutants of the notification outbox migration against
its Pest test file, before (ab832a5) and after (e3481e3) the test fixes.
Not for main."""
import pathlib, shutil, subprocess, sys, time

MIG = pathlib.Path("database/migrations/2026_12_10_003300_create_notification_outbox.php")
TEST = pathlib.Path("tests/Database/NotificationOutboxTest.php")
BEFORE = pathlib.Path("scripts/mutants/NotificationOutboxTest.before.php")

M = [
    ("M01", "daily cap 3 -> 2", ")) < 3 THEN", ")) < 2 THEN"),
    ("M02", "cancel also non-queued", "WHERE o.case_id = p_case.id AND o.status = 'queued'", "WHERE o.case_id = p_case.id"),
    ("M03", "NULL discreet overwrites", "discreet = coalesce(p_discreet, t.discreet),", "discreet = p_discreet,"),
    ("M04", "SMS without contact", "WHEN 'sms' THEN s.sms AND messaging.has_contact(p_case.id, 'sms')", "WHEN 'sms' THEN s.sms"),
    ("M05", "last_event_at = p_at", "last_event_at = greatest(last_event_at, p_at),", "last_event_at = p_at,"),
    ("M06", "locale fallback en", "coalesce(c.locale, 'am')", "coalesce(c.locale, 'en')"),
    ("M07", "no template CHECK", "template text NOT NULL CHECK (template IN ('citizen.notice.generic', 'citizen.notice.discreet')),", "template text NOT NULL,"),
    ("M08", "no locale CHECK", "locale text NOT NULL CHECK (locale IN ('har', 'om', 'am', 'en')),", "locale text NOT NULL,"),
    ("M09", "no cardinality CHECK", "CHECK (cardinality(events) >= 1 AND events", "CHECK (events"),
    ("M10", "no events_after CHECK", "CONSTRAINT notification_outbox_events_after CHECK (last_event_at >= queued_at),", ""),
    ("M11", "insert non-queued allowed", "IF TG_OP = 'INSERT' AND NEW.status <> 'queued' THEN", "IF false THEN"),
    ("M12", "case_id mutable", "(NEW.id, NEW.case_id, NEW.channel", "(NEW.id, OLD.case_id, NEW.channel"),
    ("M13", "terminal-state line removed", "IF OLD.status IN ('sent', 'failed', 'cancelled') THEN", "IF false THEN"),
    ("M14", "quiet hours from > 21:00", "local::time >= time '21:00'", "local::time > time '21:00'"),
    ("M15", "quiet hours to <= 07:00 (equivalent?)", "local::time < time '07:00'", "local::time <= time '07:00'"),
    ("M16", "queue_notice count", "touched := touched + 1;", "touched := touched;"),
    ("M17", "setter granted to PUBLIC", "'REVOKE EXECUTE ON FUNCTION citizen.set_notice_preferences(uuid, text, boolean, boolean, boolean, boolean) FROM PUBLIC',", "'GRANT EXECUTE ON FUNCTION citizen.set_notice_preferences(uuid, text, boolean, boolean, boolean, boolean) TO PUBLIC',"),
    ("M18", "no FOR UPDATE in queue_notice", "SELECT * INTO c FROM cases.cases WHERE id = p_case_id FOR UPDATE;\n              IF NOT FOUND THEN", "SELECT * INTO c FROM cases.cases WHERE id = p_case_id;\n              IF NOT FOUND THEN"),
    ("M19", "no RLS on outbox", "'ALTER TABLE messaging.notification_outbox ENABLE ROW LEVEL SECURITY',", ""),
    ("M20", "daily cap 3 -> 4", ")) < 3 THEN", ")) < 4 THEN"),
    ("M21", "no event dedup", "CASE WHEN p_event = ANY (events) THEN events ELSE events || p_event END", "events || p_event"),
    ("M22", "wait CHECK 15 -> 14 min", "CHECK (available_at >= queued_at + interval '15 minutes')", "CHECK (available_at >= queued_at + interval '14 minutes')"),
    ("M23", "T8 rule dropped", "IF ev = 't8' AND", "IF false AND"),
    ("M24", "any non-citizen message", "NEW.data->>'author_kind' = 'staff'", "NEW.data->>'author_kind' <> 'citizen'"),
    ("M25", "sea_sh not discreet by default", "p_case.sensitivity IN ('sensitive', 'sea_sh')", "p_case.sensitivity IN ('sensitive')"),
    ("M26", "cancelled counted", "AND o.status <> 'cancelled'", ""),
    ("M27", "no evening SMS shift", "slot := (local::date + 1 + time '07:00') AT TIME ZONE tz;", "slot := slot;"),
    ("M28", "contact of any channel", "AND v.channel = p_channel", ""),
    ("M29", "no claim check", "IF TG_OP = 'INSERT' OR (OLD.status = 'queued' AND NEW.status = 'sending') THEN", "IF TG_OP = 'INSERT' THEN"),
    ("M30", "last_event_at may decrease (guard)", " OR NEW.last_event_at < OLD.last_event_at", ""),
    ("M31", "no cancel on sensitivity", "PERFORM messaging.cancel_disallowed_notices(NEW);", ""),
    ("M32", "push always open", "WHEN 'push' THEN s.push", "WHEN 'push' THEN true"),
]

orig_mig = MIG.read_text()
after_test = TEST.read_text()
before_test = BEFORE.read_text()

def run(label):
    t = time.time()
    p = subprocess.run(["vendor/bin/pest", str(TEST), "--colors=never"], capture_output=True, text=True)
    tail = [l for l in p.stdout.splitlines() if "Tests:" in l]
    print(f"  {label}: exit {p.returncode} in {time.time()-t:.0f}s {tail[-1].strip() if tail else ''}", flush=True)
    if p.returncode != 0:
        fails = [l.strip() for l in p.stdout.splitlines() if l.strip().startswith(("FAILED", "⨯", "✕"))][:3]
        for f in fails:
            print("     ", f[:200], flush=True)
    return p.returncode != 0

rows = []
try:
    for name, test_src in (("before", before_test), ("after", after_test)):
        TEST.write_text(test_src)
        print(f"baseline {name}", flush=True)
        if run(f"baseline {name}"):
            print(f"BASELINE {name} FAILS; aborting", flush=True)
            sys.exit(1)
    for mid, desc, old, new in M:
        n = orig_mig.count(old)
        if n != 1:
            rows.append((mid, desc, f"pattern found {n}x", "-"))
            continue
        MIG.write_text(orig_mig.replace(old, new))
        res = []
        for name, test_src in (("before", before_test), ("after", after_test)):
            TEST.write_text(test_src)
            res.append("killed" if run(f"{mid} {name}") else "SURVIVED")
        rows.append((mid, desc, res[0], res[1]))
finally:
    MIG.write_text(orig_mig)
    TEST.write_text(after_test)

out = ["| Mutant | Change | Tests before (ab832a5) | Tests after (e3481e3) |", "|---|---|---|---|"]
out += [f"| {a} | {b} | {c} | {d} |" for a, b, c, d in rows]
print("\n".join(out))
import os
if os.environ.get("GITHUB_STEP_SUMMARY"):
    with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as f:
        f.write("\n".join(out) + "\n")
