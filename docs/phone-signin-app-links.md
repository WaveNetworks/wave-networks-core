# Phone sign-in: custom scheme today, App Links / Universal Links next

nokemo task #2980 item 7: "the phone OAuth handoff relies on a custom URL scheme
(oauthFunctions.php oauth_device_handoff): plan App Links / Universal Links."
This is that plan, and what holds the current flow safe until it ships.

## How it works today

1. The app (Cordova shell: clonespeak, vivajee, contactswipe, pwt) makes a random
   `verifier`, sends `challenge = sha256(verifier)` and opens
   `auth/oauth_callback.php?provider=google&device=1&challenge=…` in the SYSTEM browser.
2. The provider round trip ends in `oauth_device_handoff()`: core stores
   `sha256(code)` + the challenge in `oauth_handoff` (5 minutes, single use) and sends the
   browser to `{APP_SCHEME}://open/auth?c=<code>`. The browser gets no session.
3. The app posts `code` + `verifier` to `deviceOAuthExchange` and gets a device token.

## Why a custom scheme is a risk, and what already covers it

Any app on the phone can register the same scheme (`contactswipe://`), and on Android
the user may be asked which app opens it, or the wrong app wins silently. That app
then receives the one-time code.

What makes a stolen code worthless today (do not remove any of these; the
`auth-hardening-probe.php` section "7. phone handoff" fails the deploy if one goes):

- **PKCE-style binding.** `oauth_device_exchange()` refuses a code unless
  `hash_equals(challenge, sha256(verifier))`. The verifier never leaves the real app,
  so a hijacking app holds a code it cannot spend.
- **Single use, 5 minutes.** The exchange is a conditional `UPDATE … AND used_at IS NULL`,
  so a race cannot spend it twice; expired rows are refused and swept.
- **The scheme is never taken from the URL.** It comes from the app's own page
  (`$opts['device_scheme']`), checked against `^[a-z][a-z0-9.+-]{2,40}$` and a deny-list
  (`http`, `https`, `javascript`, `data`, `file`, `about`, `blob`, `intent`), so a crafted
  link cannot send the code anywhere else.
- **No leak from the hand-off page:** `Cache-Control: no-store`, `Referrer-Policy: no-referrer`.

What a custom scheme still cannot give: proof to the browser that the app receiving the
link is OURS. A hijacker cannot sign in as the user, but it can swallow the code so the
real app never finishes (denial of sign-in), and it can show a fake "signed in" screen.
Verified https links close that.

## The plan

### 1. Core: an https return path next to the scheme (one change, every app)

- New page `auth/app-return.php` in core (inherited by child-app and every app):
  `https://<domain>/<slug>/auth/app-return.php?c=<code>`. When the OS has verified the
  app for that path, the link opens the app directly and the page is never loaded.
  When it IS loaded (app not installed, link not verified yet, desktop), it shows
  "Open <app>" with the custom-scheme link as the fallback, `no-store`, `no-referrer`,
  no third-party assets, and never writes the code to a log.
- `oauth_handle_callback_page()` gains `$opts['device_return'] = 'https'|'scheme'`
  (default `scheme`). The app's page turns `https` on only once its binary handles the
  https link, so older binaries keep working. The exchange is unchanged: PKCE stays the
  real guard either way.

### 2. The association files, at the domain ROOT

Both OSes fetch these from the domain root, not from the app's folder:

- iOS: `https://<domain>/.well-known/apple-app-site-association`
  (JSON, `Content-Type: application/json`, no redirect, no `.json` suffix):
  `{"applinks":{"details":[{"appIDs":["<TEAMID>.<bundle id>"],"components":[{"/":"/<slug>/auth/app-return.php"}]}]}}`
- Android: `https://<domain>/.well-known/assetlinks.json`:
  `[{"relation":["delegate_permission/common.handle_all_urls"],"target":{"namespace":"android_app","package_name":"<package>","sha256_cert_fingerprints":["<Play app signing SHA-256>"]}}]`

Per the ecosystem webroot rule the domain root is the landing page (`public_html/`), not
the app (`public_html/<slug>/`), and the app deploy must not overwrite it. So the deploy
writes ONLY `public_html/.well-known/<file>` (create the folder if missing, never touch
anything else there), generated from the app's `app-model.json` / build config. The
StackCDN in front of 20i hosts must pass `/.well-known/` through uncached or with the right
content type: check with `curl -sI` after the first deploy.

Values each app needs (none are owner questions; all are in the build tooling):
the bundle id / package (`config.xml` `<widget id>`), the Apple Team ID (already used to
sign the iOS build), and the Android **Play App Signing** certificate SHA-256 (Play
Console → App integrity; the upload key's fingerprint is the WRONG one).

### 3. The shells

- iOS: Associated Domains entitlement `applinks:<domain>` in `config.xml`
  (`<config-file target="*-Debug.plist|*-Release.plist" parent="com.apple.developer.associated-domains">`).
- Android: an `<intent-filter android:autoVerify="true">` for `https://<domain>/<slug>/auth/app-return.php`
  in `config.xml` (`<edit-config>` on the main activity).
- The shell's existing `handleOpenURL` gets the https form too and pulls `c` from it, then
  the same `deviceOAuthExchange` call. Keep the scheme handler for older links.
- Then the app's page sets `device_return => 'https'`.

### 4. Tests

- Core probe: the https return is only used when the page opts in; app-return.php sends
  `no-store` + `no-referrer` and never echoes anything but a 48-hex code.
- Each app deploy: `curl` both `.well-known` files on the live domain, check status 200,
  `application/json` and that they parse (an index.php HTML 404 is a failure).
- Phone-shell scenario (contactswipe `121-google-sign-in` already covers the scheme
  path): add the https link form to the harness's simulated return.
- On a device: `adb shell pm get-app-links <package>` shows `verified`; on iOS the link
  opens the app from Notes. This part needs a real phone.

### Status

- Step 1 (core) is built: `oauth_handle_callback_page(['device_scheme' => …, 'device_return' => 'https'])`
  sends the code to the sibling `auth/app-return.php?c=…` (same origin, relative link);
  `oauth_app_return_page(['device_scheme' => …])` renders that page (48-hex code only, else 400 "start
  again"; scheme fallback; no-store, no-referrer, noindex). `oauth_device_scheme_ok()` is the one scheme
  rule for both. child-app ships `auth/app-return.php`; no app has opted in yet.

### Order

Core page + opt-in (1) → contactswipe first (largest user base, has the phone harness)
→ the other shells as each next binary ships. Nothing here changes the current flow until
an app opts in.
