# scripts/code-audit — the CI static security pass (nokemo task #2974)

Vendored from openclaw-ops `scripts/code-audit/` (the daily audit, task #2970), which stays the
source of truth: copy both files back here when the scanner changes there.

Every app's deploy checks out core as `../admin`, so apps run it from there:

```
python3 ../admin/scripts/code-audit/code-audit.py --ci . --baseline .code-audit-baseline.json --repo WaveNetworks/<repo>
```

It exits 1 only on a HIGH finding whose key is not in the repo's `.code-audit-baseline.json`
(MEDIUMs and accepted keys are printed, never fail). A HIGH that is a triaged false positive goes in
`accepted` with a one-line reason in `accepted_why`; a real one gets fixed. Print a repo's keys with
`--print-keys . --repo WaveNetworks/<repo>`. CI mode needs only python3 and php, no key, no network.
