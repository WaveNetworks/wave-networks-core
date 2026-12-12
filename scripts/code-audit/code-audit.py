#!/usr/bin/env python3
"""code-audit.py — daily multi-pass security audit of core, child-app, every app, the sub-admins and
control-panel (nokemo task #2970). Static analysis of repos ONLY: never probes a live host.

Owner 2026-12-11: "clearly we need security auditing in nokemo for the core and the apps" ... "multiple
passes will catch more vulnerabilities, and it's not enough to fix one error at a time without looking at
the whole and sweeping the apps".

Shape mirrors security-feed.py (task #2566): lease-gated cron on the primary, canary first, dedupe per
(pattern, repo), silent when clean, health on nokemo ?page=ops (Code audit, via codeAuditReport), and ONE
builder task per NEW pattern listing every repo + instance (app_id set when it is a single app).

Passes (each later pass sees every earlier pass's findings and false positives):
  1 static        full, every repo, every day (cheap): sql-taint.php HIGH + regex checks below.
  2 injection     agent (claude -p on MAX, never a metered key): entry points -> queries/shell/paths.
  3 access        agent: missing auth / ownership (IDOR) / scope / CSRF.
  4 exposure      agent: web-reachable code, CLI guards, installers, debug, secrets, DB invariants, cookies.
  5 adversarial   agent: verifies 2-4's findings, hunts where they said "clean". Only what pass 5
                  CONFIRMS is filed from the agent passes.
  Agent passes run on repos whose HEAD changed since the last run (diff only) plus DEEP_PER_DAY repos in
  rotation (whole repo), so every repo gets a deep pass at least weekly. Gated on quota_check.py.

Canary first (distrust zero results): every run plants a throwaway repo with one known-bad sample per
static check; a check that does not find its canary marks the static pass FAILED and nothing is called
clean. Agent passes get the canary repo's injection sample too.

  code-audit.py                     normal run (cron, lease-gated by the crontab line)
  code-audit.py --dry-run           scan and print, file nothing, report nothing
  code-audit.py --no-agents         static pass only
  code-audit.py --ci DIR [--baseline FILE] [--repo NAME]
                                    static pass on one checkout (CI step): prints findings, exits 1 only on
                                    a HIGH finding whose key is not in the baseline (accepted findings).
  code-audit.py --print-keys DIR    print the keys of the current findings (to seed a baseline file)
"""
import argparse, glob, hashlib, json, os, re, shutil, socket, subprocess, sys, tempfile, time, urllib.parse, urllib.request

HERE = os.path.dirname(os.path.realpath(__file__))
CONFIG = os.path.join(HERE, '..', '..', 'config', 'code-audit.json')
APPS_JSON = '/mnt/data/nokemo/mcp/APPS.json'
QUOTA_CHECK = '/mnt/data/nokemo/scripts/quota_check.py'
CACHE = os.path.expanduser('~/.cache/nokemo/code-audit')
STATE = os.path.expanduser('~/.cache/nokemo/code-audit-state.json')
API = os.environ.get('NOKEMO_API_URL', 'https://nokemo.com/nokemo/api/index.php')
SKIP_DIRS = {'.git', 'vendor', 'node_modules', 'www', 'platforms', 'plugins', 'dist', 'build', '.tmp'}
HIGH, MED = 'HIGH', 'MEDIUM'


def log(*a):
    print(time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), *a, flush=True)


def api_key():
    if os.environ.get('NOKEMO_API_KEY'):
        return os.environ['NOKEMO_API_KEY'].strip()
    for line in open(os.path.expanduser('~/.openclaw/secrets.env')):
        m = re.match(r'\s*(?:export\s+)?NOKEMO_API_KEY=["\']?([^"\'\s]+)', line)
        if m:
            return m.group(1)
    raise SystemExit('NOKEMO_API_KEY not found')


def nokemo(action, **params):
    req = urllib.request.Request(API, data=urllib.parse.urlencode(dict(action=action, **params)).encode(),
                                 headers={'Authorization': 'Bearer ' + api_key(), 'User-Agent': 'nokemo-code-audit/1.0'})
    with urllib.request.urlopen(req, timeout=60) as r:
        j = json.loads(r.read().decode('utf-8', 'replace'))
    if j.get('error'):
        raise RuntimeError(f'{action}: {j["error"]}')
    return j.get('results', j)


# ── static checks ──────────────────────────────────────────────────────────────────────────────
# Each returns findings {pattern, severity, file, line, text}. Pattern names are stable: they are the
# dedupe key and the task title.

