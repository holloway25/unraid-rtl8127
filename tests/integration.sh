#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/.."
W=$PWD
[[ $1 =~ ^7\.4\.[0-9]+(-(rc|beta)\.?[0-9]+)?$ && $2 =~ ^(native|signed|catalog)$ ]]
inputs=${BUILD_ROOT:-$W/build}
dist=${TEST_DIST:-$W/dist}
input="$inputs/$1"
offset=$(python3 - "$input/bzroot" <<'PY'
import sys
data=open(sys.argv[1],'rb').read()
offset,=[i for i in range(0,len(data),512) if data[i:i+4]==bytes.fromhex('28b52ffd')]
print(offset+1)
PY
)
count=$(python3 - "$dist/catalog.json" "$inputs/previous/unraid-rtl8127.plg" <<'PY'
import base64,json,sys,xml.etree.ElementTree as ET
seed,=[f.findtext('INLINE') for f in ET.parse(sys.argv[2]).findall('FILE') if f.get('Name','').endswith('/seed.json')]
old=json.loads(base64.b64decode(seed))['records']
new=json.load(open(sys.argv[1]))['records']
records=[json.loads(base64.b64decode(e['body'])) for e in old+new]
print(len({(r['image'],r['revision']) for r in records}))
PY
)
d=$(mktemp -d /tmp/rtl-unraid.XXXXXXXX)
[[ $(realpath "$d") == "$d" && $d =~ ^/tmp/rtl-unraid\.[a-zA-Z0-9]{8}$ ]] || exit 1
trap 'rm -rf -- "$d"' EXIT
mkdir "$d/root"
tail -c +"$offset" "$input/bzroot" | zstd -dc | bwrap --unshare-all --ro-bind /usr /usr --symlink usr/bin /bin --symlink usr/lib /lib --symlink usr/lib64 /lib64 --dev /dev --bind "$d/root" /out --chdir /out /usr/bin/cpio --quiet --no-absolute-filenames --no-preserve-owner -id 'bin/*' 'etc/*' 'lib64/*' 'sbin/*' 'var/*'
unsquashfs -processors 4 -no-progress -no-xattrs -d "$d/root/usr" "$input/bzmodules" bin sbin lib64 local/emhttp local/sbin share/zoneinfo >"$d/log"
mkdir -p "$d/root"/{boot/config/plugins,boot/config/plugins-removed,run,tmp/plugins,proc,dev,sys,var/log/plugins,var/local/emhttp}
cp tests/listing.php tests/selector.php tests/updates.php tests/settings-request.sh "$d/root/tmp/"
python3 - "$dist/unraid-rtl8127.plg" > "$d/root/tmp/repeat-remove" <<'PYTHON'
import sys
import xml.etree.ElementTree as ET
script,=[f.findtext('INLINE') for f in ET.parse(sys.argv[1]).findall('FILE') if f.get('Method')=='remove']
print(script)
PYTHON
if [[ -n ${PREVIOUS_EXPERIMENTAL:-} && $2 != catalog ]]; then
    cp "$PREVIOUS_EXPERIMENTAL" "$d/root/tmp/previous-experimental.json"
