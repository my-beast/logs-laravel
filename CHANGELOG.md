# Changelog

## Unreleased

- **A UUID stays whole.** No pattern of the SDK takes a part of one now, in a line's message or its context. A random
  one whose first group is a 0 and seven digits (1 in 430) left as `[phone]-f2c2-…`, and an upper-case one whose last
  group begins with two letters A-F and two digits (1 in 18) as `…-[iban]`. An e-mail address or a bearer token made
  of one still goes, and your own patterns (`mybeast-logs.scrub`) and rules (`Logs::scrubUsing`) see the UUID whole:
  they may still take it.

## 0.1.1 - 2026-12-02

- **Only My Beast's own answer takes lines or sets them aside.** A redirect is never followed, and an answer that is
  not the service's - a page of something in front of it: a gate, a captive portal, a host's "moved" page, a proxy's
  own error - is no answer: the lines wait in the spool and `mybeast:logs-ship` says what answered. Until now such a
  page with a 200 took the batch out of the spool, and one with a 400 or a 422 set it aside in `failed/`, with
  nothing sent. A web server's own 413 still halves the batch.

## 0.1.0 - 2026-11-01

The first release.