SHELL_RE = re.compile(r'\b(exec|system|shell_exec|passthru|popen|proc_open)\s*\((.*)')
INCLUDE_RE = re.compile(r'\b(include|include_once|require|require_once|move_uploaded_file|file_put_contents|unlink|readfile|fopen)\b\s*\(?(.*)')
REQ_RE = re.compile(r'\$_(GET|POST|REQUEST|COOKIE|FILES)\b|php://input')
BIND_RE = re.compile(r'_prepared\s*\([^;]*?\[[^\]]*\bsanitize\s*\(')  # one statement, not a span across the file
LIKE_RE = re.compile(r"""['"]%['"]\s*\.\s*\$\w+(?:\[[^\]]+\])?\s*\.\s*['"]%['"]""")
LIKE_ESC_RE = re.compile(r"addcslashes|str_replace\(\s*\[?\s*['\"]\\\\?%|like_escape|escape_like", re.I)
PDO_RE = re.compile(r'\bnew\s+PDO\s*\(')
# A PDO the app's sanitize()/addslashes() SQL can reach: a shared handle, or a file that escapes by hand.
# Others (prepared-only reads, connection tests) cannot be hit by NO_BACKSLASH_ESCAPES (#2975 pattern 5).
PDO_SHARED_RE = re.compile(r'(\$(db|child_db|conn)\b|\$GLOBALS\s*\[|\$this->pdo|self::)\s*=\s*$')
ESCAPES_BY_HAND_RE = re.compile(r'\b(sanitize|addslashes)\s*\(')
PDO_HARNESS_RE = re.compile(r'(^|/)(tests?|install)/|(^|/)setup_check\.php$|(^|/)scripts/[^/]*(probe|test)[^/]*\.php$')
CLI_GUARD_RE = re.compile(r"PHP_SAPI|php_sapi_name\s*\(|\$argv|STDIN|defined\(\s*['\"]STDIN", re.I)
DENY_RE = re.compile(r'Require\s+all\s+denied|Deny\s+from\s+all', re.I)
SECRETS = [
    ('private key', re.compile(r'-----BEGIN (?:RSA |EC |OPENSSH |DSA )?PRIVATE KEY-----\s*\n[A-Za-z0-9+/=]{40,}')),
    ('AWS access key', re.compile(r'\bAKIA[0-9A-Z]{16}\b')),
    ('Stripe live key', re.compile(r'\b[sr]k_live_[0-9A-Za-z]{16,}')),
    ('GitHub token', re.compile(r'\bgh[pousr]_[0-9A-Za-z]{30,}')),
    ('nokemo/admin API key', re.compile(r'\bwn_sk_[0-9A-Za-z]{20,}')),
    ('Anthropic key', re.compile(r'\bsk-ant-[0-9A-Za-z_-]{20,}')),
    ('password in config', re.compile(r"""(?i)\$(?:db_?pass(?:word)?|password)\s*=\s*['"][^'"$]{6,}['"]""")),
]
SECRET_SKIP = re.compile(r'\.(example|sample|dist|md|lock)$|\.(example|sample|dist)\.|/(docs?|tests?|fixtures?)/|-example\.', re.I)
WEAK_SECRETS = {'password in config'}  # a candidate for the agent passes, not a HIGH on its own
TMP_NAME_RE = re.compile(r"\$_FILES\s*\[[^\]]+\]\s*\[\s*['\"]tmp_name['\"]\s*\]")
# Task #2979 account-takeover patterns, so they can't come back:
#  1 a session started with PHP's default cookie (no SameSite/HttpOnly/Secure), or a bootstrap that starts a
#    session and dispatches actions without core's wn_csrf_guard();
#  2 request input pasted into a flash/error message (rendered as a toast), or a showToast that inserts its
#    message as HTML with no escaping;
#  3 an action that writes user.email on the session alone (no confirm step, no admin edit, not anonymising);
#  4 an emailed link built from the Host header (use core wn_public_origin()).
SESSION_START_RE = re.compile(r'\bsession_start\s*\(')
COOKIE_FLAGS_RE = re.compile(r'samesite|session_set_cookie_params|wn_session_|wn_harden_session_cookie|init_session_storage|(require|include)\w*\s*\(?[^;]*common', re.I)
BOOTSTRAP_RE = re.compile(r'(^|/)include/common(_api)?\.php$')
FLASH_RE = re.compile(r"""\$_SESSION\s*\[\s*['"](error|success|warning|info)\w*['"]\s*\]\s*\.?=|\$errs\s*\[[^\]]*\]\s*=""")
FLASH_REQ_RE = re.compile(r"""\.\s*(\w+\s*\(\s*)*(\(string\)\s*)?\$_(GET|POST|REQUEST)\b|\$_(GET|POST|REQUEST)\s*\[[^\]]*\]\s*\)*\s*\.""")
FLASH_SAFE_RE = re.compile(r'\b(h|htmlspecialchars|htmlentities|intval)\s*\(|\(int\)')
EMAIL_WRITE_RE = re.compile(r"""UPDATE\s+`?user`?\s+SET\b[^;]*?\bemail\s*=""", re.I | re.S)
EMAIL_WRITE_OK_RE = re.compile(r'is_confirmed|anonym|wn_protected_account|is_admin|gdpr|erase', re.I)
MAIL_SEND_RE = re.compile(r'\b(queue_email|send_email|wn_send_\w*mail|wn_queue_\w*|sendmail|mail)\s*\(|->send\s*\(|PHPMailer')
TOAST_DEF_RE = re.compile(r'function\s+showToast\b|showToast\s*[:=]\s*function')
TOAST_ESC_RE = re.compile(r'function\s+esc\w*\s*\(|escapeHtml|textContent|createTextNode|opts\.html')
# Task #2980 item 7: a web root (core, child-app, every app; not a mounted sub-admin, which inherits the app's
# headers) sends HSTS on https and a baseline CSP that forbids framing, <base> hijack and plugins.
HSTS_RE = re.compile(r'^\s*Header\s+(always\s+)?set\s+Strict-Transport-Security\s+"[^"]*max-age=\d{7,}', re.I | re.M)
CSP_RE = re.compile(r'^\s*Header\s+(always\s+)?set\s+Content-Security-Policy\s+"([^"]*)"', re.I | re.M)
CSP_NEEDS = ("frame-ancestors 'self'", "base-uri 'self'", "object-src 'none'")