fi
cp "$input/bzimage" "$d/root/boot/bzimage"
cp "$dist/unraid-rtl8127.plg" "$d/root/tmp/"
mkdir -p "$d/root/tmp/old"
cp "$inputs/previous/unraid-rtl8127.plg" "$d/root/tmp/old/"
cp "$dist/catalog.json" "$d/root/tmp/"
cp "$input/kernel.notes" "$d/root/tmp/"
cat > "$d/root/tmp/probe.php" <<'END'
<?php
namespace RTL8127;
require '/boot/config/plugins/unraid-rtl8127/driver.php';
$test=new class extends Driver {
    function kernel(): string { return trim(read('/tmp/test-kernel')); }
};
$lock=$test->lock();
$slot='0000:04:00.0';
$dev=$test->target($slot);
$test->configure($slot);
$path='/lib/modules/'.$test->kernel().'/extra/unraid-rtl8127/r8127.ko';
// The installer binary has been replaced with a local stub in this private root.
check(read('/sbin/insmod')===read('/tmp/mock-insmod'),'Missing isolated test stub');
try { $test->onAdd($slot); throw new \RuntimeException('Expected simulated rejection'); }
catch (\RuntimeException $e) { check($e->getMessage()==='insmod failed',$e->getMessage()); }
check(trim(read("$dev/driver_override"))==='' && !file_exists($path),'Failed load left a reservation or module');
save('/tmp/allow-mock','yes');
$test->onAdd($slot);
$test->onAdd($slot);
check(!file_exists($test->run.'/error') && $test->active()[0]===$slot,'Repeated scan failed');
check(trim(read("$dev/driver_override"))==='r8127','Lost reservation');
$test->confirm();
save('/tmp/confirmed-revision',(string)$test->active()[2]);
$trials=obj(read($test->base.'/experimental.json'));
$standard=$test->active();
if (isset($trials[$standard[1]])) {
    $test->selectExperimental('once');
    check($test->active()===$standard,'Selection touched the live driver');
    // Simulated cold boot. The test root contains only fixture PCI devices.
    foreach ([true,false] as $patched) {
        unlink($test->run.'/active');
        @unlink($test->run.'/attempted');
        unlink($dev.'/driver');
        unlink($path);
        save("$dev/driver_override","(null)\n");
        run(['/sbin/depmod','-a',$test->kernel()]);
        $test->onAdd($slot);
        $loaded=$test->active();
        check(isset($loaded[5])===$patched && ($loaded[4]!==$standard[4])===$patched,
              'Unexpected boot variant');
        check(!is_file($test->base.'/selection'),'Trial was not consumed');
    }
    echo "PASS Experimental trial and automatic Standard return\n";
} else {
    $error='';
    try { $test->selectExperimental('once'); } catch (\Throwable $e) { $error=$e->getMessage(); }
    check($error==='No Experimental build for this image' && $test->active()===$standard &&
          !isset($standard[5]) && !is_file($test->base.'/selection') &&
          $test->current()[0]['sha256']===$standard[4],'Standard-only image did not remain operational');
    echo "PASS Standard works without Experimental coverage for this image\n";
}

echo "PASS stock depmod and modinfo, simulated insertion, cleanup and rescan\n";
END
cat > "$d/root/tmp/mock-insmod" <<'END'
#!/bin/bash
set -eu
dev=/sys/bus/pci/devices/0000:04:00.0
test "$(cat "$dev/driver_override")" = r8127
test "$1" = "/lib/modules/$(cat /tmp/test-kernel)/extra/unraid-rtl8127/r8127.ko"
test -s "$1"
test -e /tmp/allow-mock
ln -s /sys/bus/pci/drivers/r8127 "$dev/driver"
END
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
bwrap --unshare-all --die-with-parent --uid 0 --gid 0 --clearenv --setenv PATH /usr/local/sbin:/usr/sbin:/usr/bin:/sbin:/bin --setenv HOME /root --setenv MODE "$2" --setenv EXPECTED "$count" --bind "$d/root" / --bind "$d/root/boot" /boot --dev /dev --proc /proc --chdir / /bin/bash -ec '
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
  # Model a stale GitHub response. Driver staging must survive a plugin failure.
  if grep -q "Signed plugin update failed" /usr/local/emhttp/plugins/unraid-rtl8127/driver.php; then
    mv /tmp/unraid-rtl8127.plg /tmp/verified.plg
    cp /tmp/old/unraid-rtl8127.plg /tmp/unraid-rtl8127.plg
    if php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php scheduled; then exit 1; fi
    grep "Signed plugin update failed" /run/unraid-rtl8127/plugin-update
    cmp /tmp/old/unraid-rtl8127.plg /boot/config/plugins/unraid-rtl8127.plg
    mv /tmp/verified.plg /tmp/unraid-rtl8127.plg
  fi
  php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php scheduled
  test ! -e /run/unraid-rtl8127/plugin-update
