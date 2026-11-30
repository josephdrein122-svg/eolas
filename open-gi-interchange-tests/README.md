# OpenInterchange reference test

This folder is a local development test for one question: does Open GI allocate the broker reference, or does Eòlas submit one?

The runner builds a `create-apm` message with an empty `<refno>` and does not call Eòlas reference allocation. Offline mode is the default. It does not contact Open GI.

Credentials stay in the application `.env`. They are read only after a confirmed live send, and they are not written to the fixture, the PHP source, the browser report, or Git.

## Offline run

From the application root:

```bash
php open-gi-interchange-tests/test-openinterchange.php
```

This writes:

```text
open-gi-interchange-tests/results/test-001/
  request.xml
  response.xml
  parsed-result.json
  verification-report.json
  report.html
```

`response.xml` is the saved offline fixture. `FIXTURE000` is ignored and is not reported as a provider reference.

Open the report directly:

```text
open-gi-interchange-tests/results/test-001/report.html
```

Or start a local viewer that can only read those saved files:

```bash
php -S 127.0.0.1:8111 -t open-gi-interchange-tests
```

Then open `http://127.0.0.1:8111/view-report.php`. Keep that address on this machine. The viewer has no send action.

## One authorised branch 1 test

Edit `test-data.json` first if Open GI requires an authorised test registration or postcode. The supplied registration `TESTREG` and postcode `ZZ99 9ZZ` are fictional placeholders.

The command sends one request and does not retry:

```bash
php open-gi-interchange-tests/test-openinterchange.php --send-test-branch
```

It prints the WSDL, branch, action, and fictional customer, then waits for `YES`. Any other answer cancels the send. A non-interactive shell must also pass `--confirm=YES`.

The original SOAP response, if one is received, is stored only in `results/private/`, which is excluded from Git. The files under `results/test-00N/` are redacted.

A timeout is recorded as uncertain and is not sent again.

## What the stored quotations already show

`results/comparison/historical-references.json` records the read-only inspection of the retained request and response XML. Those quotations were not sent again while this package was prepared.

Customer details are not copied into this folder.