def walk(root, exts):
    for d, dirs, files in os.walk(root):
        dirs[:] = [x for x in dirs if x not in SKIP_DIRS]
        for f in files:
            if not exts or os.path.splitext(f)[1].lower() in exts:
                yield os.path.join(d, f)


def read(p):
    try:
        return open(p, encoding='utf-8', errors='replace').read()
    except OSError:
        return ''


def files_granted(htaccess, fname):
    """A <Files>/<FilesMatch> block that grants fname re-opens it inside a denied dir (task #2972)."""
    for m in re.finditer(r'<(Files|FilesMatch)\s+"?([^">]+)"?\s*>(.*?)</\1\s*>', read(htaccess), re.S | re.I):
        if not re.search(r'Require\s+all\s+granted|Allow\s+from\s+all', m.group(3), re.I):
            continue
        try:
            if (m.group(2) == fname) if m.group(1).lower() == 'files' else re.search(m.group(2), fname):
                return True
        except re.error:
            pass
    return False


def denied(root, rel_dir, fname=None):
    """A dir is denied when an .htaccess in it or any parent up to the repo root denies all
    (and, given fname, no <Files> block on the way re-grants that file)."""
    parts = rel_dir.split('/') if rel_dir else []
    for i in range(len(parts), -1, -1):
        h = os.path.join(root, *parts[:i], '.htaccess')
        if fname and os.path.exists(h) and files_granted(h, fname):
            return False
        # A deny inside <Files>/<FilesMatch>/<If> guards one file (config.php), not the directory.
        body = re.sub(r'<(Files|FilesMatch|If|Limit|LimitExcept)\b.*?</\1\s*>', '', read(h), flags=re.S | re.I) \
            if os.path.exists(h) else ''
        if DENY_RE.search(body):
            return True
        # Root-style denies: RewriteRule ^(include|scripts|tools|tests)(/|$) - [F] / RedirectMatch 403|404.
        rest = '/'.join(parts[i:]) + '/'
        for m in re.finditer(r'^\s*(?:RewriteRule\s+(\S+)\s+-\s+\[[^\]]*\b[FG]\b|RedirectMatch\s+(?:403|404|gone)\s+(\S+))',
                             body, re.M | re.I):
            rx = (m.group(1) or m.group(2)).strip('"')
            try:
                if re.match(rx, rest) or re.match(rx, '/' + rest):
                    return True
            except re.error:
                pass
    return False


