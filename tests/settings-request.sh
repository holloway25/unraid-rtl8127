#!/bin/bash
# Run only inside the private Unraid integration root before creating a simulated NIC.
# Exercise PHP's real POST parser, Unraid local_prepend.php and the Settings template.
set -euo pipefail
cd /usr/local/emhttp
test -f /tmp/updates.php
test -f /tmp/fixture-curl
mkdir -p /var/run /var/tmp /var/lib/php
printf 'csrf_token="fixture"\nNAME="Lab"\nregBuildTime="1795257600"\n' >state/var.ini
touch state/network.ini /var/tmp/unRAIDServer.txt
export SCRIPT_FILENAME=/usr/local/emhttp/webGui/template.php SCRIPT_NAME=/webGui/template.php
export DOCUMENT_ROOT=/usr/local/emhttp REDIRECT_STATUS=200 HTTP_HOST=localhost REQUEST_URI=/Settings/RTL8127
export SERVER_PROTOCOL=HTTP/1.1 SERVER_NAME=localhost SERVER_PORT=80
flag=/boot/config/plugins/unraid-rtl8127/auto-plugin
output=/tmp/settings-response
request() {
  local body=$1 method=GET
  if [[ -n $body ]]; then method=POST; fi
  printf %s "$body" | REQUEST_METHOD="$method" CONTENT_TYPE=application/x-www-form-urlencoded \
    CONTENT_LENGTH="${#body}" php-cgi >"$output" 2>/tmp/settings-stderr
}
verify() {
  local checked=false next=auto-on
  if [[ $1 == on ]]; then
    checked=true next=auto-off
    test -f "$flag"
  else
    test ! -e "$flag"
  fi
  grep -q "role=\"switch\" name=\"rtl_action\" value=\"$next\"" "$output"
  grep -q "aria-checked=\"$checked\" aria-labelledby=\"rtl8127-auto-label\"" "$output"
  grep -q 'name="csrf_token" value="fixture"' "$output"
  grep -q 'name="rtl_csrf_token" value="fixture"' "$output"
}
start=off
other=on
if [[ $MODE == signed ]]; then start=on; other=off; fi
request ''
verify "$start"
for bad in '' 'csrf_token=stale&'; do
  request "${bad}rtl_csrf_token=fixture&rtl_action=auto-$other"
  grep -q '^Status: 403' "$output"
  request ''
  verify "$start"
done
for bad in '' 'rtl_csrf_token=stale&'; do
  request "csrf_token=fixture&${bad}rtl_action=auto-$other"
  grep -q 'renew the session' "$output"
  verify "$start"
done
for state in "$other" "$start"; do
  # Dynamix appends a second native token to forms in the browser.
  request "csrf_token=fixture&rtl_csrf_token=fixture&rtl_action=auto-$state&csrf_token=fixture"
  grep -q "Automatic plugin updates are $state\\." "$output"
  verify "$state"
  request ''
  verify "$state"
done
# Start offline. A status reload must neither call the catalog nor rewrite its result.
post='csrf_token=fixture&rtl_csrf_token=fixture&rtl_action='
refresh=/run/unraid-rtl8127/refresh
cp "$refresh" /tmp/before-refresh
request "$post"reload
grep -Eq 'Local status reloaded. No online check was run. · [0-9]{2}:[0-9]{2}:[0-9]{2} UTC' "$output"
grep -q 'Last driver check .*Refresh failed' "$output"
cmp "$refresh" /tmp/before-refresh
request "$post"refresh
grep -q 'data-state="error"' "$output"
grep -q 'Driver check failed.' "$output"
if grep -q 'Driver check completed.' "$output"; then exit 1; fi

# Supply the signed test catalog, then exercise unchanged, single and multiple repairs.
cp /tmp/fixture-curl /usr/bin/curl
request "$post"refresh
grep -q 'data-state="done"' "$output"
grep -Eq 'Driver check completed. No new or repaired Standard driver packages. · [0-9]{2}:[0-9]{2}:[0-9]{2} UTC' "$output"
files=(/boot/config/plugins/unraid-rtl8127/cache/*/?????????.json)
test ${#files[@]} -ge 2
cp "$refresh" /tmp/before-refresh
mv "${files[0]}" /tmp/first-package
request "$post"reload
test ! -e "${files[0]}"
cmp "$refresh" /tmp/before-refresh
request "$post"refresh
grep -q '1 Standard driver package added or repaired.' "$output"
cmp "${files[0]}" /tmp/first-package
mv "${files[0]}" /tmp/first-package
mv "${files[1]}" /tmp/second-package
request "$post"refresh
grep -q '2 Standard driver packages added or repaired.' "$output"
cmp "${files[0]}" /tmp/first-package
cmp "${files[1]}" /tmp/second-package
verify "$start"
mv /usr/bin/curl /tmp/fixture-curl
echo "PASS Settings distinguishes offline reload, failed check, no changes and one or two verified repairs"
test ! -e /boot/config/udev/59-unraid-rtl8127.rules
: > state/var.ini
echo "PASS Unraid CGI and Settings template saved both switch positions across reloads and rejected missing or stale native and plugin tokens"
