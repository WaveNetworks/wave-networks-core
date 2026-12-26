#!/bin/bash
# Run from the admin root after: docker compose -p wnauth -f docker-compose.yml -f tests/auth-hardening-e2e.compose.yml up -d --build
# (on a fresh clone: mkdir -p vendor first, the read-only bind mount needs the mountpoint).
# End-to-end over real HTTP for nokemo task #2980 (auth/login.php, auth/2fa.php, app/):
#   item 1  at most WN_2FA_MAX_TRIES codes per pending sign-in; a used TOTP code is spent;
#           10 wrong passwords lock the account even for the right one
#   item 4  an admin demoted mid-session loses admin on the next request; a deleted
#           account's session is signed out
# Prints PASS/FAIL per check; exit 1 on any FAIL. Leaves login_history for the test user clean.
set -u
# The compose file mounts this checkout: a real config/config.php would point the test at that app's live DB.
[ ! -e config/config.php ] || { echo 'FAIL config/config.php exists: run from a clean clone, never a configured checkout'; exit 1; }
P="docker compose -p wnauth -f docker-compose.yml -f tests/auth-hardening-e2e.compose.yml"
B=http://127.0.0.1:18080/admin
J=$(mktemp -d)
SQL() { $P exec -T db mysql -uroot -pdev_root_password_123 admin_standalone_main -N -e "$1" 2>/dev/null; }
APPPHP() { $P exec -T app php -r "require '/var/www/public_html/admin/include/common_readonly.php'; $1" 2>/dev/null; }
FAILS=0
check() { if [ "$2" = "$3" ]; then echo "PASS $1"; else echo "FAIL $1 (got '$2', want '$3')"; FAILS=$((FAILS+1)); fi; }

curl -s -o /dev/null "$B/auth/login.php"   # first request runs migrations
$P exec -T app php /var/www/public_html/admin/scripts/create_test_user.php >/dev/null 2>&1
EMAIL=test@temporarydemo.com; PW='Correct-Horse-1!'
UID_=$(SQL "SELECT user_id FROM user WHERE email='$EMAIL'")
[ -n "$UID_" ] || { echo "FAIL no test user"; exit 1; }
HASH=$(APPPHP "echo hash_password('$PW');")
SECRET=$(APPPHP "echo totp_instance()->createSecret();")
SEALED=$(APPPHP "echo wn_secret_seal('$SECRET');")
reset_user() {
  SQL "UPDATE user SET password='$HASH', is_confirmed=1, is_admin=0, totp_enabled=$1, totp_secret='$SEALED', totp_last_step=NULL WHERE user_id=$UID_;
       DELETE FROM login_history WHERE user_id IN ($UID_, 0)"
}
code_now() { APPPHP "echo totp_instance()->getCode('$SECRET');"; }
login() { rm -f $J/c; curl -s -c $J/c -b $J/c -o $J/body -w "%{redirect_url}" "$B/auth/login.php" \
  --data-urlencode action=login --data-urlencode "email=$EMAIL" --data-urlencode "password=$1"; }
twofa() { curl -s -L -c $J/c -b $J/c -o $J/body -w "%{url_effective}" "$B/auth/2fa.php" \
  --data-urlencode action=verify2FA --data-urlencode "totp_code=$1"; }
page() { curl -s -c $J/c -b $J/c -o $J/body -w "%{http_code} %{redirect_url}" "$B/$1"; }
said() { grep -o -i "$1" $J/body | head -1; }   # what the last response showed

# ── item 1: TOTP tries per pending sign-in ──
reset_user 1
check "password step goes to 2fa.php" "$(login "$PW" | grep -o '2fa.php')" "2fa.php"
for n in 1 2 3 4; do twofa 000000 >/dev/null; done
check "4 wrong codes: still pending" "$(said 'Invalid authentication code')" "Invalid authentication code"
twofa 000000 >/dev/null
check "5th wrong code drops the pending sign-in" "$(said 'Too many wrong codes')" "Too many wrong codes"
twofa "$(code_now)" >/dev/null
check "right code after the limit: no session" "$(page 'app/index.php?page=dashboard' | grep -o 'login.php' | head -1)" "login.php"

# ── item 1: a used code is spent ──
reset_user 1
C=$(code_now)
login "$PW" >/dev/null; twofa "$C" >/dev/null
check "right code signs in" "$(page 'app/index.php?page=dashboard' | cut -d' ' -f1)" "200"
login "$PW" >/dev/null; twofa "$C" >/dev/null
check "same code replayed: refused" "$(said 'Invalid authentication code')" "Invalid authentication code"

# ── item 1: account lockout on wrong passwords ──
reset_user 0
for n in 1 2 3 4 5 6 7 8 9 10; do login 'Wrong-Horse-9!' >/dev/null; done
login "$PW" >/dev/null
check "11th try with the right password: locked" "$(grep -o -i 'Too many failed sign-in attempts' $J/body | head -1)" "Too many failed sign-in attempts"
check "locked: no session" "$(page 'app/index.php?page=dashboard' | grep -o 'login.php' | head -1)" "login.php"

# ── a remember-me cookie minted before 2FA was turned on must not skip the second factor ──
reset_user 0
rm -f $J/c; curl -s -c $J/c -b $J/c -o $J/body "$B/auth/login.php" --data-urlencode action=login \
  --data-urlencode "email=$EMAIL" --data-urlencode "password=$PW" --data-urlencode remember_me=yes >/dev/null
RM=$(awk '$6=="wn_auto_login"{print $7}' $J/c)
[ -n "$RM" ]; check "remember-me cookie minted" "$?" "0"
remembered() { curl -s -o /dev/null -w "%{http_code} %{redirect_url}" -b "wn_auto_login=$RM" "$B/app/index.php?page=dashboard"; }
check "2FA off: the cookie signs in" "$(remembered | cut -d' ' -f1)" "200"
SQL "UPDATE user SET totp_enabled=1 WHERE user_id=$UID_"
check "2FA on: the old cookie goes to sign-in" "$(remembered | grep -o 'login.php' | head -1)" "login.php"
SQL "UPDATE user SET totp_enabled=0 WHERE user_id=$UID_"
check "and it is spent" "$(remembered | grep -o 'login.php' | head -1)" "login.php"

# ── item 4: demoted mid-session ──
reset_user 0
SQL "UPDATE user SET is_admin=1 WHERE user_id=$UID_"
login "$PW" >/dev/null
check "admin sees Users" "$(page 'app/index.php?page=users' | cut -d' ' -f1)" "200"
SQL "UPDATE user SET is_admin=0 WHERE user_id=$UID_"
check "demoted: Users refused on the next request" "$(page 'app/index.php?page=users' | grep -o 'page=dashboard')" "page=dashboard"

# ── item 4: deleted mid-session (row restored after) ──
reset_user 0
login "$PW" >/dev/null
check "signed in before delete" "$(page 'app/index.php?page=dashboard' | cut -d' ' -f1)" "200"
SQL "UPDATE user SET user_id=user_id+1000000 WHERE user_id=$UID_"
check "deleted: next request goes to sign-in" "$(page 'app/index.php?page=dashboard' | grep -o 'login.php' | head -1)" "login.php"
SQL "UPDATE user SET user_id=$UID_ WHERE user_id=$((UID_+1000000))"

reset_user 0
rm -rf $J
echo "auth-hardening-e2e: $FAILS failed"
[ "$FAILS" -eq 0 ]