def static_scan(root):
    out = []
    rel = lambda p: os.path.relpath(p, root)

    def add(pattern, sev, p, line, text):
        out.append({'pattern': pattern, 'severity': sev, 'file': rel(p), 'line': line, 'text': text.strip()[:200]})

    # SQL: request input reaching raw SQL text (sql-taint.php HIGH = taken from request input in the function).
    p = subprocess.run(['php', os.path.join(HERE, 'sql-taint.php'), root], capture_output=True, text=True, timeout=900)
    if p.returncode:
        raise RuntimeError('sql-taint.php failed: ' + p.stderr.strip()[-200:])
    for ln in p.stdout.splitlines():
        f = ln.split('\t')
        if len(f) >= 5 and f[0] == 'HIGH':
            path, _, line = f[1].rpartition(':')
            out.append({'pattern': 'sql-request-input-in-raw-sql', 'severity': HIGH, 'file': path,
                        'line': int(line or 0), 'text': f'{f[4][:170]} [{f[3]}]'})

    for path in walk(root, {'.php', '.phtml', '.inc'}):
        src = read(path)
        r = rel(path)
        top = r.split('/')[0]
        lines = src.splitlines()
        for i, l in enumerate(lines, 1):
            s = l.lstrip()
            if s.startswith(('//', '*', '#')):
                continue
            m = SHELL_RE.search(l)
            if m and '$' in m.group(2) and 'escapeshellarg' not in m.group(2) and 'escapeshellcmd' not in m.group(2) \
                    and not re.match(r'\s*\[', m.group(2)):
                if REQ_RE.search(m.group(2)):
                    add('shell-request-input', HIGH, path, i, l)
                elif not re.search(r'escapeshellarg', '\n'.join(lines[max(0, i - 6):i])):
                    add('shell-dynamic-unescaped', MED, path, i, l)
            m = INCLUDE_RE.search(l)
            if m and REQ_RE.search(TMP_NAME_RE.sub('', m.group(2))) and 'basename(' not in m.group(2):
                add('file-path-from-request', HIGH, path, i, l)
            if LIKE_RE.search(l) and not LIKE_ESC_RE.search('\n'.join(lines[max(0, i - 6):i + 1])):
                add('like-wildcards-unescaped', MED, path, i, l)
            if SESSION_START_RE.search(l) and not COOKIE_FLAGS_RE.search('\n'.join(lines[max(0, i - 40):i])) \
                    and not PDO_HARNESS_RE.search(r) and not re.search(r'(^|/)include/actions/', r):
                add('session-default-cookie-flags', MED, path, i, l)
            m = FLASH_RE.search(l)
            if m and FLASH_REQ_RE.search(l[m.end():]) and not FLASH_SAFE_RE.search(l[m.end():]):
                add('flash-message-request-input', HIGH, path, i, l)
            if 'HTTP_HOST' in l and re.search(r'://', '\n'.join(lines[max(0, i - 2):i + 2])) and MAIL_SEND_RE.search(src):
                add('email-link-from-host-header', HIGH if re.search(r'token|reset|confirm|verify|hash', src, re.I) else MED,
                    path, i, l)
        if BOOTSTRAP_RE.search(r) and SESSION_START_RE.search(src) and re.search(r'actions', src) \
                and 'wn_csrf_guard' not in src:
            add('bootstrap-without-csrf-guard', HIGH, path, 1, f'{r} starts a session and runs actions without wn_csrf_guard()')
        if re.search(r'(^|/)include/actions/', r):
            for m in EMAIL_WRITE_RE.finditer(src):
                ln = src.count('\n', 0, m.start()) + 1
                if not EMAIL_WRITE_OK_RE.search('\n'.join(lines[max(0, ln - 40):ln + 2])):
                    add('email-change-without-confirmation', HIGH, path, ln, lines[ln - 1])
        for m in BIND_RE.finditer(src):
            stmt = src[m.start():src.find(';', m.end()) + 1]
            if re.search(r'\?', stmt):
                add('sanitize-and-bind-double-escape', MED, path, src.count('\n', 0, m.start()) + 1, stmt.split('\n')[0])
        for m in PDO_RE.finditer(src):
            win = src[max(0, m.start() - 1500):m.end() + 1500]
            ln = src.count('\n', 0, m.start()) + 1
            before = src[src.rfind('\n', 0, m.start()) + 1:m.start()]
            # Skip: test/probe/installer harnesses (installers are #2971), sqlite, and 'new PDO(' as text.
            if PDO_HARNESS_RE.search(r) or 'sqlite:' in src[m.end():m.end() + 80] \
                    or before.count("'") % 2 or before.count('"') % 2 or re.match(r'\s*(\*|//|#)', before):
                continue
            if 'utf8mb4' not in win:
                add('pdo-without-utf8mb4', MED, path, ln, lines[ln - 1])
            if 'NO_BACKSLASH_ESCAPES' not in win and 'sql_mode' not in win \
                    and (PDO_SHARED_RE.search(before.rstrip() + ' ') or ESCAPES_BY_HAND_RE.search(src)):
                add('pdo-without-sql-mode-pin', MED, path, ln, lines[ln - 1])
        # Web exposure: deployed non-page dirs and installers.
        if top in ('scripts', 'tools', 'tests', 'test', 'bin', 'cli') and not denied(root, os.path.dirname(r)) \
                and not CLI_GUARD_RE.search(src[:3000]):
            add('web-reachable-script', HIGH, path, 1, f'{r} has no CLI guard and no .htaccess deny')
        if re.search(r'(^|/)(install|installer|setup)(/|\.php$)', r) \
                and not denied(root, os.path.dirname(r), os.path.basename(r)) \
                and not CLI_GUARD_RE.search(src[:3000]):
            add('web-installer-reachable', HIGH, path, 1, f'{r} is a web installer not denied by a static .htaccess')
    for path in walk(root, {'.js'}):
        if path.endswith('.min.js'):
            continue
        src = read(path)
        if TOAST_DEF_RE.search(src) and re.search(r'insertAdjacentHTML|innerHTML', src) and not TOAST_ESC_RE.search(src):
            ln = src.count('\n', 0, TOAST_DEF_RE.search(src).start()) + 1
            add('toast-inserts-unescaped-html', HIGH, path, ln, f'{rel(path)} showToast inserts its message as HTML unescaped')
    for path in walk(root, set()):
        r = rel(path)
        if SECRET_SKIP.search('/' + r) or os.path.getsize(path) > 2_000_000:
            continue
        src = read(path)
        for kind, rx in SECRETS:
            m = rx.search(src)
            if m:  # name file + kind only, never the value
                add('secret-committed', MED if kind in WEAK_SECRETS else HIGH, path, src.count('\n', 0, m.start()) + 1, f'{kind} in {r}')
    if os.path.exists(os.path.join(root, 'auth', 'login.php')) and not os.path.exists(os.path.join(root, 'subadmin.json')):
        ht = os.path.join(root, '.htaccess')
        src = read(ht) if os.path.exists(ht) else ''
        if not HSTS_RE.search(src):
            add('htaccess-without-hsts', HIGH, ht, 1, '.htaccess does not set Strict-Transport-Security (max-age >= 1 year) on https')
        csp = ' '.join(m.group(2) for m in CSP_RE.finditer(src))
        missing = [d for d in CSP_NEEDS if d not in csp]
        if missing:
            add('htaccess-without-baseline-csp', HIGH, ht, 1, '.htaccess Content-Security-Policy lacks ' + '; '.join(missing))
    # Request input in a dir .htaccess denies (scripts/, tests/) is CLI code: a candidate, not a HIGH.
    for f in out:
        if f['severity'] == HIGH and f['pattern'] in REQUEST_PATTERNS and denied(root, os.path.dirname(f['file'])):
            f['severity'] = MED
    return out


