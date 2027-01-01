#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
W=$PWD
[[ $1 =~ ^7\.4\.[0-9]+(-(rc|beta)\.?[0-9]+)?$ && $2 =~ ^(native|signed|catalog)$ ]]
inputs=${BUILD_ROOT:-$W/build}
input="$inputs/$1"
offset=$(python3 - "$input/bzroot" <<'PY'
import sys
data=open(sys.argv[1],'rb').read()
offset,=[i for i in range(0,len(data),512) if data[i:i+4]==bytes.fromhex('28b52ffd')]
print(offset+1)
PY
)
count=$(python3 -c 'import json;print(len(json.load(open("dist/catalog.json"))["records"]))')
d=$(mktemp -d /tmp/rtl-unraid.XXXXXXXX)
[[ $(realpath "$d") == "$d" && $d =~ ^/tmp/rtl-unraid\.[a-zA-Z0-9]{8}$ ]] || exit 1
trap 'rm -rf -- "$d"' EXIT
mkdir "$d/root"
tail -c +"$offset" "$input/bzroot" | zstd -dc | bwrap --unshare-all --ro-bind /usr /usr --symlink usr/bin /bin --symlink usr/lib /lib --symlink usr/lib64 /lib64 --dev /dev --bind "$d/root" /out --chdir /out /usr/bin/cpio --quiet --no-absolute-filenames --no-preserve-owner -id 'bin/*' 'etc/*' 'lib64/*' 'sbin/*' 'var/*'
unsquashfs -processors 4 -no-progress -no-xattrs -d "$d/root/usr" "$input/bzmodules" bin sbin lib64 local/emhttp local/sbin share/zoneinfo >"$d/log"
mkdir -p "$d/root"/{boot/config/plugins,boot/config/plugins-removed,run,tmp/plugins,proc,dev,sys,var/log/plugins,var/local/emhttp}
cp tests/listing.php "$d/root/tmp/"
cp "$input/bzimage" "$d/root/boot/bzimage"
cp "$W/dist/unraid-rtl8127.plg" "$d/root/tmp/"
mkdir -p "$d/root/tmp/old"
cp "$inputs/previous/unraid-rtl8127.plg" "$d/root/tmp/old/"
cp "$W/dist/catalog.json" "$d/root/tmp/"
cat > "$d/root/tmp/notice.php" <<'END'
<?php
namespace RTL8127;
require '/usr/local/emhttp/plugins/unraid-rtl8127/driver.php';
// Only the boot decision is simulated. Exercise the stock notification program.
$test=new class extends Driver {
    function pendingRestart(): ?array { return $this->choose(sha('/boot/bzimage'))[0]; }
};
$test->notifyRestart();
$test->notifyRestart();
check(count(glob($test->run.'/notified-*'))===1,'Notification marker missing');
END
cat > "$d/root/tmp/wget" <<'END'
#!/bin/bash
[[ $* == *"https://raw.githubusercontent.com/holloway25/unraid-rtl8127/main/unraid-rtl8127.plg"* ]] || exit 1
# The newer manager downloads into a temporary manifest before replacing the file.
while (($#)) && [[ $1 != -O ]]; do shift; done
[[ $1 == -O && $2 == /tmp/plugins/* && $2 != *..* ]] || exit 1
cp /tmp/unraid-rtl8127.plg "$2"
END
cat > "$d/root/tmp/curl" <<'END'
#!/bin/bash
case "$*" in
    *"/unraid-rtl8127/main/catalog.json") cat /tmp/catalog.json;;
    *"/unraid-rtl8127/main/unraid-rtl8127.plg") cat /tmp/unraid-rtl8127.plg;;
    *) exit 1;;
esac
END
chmod 755 "$d/root/tmp/"{wget,curl}
# Quoting keeps all variable expansion inside the isolated test root.
# shellcheck disable=SC2016
bwrap --unshare-all --die-with-parent --uid 0 --gid 0 --clearenv --setenv PATH /usr/local/sbin:/usr/sbin:/usr/bin:/sbin:/bin --setenv HOME /root --setenv MODE "$2" --setenv EXPECTED "$count" --bind "$d/root" / --dev /dev --proc /proc --chdir / /bin/bash -ec '
cat /etc/unraid-version
php -v
ls -l /sbin/modinfo /usr/bin/xz /usr/local/sbin/plugin
mkdir -p /etc/cron.d
touch /var/local/emhttp/var.ini
plugin install /tmp/old/unraid-rtl8127.plg
grep "Refresh failed" /run/unraid-rtl8127/refresh
cp /tmp/curl /usr/bin/curl
if [[ $MODE == native ]]; then
  cp /tmp/wget /usr/local/sbin/wget
  plugin check unraid-rtl8127.plg
  plugin update unraid-rtl8127.plg
elif [[ $MODE == signed ]]; then
  echo yes > /boot/config/plugins/unraid-rtl8127/auto-plugin
  php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php scheduled
else
  before=$(find /boot/config/plugins/unraid-rtl8127/cache -type f | wc -l)
  test "$before" -lt "$EXPECTED"
  php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php scheduled
  grep "$((EXPECTED-before)) new" /run/unraid-rtl8127/refresh
  cmp /boot/config/plugins/unraid-rtl8127.plg /tmp/old/unraid-rtl8127.plg
  php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php scheduled
fi
grep "0 new" /run/unraid-rtl8127/refresh
if [[ $MODE != catalog ]]; then cmp /boot/config/plugins/unraid-rtl8127.plg /tmp/unraid-rtl8127.plg; fi
test -L /var/log/plugins/unraid-rtl8127.plg
test ! -e /boot/config/udev/59-unraid-rtl8127.rules
cat /boot/config/plugins/unraid-rtl8127/rtl8127.cron
cat /etc/cron.d/root
php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php status
test -e /run/unraid-rtl8127/refresh
test "$(grep -c scheduled /etc/cron.d/root)" = 1
test "$(find /boot/config/plugins/unraid-rtl8127/cache -type f | wc -l)" = "$EXPECTED"
REQUEST_METHOD=GET php /usr/local/emhttp/plugins/unraid-rtl8127/RTL8127.page | grep "verified locally"
if [[ $MODE != catalog ]]; then
  cmp /boot/config/plugins/unraid-rtl8127/driver.php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php
  REQUEST_METHOD=GET php /usr/local/emhttp/plugins/unraid-rtl8127/RTL8127.page | grep "RTL8127ATF SFP+"
  php /tmp/listing.php
  # A cold install must still work when the download service disappears.
  mv /usr/bin/curl /tmp/fixture-curl
  mv /var/log/plugins/unraid-rtl8127.plg /tmp/previous-registration
  mv /usr/local/emhttp/plugins/unraid-rtl8127 /tmp/previous-app
  mv /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/unraid-rtl8127 /tmp/previous-hook
  mv /run/unraid-rtl8127 /tmp/previous-runtime
  plugin install /boot/config/plugins/unraid-rtl8127.plg
  grep "Refresh failed" /run/unraid-rtl8127/refresh
  test "$(find /boot/config/plugins/unraid-rtl8127/cache -type f | wc -l)" = "$EXPECTED"
  test "$(grep -c scheduled /etc/cron.d/root)" = 1
  php /tmp/listing.php
  mkdir -p /sys/bus/pci/devices/0000:04:00.0/net/eth6
  dev=/sys/bus/pci/devices/0000:04:00.0
  echo 0x10ec > "$dev/vendor"
  echo 0x8127 > "$dev/device"
  echo "8.0 GT/s PCIe" > "$dev/current_link_speed"
  echo "16.0 GT/s PCIe" > "$dev/max_link_speed"
  echo 1 > "$dev/current_link_width"
  echo 1 > "$dev/max_link_width"
  echo 1 > "$dev/net/eth6/carrier"
  echo 10000 > "$dev/net/eth6/speed"
  REQUEST_METHOD=GET php /usr/local/emhttp/plugins/unraid-rtl8127/RTL8127.page > /tmp/status
  grep "Gen 3 x1" /tmp/status
  grep "Gen 4 x1" /tmp/status
  grep "below the card maximum" /tmp/status
  grep "eth6 / 10000 Mb/s" /tmp/status
  mkdir -p /tmp/notifications/unread /tmp/notifications/archive
  php /tmp/notice.php
  test "$(find /tmp/notifications/unread -name "*.notify" | wc -l)" = 1
  grep -i "restart required" /tmp/notifications/unread/*.notify
  grep "Restart Unraid when convenient" /tmp/notifications/unread/*.notify
  grep "/Settings/RTL8127" /tmp/notifications/unread/*.notify
fi

plugin remove unraid-rtl8127.plg
test ! -e /boot/config/plugins/unraid-rtl8127/rtl8127.cron
test ! -e /usr/local/emhttp/plugins/unraid-rtl8127
test ! -e /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/unraid-rtl8127
test ! -e /boot/config/plugins/unraid-rtl8127/driver.php
test ! -e /boot/config/plugins/unraid-rtl8127/auto-plugin
test "$(find /boot/config/plugins/unraid-rtl8127/cache -type f | wc -l)" = "$EXPECTED"
if [[ -f /etc/cron.d/root ]] && grep -q "unraid-rtl8127" /etc/cron.d/root; then exit 1; fi
echo PASS
'