else
  before=$(find /boot/config/plugins/unraid-rtl8127/cache -type f | wc -l)
  test "$before" -le "$EXPECTED"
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
  bash /tmp/settings-request.sh
  php /tmp/updates.php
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
  # Run real Unraid module indexing and lookup on the matching image.
  # /sys is private fixture data and no real module insertion is allowed.
  mv /sbin/insmod /tmp/original-insmod
  install -m 755 /tmp/mock-insmod /sbin/insmod
  mkdir -p /sys/kernel
  cp /tmp/kernel.notes /sys/kernel/notes
  echo "(null)" > "$dev/driver_override"
  kernel=$(php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php status | awk "/^Next boot/ {print \$3}")
  [[ $kernel =~ ^6\.18\.[0-9]+-Unraid$ ]]
  echo "$kernel" >/tmp/test-kernel
  mkdir -p "/lib/modules/$kernel"
  touch "/lib/modules/$kernel/"{modules.dep,modules.order,modules.builtin,modules.builtin.modinfo}
  mv /var/log/plugins/unraid-rtl8127.plg /tmp/registered
  php /tmp/probe.php
  php /tmp/selector.php
  base=/boot/config/plugins/unraid-rtl8127
  image=$(sha256sum /boot/bzimage | cut -d" " -f1)
  # Read the confirmed revision from the simulated, verified Standard boot.
  revision=$(cat /tmp/confirmed-revision)
  package="$base/cache/$image/$(printf "%09d.json" "$revision")"
  cp "$base/cache/$image/state" /tmp/initial-state
  mv "$package" /tmp/confirmed-copy
  php "$base/driver.php" restore /tmp/catalog.json "$image" "$revision" | grep "package restored"
  cmp "$package" /tmp/confirmed-copy
  cmp "$base/cache/$image/state" /tmp/initial-state
  echo "PASS offline signed package restore preserves recovery history"
  mv /tmp/registered /var/log/plugins/unraid-rtl8127.plg
  app=/usr/local/emhttp/plugins/unraid-rtl8127
  mv "$base/driver.php" /tmp/missing-loader
  if [[ $MODE == signed ]]; then
    # Simulate an interruption after PHP cleanup but before hook and cron cleanup.
    php "$app/driver.php" remove
    test ! -e "$app/driver.php"
    test -e /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/unraid-rtl8127
  else
    # Neither installed copy exists, but the rule, slot and schedule still do.
    mv "$app/driver.php" /tmp/missing-runtime
    test -e "$base/slot"
    test -e /boot/config/udev/59-unraid-rtl8127.rules
  fi
fi

plugin remove unraid-rtl8127.plg
if [[ $MODE != catalog ]]; then
  test ! -e "$base/slot"
  test ! -e /boot/config/udev/59-unraid-rtl8127.rules
  test ! -e "$base/rtl8127.cron"
  test ! -e /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/unraid-rtl8127
  /bin/bash /tmp/repeat-remove
  echo "PASS $MODE removal with missing loaders and repeated cleanup"
fi
test ! -e /boot/config/plugins/unraid-rtl8127/rtl8127.cron
test ! -e /usr/local/emhttp/plugins/unraid-rtl8127
test ! -e /boot/config/plugins/unraid-rtl8127/experimental.json
test ! -e /boot/config/plugins/unraid-rtl8127/selection
test ! -e /usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/unraid-rtl8127
test ! -e /boot/config/plugins/unraid-rtl8127/driver.php
test ! -e /boot/config/plugins/unraid-rtl8127/auto-plugin
test ! -e /boot/config/udev/59-unraid-rtl8127.rules
test "$(find /boot/config/plugins/unraid-rtl8127/cache -name "*.json" -type f | wc -l)" = "$EXPECTED"
if [[ -f /etc/cron.d/root ]] && grep -q "unraid-rtl8127" /etc/cron.d/root; then exit 1; fi
echo PASS
'