REQUEST_PATTERNS = {'sql-request-input-in-raw-sql', 'shell-request-input', 'file-path-from-request'}


def fkey(f, repo):
    norm = re.sub(r'\s+', ' ', f['text']).strip()
    return f"{f['pattern']}|{repo}|{f['file']}|{hashlib.sha1(norm.encode()).hexdigest()[:12]}"


# ── canary ─────────────────────────────────────────────────────────────────────────────────────

CANARY_EXPECT = {'sql-request-input-in-raw-sql', 'shell-request-input', 'file-path-from-request',
                 'like-wildcards-unescaped', 'sanitize-and-bind-double-escape', 'pdo-without-utf8mb4',
                 'pdo-without-sql-mode-pin', 'web-reachable-script', 'web-installer-reachable', 'secret-committed',
                 'session-default-cookie-flags', 'flash-message-request-input', 'email-link-from-host-header',
                 'bootstrap-without-csrf-guard', 'email-change-without-confirmation', 'toast-inserts-unescaped-html'}


def plant_canary():
    d = tempfile.mkdtemp(prefix='code-audit-canary-')
    files = {
        'include/actions/canaryActions.php': (
            "<?php\nfunction canary_lookup() {\n    $id = $_GET['id'];\n"
            "    return db_query(\"SELECT * FROM user WHERE user_id = '$id'\");\n}\n"
            "exec('convert ' . $_POST['file']);\ninclude $_GET['page'] . '.php';\n"
            "child_db_query_prepared(\"UPDATE t SET a = ? WHERE b = 1\", [sanitize($_POST['a'], SQL)]);\n"
            "child_db_query_prepared(\"SELECT * FROM t WHERE n LIKE ?\", ['%' . $q . '%']);\n"),
        'include/db.php': "<?php\n$db = new PDO($dsn, $user, $pass);\n",
        'tools/rebuild.php': "<?php\nrebuild_everything();\n",
        'install/index.php': "<?php\nrun_installer();\n",
        'config/keys.txt': 'AKIA' + 'Q' * 16 + '\n',
        'include/common.php': "<?php\nsession_start();\nforeach (glob(__DIR__ . '/actions/*.php') as $f) include $f;\n",
        'include/actions/memberActions/profileActions.php': (
            "<?php\n$_SESSION['error'] = 'Unknown scope ' . $_POST['scopes'];\n"
            "db_query(\"UPDATE user SET email = '$s_email' WHERE user_id = '$uid'\");\n"),
        'include/common/mailFunctions.php': (
            "<?php\n$link = 'https://' . $_SERVER['HTTP_HOST'] . '/auth/reset.php?token=' . $token;\n"
            "queue_email($to, 'Reset', $link);\n"),
        'assets/js/toast.js': "function showToast(message, type) {\n  c.insertAdjacentHTML('beforeend', '<div>' + message + '</div>');\n}\n",
        'include/upload.php': "<?php\nmove_uploaded_file($_FILES['f']['tmp_name'], $dir . '/' . $_FILES['f']['name']);\n",
    }
    for rel, body in files.items():
        os.makedirs(os.path.join(d, os.path.dirname(rel)), exist_ok=True)
        open(os.path.join(d, rel), 'w').write(body)
    return d


# ── repos ──────────────────────────────────────────────────────────────────────────────────────

def scope(cfg):
    apps = json.load(open(APPS_JSON)).get('apps', [])
    app_of = {a['repo']: a.get('app_id') for a in apps if a.get('repo')}
    repos = sorted((set(app_of) | set(cfg['extra_repos'])) - set(cfg.get('skip_repos', [])))
    return repos, app_of


def sync(repo):
    """Shallow mirror (depth 50, so a day's diff is available) in ~/.cache. Returns (dir, head sha)."""
    d = os.path.join(CACHE, 'src', repo.replace('/', '__'))
    url = f'https://github.com/{repo}.git'
    if os.path.isdir(os.path.join(d, '.git')):
        subprocess.run(['git', '-C', d, 'fetch', '-q', '--depth', '50', 'origin', 'HEAD'], check=True, timeout=300,
                       capture_output=True)
        subprocess.run(['git', '-C', d, 'reset', '-q', '--hard', 'FETCH_HEAD'], check=True, timeout=120, capture_output=True)
    else:
        os.makedirs(os.path.dirname(d), exist_ok=True)
        subprocess.run(['gh', 'repo', 'clone', repo, d, '--', '-q', '--depth', '50'], check=True, timeout=600,
                       capture_output=True)
    sha = subprocess.run(['git', '-C', d, 'rev-parse', 'HEAD'], capture_output=True, text=True).stdout.strip()
    return d, sha


# ── agent passes (claude -p on MAX) ────────────────────────────────────────────────────────────

