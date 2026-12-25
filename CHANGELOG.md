# Changelog

## 0.1.2 - 2026-12-25

- **Lines go again without a scheduler.** Where Laravel's scheduler doesn't run, one failed call stopped the sending
  for good: the short round after a response or a job never tried again while the service had failed, and only
  `mybeast:logs-ship` could find out that it was back. Now such a round tries when nobody has for 90 seconds (a call
  takes 2 seconds at most), and what waits goes, oldest first - also when that request or job wrote no line of its own:
  a quiet app's last lines no longer wait for its next one. Where the scheduler runs, its rounds come first, and no
  request waits for a service that is away.
- **The spool keeps to `spool_max_mb` whoever sends.** Only a round of sending looked at its size, so without a scheduler
  the files grew without a bound after such a failure, and could fill the disk. Now a process that writes lines looks
  too, a full spool goes out without a scheduler as well, and it takes new lines again as soon as a batch has made room,
  not at the end of a long round. **If more waits on your server than `spool_max_mb`** (`mybeast:logs-status` says how
  much), new lines aren't kept until the old ones have gone: run `mybeast:logs-ship` after the update until nothing
  waits.
- **A full disk doesn't hold the spool.** With no block left for the note of how far it got, a round sent the same first
  batch again and again, and its file never went.
- **Lines the service refuses are one warning for each reason, not one for each line.** After two weeks without the
  service a whole spool can be older than its environment keeps lines, and your app's own log had a warning for every
  line of it. A warning now counts them and names the first ten: `My Beast logs: the service refused 1200 line(s); they
  were dropped`, with `reason` and `ids`. It said `the service refused a line`, with `id` and `reason`: change a search
  or an alert of yours that looks for it.
- **A UUID stays whole.** No pattern of the SDK takes a part of one now, in a line's message or its context. A random
  one whose first group is a 0 and seven digits (1 in 430) left as `[phone]-f2c2-…`, and an upper-case one whose last
  group begins with two letters A-F and two digits (1 in 18) as `…-[iban]`. An e-mail address or a bearer token made
  of one still goes, and your own patterns (`mybeast-logs.scrub`) and rules (`Logs::scrubUsing`) see the UUID whole:
  they may still take it.
- **A scrub rule of yours that fails costs no line.** When a rule given to `Logs::scrubUsing` threw, or one that says it
  returns a string gave null, the line was lost and nothing said so; any other rule that gave null, and a pattern of
  `mybeast-logs.scrub` that gave up, left an empty text. Now the line is kept with `[scrub-rule-failed]` in that text's
  place, never the text as it was, and your app's other channels get an error that says which rule or pattern it was and
  why, at most once an hour: `My Beast logs: a scrub rule of this app failed …`. A character cut in half reaches your
  rules and patterns as `?`, so one with `/u` works on it. A rule that waits for something that is away isn't asked
  again for ten seconds, and one that reports an error itself, as `rescue()` does, counts as failed.
- **Two names that read the same once scrubbed are kept apart.** Of a context by e-mail address only the last entry was
  left, under `[email]`; the ones after the first are `[email] 2`, `[email] 3` now.

## 0.1.1 - 2026-12-02

- **Only My Beast's own answer takes lines or sets them aside.** A redirect is never followed, and an answer that is
  not the service's - a page of something in front of it: a gate, a captive portal, a host's "moved" page, a proxy's
  own error - is no answer: the lines wait in the spool and `mybeast:logs-ship` says what answered. Until now such a
  page with a 200 took the batch out of the spool, and one with a 400 or a 422 set it aside in `failed/`, with
  nothing sent. A web server's own 413 still halves the batch.

## 0.1.0 - 2026-11-01

The first release.
