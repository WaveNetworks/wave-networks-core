<?php
// https return of a phone sign-in (App Links / Universal Links, docs/phone-signin-app-links.md).
// Core itself has no phone app, so this copy only ever says "start again"; each app's copy passes
// its own device_scheme, as on its oauth_callback.php.
include(__DIR__ . '/../include/common_auth.php');
oauth_app_return_page();