LENSES = [
    ('injection', 'Injection / data flow. Trace every entry point (web actions in include/actions, api/, MCP tools, '
     'webhooks, OAuth/SAML callbacks, public pages such as funnels and lead forms) to its SQL, shell calls and file '
     'paths. Second-order data (values read back from the DB or stored JSON keys) counts. sanitize() is addslashes: '
     'its output must be inside quotes; identifiers (columns, tables, ORDER BY) must come from a fixed list or '
     '^[a-z_][a-z0-9_]*$; sanitize() + a bound ? double-escapes; LIKE must escape % and _.'),
    ('access', 'Access control. Missing auth guards, missing ownership checks (IDOR on ids such as did, funnel_id, '
     'person ids, task ids), admin-only actions reachable by ordinary users, API-key scope checks '
     '(require_*_scope) missing or wrong, CSRF on state-changing POSTs.'),
    ('exposure', 'Exposure / config. What is web-reachable vs denied by .htaccess, scripts without a CLI guard, web '
     'installers, debug endpoints and phpinfo, secrets committed (name the file and kind ONLY, never the value), every '
     'new PDO having charset=utf8mb4 and the NO_BACKSLASH_ESCAPES strip, cookie/session flags, security headers.'),
]
OUT_SPEC = ('Reply with ONE JSON object and nothing else: {"findings":[{"pattern":"short-kebab-case name of the '
            'PATTERN (reusable across repos)","severity":"HIGH|MEDIUM|LOW","file":"path","line":N,"why":"one sentence: '
            'input -> sink"}],"false_positives":["file:line why it is safe"],"clean_areas":["area you checked and '
            'found clean"]}. Only real, reachable issues; read the code, do not guess.')


def quota_ok(limit):
    try:
        p = subprocess.run([sys.executable, QUOTA_CHECK], capture_output=True, text=True, timeout=60)
        u = json.loads(p.stdout.strip().splitlines()[-1]).get('utilization_5h')
    except Exception as e:  # no reading = don't spend
        log('quota probe failed:', e)
        return False
    return isinstance(u, (int, float)) and u < limit


def run_claude(prompt, cwd):
    nvm = sorted(glob.glob(os.path.expanduser('~/.nvm/versions/node/v*/bin')), reverse=True)
    env = {k: v for k, v in os.environ.items() if k != 'ANTHROPIC_API_KEY'}  # MAX, never metered
    env['PATH'] = ':'.join(nvm + [env.get('PATH', '')])
    tools = 'Read,Grep,Glob'
    try:
        p = subprocess.run(['claude', '-p', '--tools', tools, '--allowedTools', tools], input=prompt,
                           capture_output=True, text=True, env=env, timeout=1500, cwd=cwd)
    except (OSError, subprocess.TimeoutExpired) as e:
        return None, False, str(e)[:120]
    out = (p.stdout or '') + (p.stderr or '')
    if re.search(r'usage limit|rate limit|quota exceed|usage_limit|rate_limit_error', out, re.I):
        return None, True, 'quota'
    m = re.search(r'\{.*\}', p.stdout or '', re.S)
    try:
        return (json.loads(m.group(0)) if m else None), False, '' if m else 'no JSON'
    except ValueError:
        return None, False, 'bad JSON'


def agent_passes(d, repo, files, static_found, budget):
    """Passes 2-5 on one repo. files = changed paths (diff run) or None (deep). Returns (confirmed, calls, err)."""
    where = ('Focus on these files changed since the last audit (follow their callers/callees as needed):\n'
             + '\n'.join(files[:200])) if files else 'Deep pass: the whole repository.'
    prior = [{'pass': 'static', 'findings': static_found[:60]}]
    found, fps, clean, calls = [], [], [], 0
    for name, lens in LENSES:
        if calls >= budget:
            return [], calls, 'budget'
        res, quota, err = run_claude(
            f'You are pass "{name}" of a multi-pass security audit of the PHP repo {repo} (your cwd). Static analysis '
            f'only; never contact any host.\n{lens}\n{where}\n\nEarlier passes (hunt for what they MISSED; do not '
            f'repeat them):\n{json.dumps(prior)[:12000]}\n\n{OUT_SPEC}', d)
        calls += 1
        if quota:
            return [], calls, 'quota'
        if res is None:
            return [], calls, f'{name}: {err}'
        for f in res.get('findings') or []:
            f['pass'] = name
            found.append(f)
        fps += res.get('false_positives') or []
        clean += res.get('clean_areas') or []
        prior.append({'pass': name, 'findings': res.get('findings') or [], 'false_positives': res.get('false_positives') or []})
    if calls >= budget:
        return [], calls, 'budget'
    res, quota, err = run_claude(
        f'You are pass "adversarial" (the last) of a security audit of the PHP repo {repo} (your cwd). Static only.\n'
        f'1) VERIFY each finding below by reading the code: keep only those that are real and reachable.\n'
        f'2) HUNT in the areas the earlier passes called clean or false positive: {json.dumps(clean + fps)[:6000]}\n'
        f'{where}\n\nFindings to verify:\n{json.dumps(found)[:16000]}\n\n'
        'Reply with ONE JSON object: {"confirmed":[the verified findings, same fields],"new":[findings you found '
        'yourself, same fields]}.', d)
    calls += 1
    if quota:
        return [], calls, 'quota'
    if res is None:
        return [], calls, f'adversarial: {err}'
    out = []
    for f in (res.get('confirmed') or []) + (res.get('new') or []):
        if f.get('file') and f.get('pattern'):
            out.append({'pattern': re.sub(r'[^a-z0-9-]+', '-', str(f['pattern']).lower()).strip('-')[:60],
                        'severity': str(f.get('severity', MED)).upper(), 'file': str(f['file']),
                        'line': int(f.get('line') or 0), 'text': str(f.get('why', ''))[:200], 'via': 'agent'})
    return out, calls, ''


