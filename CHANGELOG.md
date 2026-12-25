# Changelog

## Unreleased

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