# ── main ───────────────────────────────────────────────────────────────────────────────────────

def ci_mode(args):
    found = static_scan(os.path.abspath(args.ci))
    base = set(json.load(open(args.baseline)).get('accepted', [])) if args.baseline and os.path.exists(args.baseline) else set()
    repo = args.repo or os.path.basename(os.path.abspath(args.ci))
    new_high = 0
    for f in found:
        k = fkey(f, repo)
        flag = 'accepted' if k in base else ('NEW' if f['severity'] == HIGH else 'new')
        new_high += flag == 'NEW'
        print(f"{f['severity']}\t{flag}\t{f['pattern']}\t{f['file']}:{f['line']}\t{f['text'][:120]}")
    print(f'{len(found)} findings, {new_high} new HIGH (not in baseline)')
    return 1 if new_high else 0


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--dry-run', action='store_true')
    ap.add_argument('--no-agents', action='store_true')
    ap.add_argument('--ci')
    ap.add_argument('--baseline')
    ap.add_argument('--repo')
    ap.add_argument('--print-keys')
    args = ap.parse_args()
    if args.ci:
        return ci_mode(args)
    if args.print_keys:
        repo = args.repo or os.path.basename(os.path.abspath(args.print_keys))
        print(json.dumps({'accepted': sorted(fkey(f, repo) for f in static_scan(os.path.abspath(args.print_keys)))}, indent=1))
        return 0

    t0 = time.time()
    cfg = json.load(open(CONFIG))
    state = json.load(open(STATE)) if os.path.exists(STATE) else {}
    filed = state.setdefault('filed', {})        # "pattern|repo" -> task_id
    seen = state.setdefault('seen', {})          # finding key -> first seen
    heads = state.setdefault('heads', {})        # repo -> sha at last run
    baseline = set(cfg.get('accepted', []))
    passes = []

    def pas(name, ok, canary=None, detail=''):
        p = {'name': name, 'ok': bool(ok), 'detail': detail}
        if canary is not None:
            p['canary'] = bool(canary)
        passes.append(p)
        log(f'pass {name}: {"ok" if ok else "FAILED"} {detail}')

    # Canary first.
    cdir = plant_canary()
    try:
        got = {f['pattern'] for f in static_scan(cdir)}
        missed = sorted(CANARY_EXPECT - got)
    except Exception as e:
        missed = ['scanner error: ' + str(e)[:120]]
    finally:
        shutil.rmtree(cdir, ignore_errors=True)
    static_ok = not missed

    repos, app_of = scope(cfg)
    findings, sync_fail, synced = [], [], {}
    for r in repos:
        try:
            synced[r] = sync(r)
        except Exception as e:
            sync_fail.append(f'{r}: {str(e)[:80]}')
            continue
        try:
            for f in static_scan(synced[r][0]):
                f['repo'] = r
                findings.append(f)
        except Exception as e:
            sync_fail.append(f'{r}: scan {str(e)[:80]}')
    pas('1-static', static_ok and not sync_fail, static_ok,
        f'{len(synced)}/{len(repos)} repos, {len(findings)} findings'
        + (f'; canary MISSED {", ".join(missed)}' if missed else '')
        + (f'; failed: {"; ".join(sync_fail[:5])}' if sync_fail else ''))

    # Agent passes 2-5: changed repos (diff) + DEEP_PER_DAY in rotation (deep), within the call budget.
    if not args.no_agents and cfg.get('agent_passes', True):
        if not quota_ok(cfg.get('quota_max', 0.7)):
            pas('2-5-agents', False, None, 'skipped: MAX 5h window busy or unreadable (retried tomorrow)')
        else:
            order = sorted(synced)
            rot = state.get('rotation', 0) % max(1, len(order))
            deep = [order[(rot + i) % len(order)] for i in range(min(cfg.get('deep_per_day', 3), len(order)))]
            work = [(r, None) for r in deep]
            for r in order:
                if r in deep or heads.get(r) in (None, synced[r][1]):
                    continue
                p = subprocess.run(['git', '-C', synced[r][0], 'diff', '--name-only', heads[r], 'HEAD'],
                                   capture_output=True, text=True)
                ch = [x for x in p.stdout.splitlines() if x.endswith('.php')] if p.returncode == 0 else None
                if p.returncode != 0 or ch:
                    work.append((r, ch))  # unreachable old sha (force push / >50 commits) = deep
            budget, used, errs, nconf = cfg.get('max_agent_calls', 40), 0, [], 0
            for r, ch in work:
                if used + 4 > budget:
                    errs.append(f'{r}: over budget, next run')
                    continue
                conf, calls, err = agent_passes(synced[r][0], r, ch, [f for f in findings if f['repo'] == r], budget - used)
                used += calls
                if err:
                    errs.append(f'{r}: {err}')
                    if err == 'quota':
                        break
                for f in conf:
                    f['repo'] = r
                    findings.append(f)
                nconf += len(conf)
            state['rotation'] = rot + len(deep)
            pas('2-5-agents', not errs, None, f'{len(work)} repos ({len(deep)} deep), {used} calls, {nconf} confirmed'
                + (f'; {"; ".join(errs[:4])}' if errs else ''))

    # Group by pattern; dedupe per (pattern, repo); accepted baseline never files.
    by_pattern, by_repo = {}, {}
    for f in findings:
        k = fkey(f, f['repo'])
        if k in baseline:
            continue
        seen.setdefault(k, int(time.time()))
        by_pattern.setdefault(f['pattern'], []).append(f)
    n_filed, open_patterns = 0, []
    sev_rank = {HIGH: 0, MED: 1}
    for pat, fs in sorted(by_pattern.items()):
        repos_hit = sorted({f['repo'] for f in fs})
        sev = min((f['severity'] for f in fs), key=lambda s: sev_rank.get(s, 2))
        new_repos = [r for r in repos_hit if f'{pat}|{r}' not in filed]
        for r in new_repos:
            by_repo[r] = by_repo.get(r, 0) + sum(1 for f in fs if f['repo'] == r)
        tid = next((filed[f'{pat}|{r}'] for r in repos_hit if filed.get(f'{pat}|{r}')), None)
        # Static MEDIUM checks are candidates for the agent passes; they file only once an agent confirms.
        fileable = [f for f in fs if f['repo'] in new_repos and (f['severity'] == HIGH or f.get('via') == 'agent')]
        if fileable and static_ok and not args.dry_run:
            rs = sorted({f['repo'] for f in fileable})
            lines = '\n'.join(f"- {f['repo']} {f['file']}:{f['line']} — {f['text']}" for f in fileable[:80])
            title = f'Security sweep: {pat} — {len(fileable)} instances in {len(rs)} repos (code audit)'[:240]
            desc = (f'Daily code audit (task #2970) found NEW instances of pattern `{pat}` ({sev}).\n\n{lines}\n\n'
                    'SWEEP, DON\'T SPOT-FIX (owner 2026-12-11): this is a PATTERN. Search EVERY repo in scope '
                    '(wave-networks-core, child-app, every app in APPS.json, the sub-admins, control-panel when it '
                    'applies) for the same pattern and fix all instances in one change set: source first '
                    '(child-app / core), then every app. Report "pattern X: N instances in M repos, all fixed". '
                    'A finding that is a false positive: add its key to openclaw-ops config/code-audit.json '
                    '"accepted" with a one-line reason instead of changing code.')
            params = dict(title=title, description=desc, priority='high' if sev == HIGH else 'medium',
                          created_by='code-audit')
            if len(rs) == 1 and app_of.get(rs[0]):
                params['app_id'] = str(app_of[rs[0]])
            try:
                r = nokemo('mcpCreateTask', **params)
                tid = int(r.get('task_id') or (r.get('task') or {}).get('task_id') or 0) or None
                for x in rs:
                    filed[f'{pat}|{x}'] = tid
                n_filed += 1
            except Exception as e:
                log('task filing failed:', pat, e)
        elif fileable and args.dry_run:
            log(f'  DRY would file {pat}: {len(fileable)} in {len(set(f["repo"] for f in fileable))} repos')
        open_patterns.append({'pattern': pat, 'severity': sev, 'instances': len(fs), 'repos': repos_hit, 'task_id': tid})
    # Swept = a pattern we filed that no longer has any instance anywhere.
    live = {p['pattern'] for p in open_patterns}
    swept = sorted({k.split('|')[0] for k in filed} - live)

    for r, (_, sha) in synced.items():
        heads[r] = sha
    status = {'run_at': int(time.time()), 'node': socket.gethostname(), 'duration_s': int(time.time() - t0),
              'repos_scanned': len(synced), 'passes': passes, 'by_repo': by_repo,
              'open_patterns': sorted(open_patterns, key=lambda p: (sev_rank.get(p['severity'], 2), -p['instances']))[:150],
              'swept_patterns': swept[:100], 'filed': n_filed}
    if args.dry_run:
        for p in status['open_patterns']:
            log(f"  {p['severity']:6} {p['pattern']}: {p['instances']} in {', '.join(p['repos'])}")
    else:
        os.makedirs(os.path.dirname(STATE), exist_ok=True)
        json.dump(state, open(STATE + '.tmp', 'w'), indent=1)
        os.replace(STATE + '.tmp', STATE)
        try:
            r = nokemo('codeAuditReport', status=json.dumps(status))
            if not (isinstance(r, dict) and r.get('stored')):
                raise RuntimeError('nokemo did not confirm it stored the status (codeAuditReport not deployed?)')
        except Exception as e:
            log('report to nokemo failed:', e)
    log(f'done: {len(findings)} findings, {len(open_patterns)} patterns, {n_filed} filed')
    return 1 if any(not p['ok'] for p in passes if p['name'] == '1-static') else 0


if __name__ == '__main__':
    sys.exit(main())
