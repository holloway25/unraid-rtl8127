#!/bin/bash
set -euo pipefail
TOOLS=$(realpath "$(dirname "$0")")
cd "$1"
release=$(python3 -c 'import json;print(json.load(open("target.json"))["kernel"])')
version=${release%-Unraid}
[[ "$release" =~ ^6[.]18[.][0-9]+-Unraid$ ]]
W=$PWD
R=$W/release-source/src/linux-$release
scratch=$(mktemp -d /tmp/rtl8127.XXXXXXXX)
test "$(realpath "$scratch")" = "$scratch" && [[ "$scratch" =~ ^/tmp/rtl8127\.[a-zA-Z0-9]{8}$ ]] || exit 1
trap 'rm -rf -- "$scratch"' EXIT
sha256sum -c inputs8127.sha256
sha256sum -c toolchain.sha256
mkdir "$scratch/slack" "$scratch/ubuntu"
while read -r _ pkg; do tar -xf "$pkg" -C "$scratch/slack"; done < toolchain.sha256
if [[ -f ubuntu.sha256 ]]; then
    sha256sum -c ubuntu.sha256
    while read -r _ pkg; do dpkg-deb -x "$pkg" "$scratch/ubuntu"; done < ubuntu.sha256
    export BISON_PKGDATADIR="$scratch/ubuntu/usr/share/bison" M4="$scratch/ubuntu/usr/bin/m4"
fi
B=$scratch/slack/usr/bin
ln -s gcc-16.2.0 "$B/gcc"
U=$scratch/ubuntu/usr
L=$U/lib/x86_64-linux-gnu
export PATH="$B:$U/bin:/usr/bin:/usr/sbin:/bin"
export LD_LIBRARY_PATH="$scratch/slack/usr/lib64:$L"
export C_INCLUDE_PATH="$U/include:/usr/include/x86_64-linux-gnu" LIBRARY_PATH="$L:/usr/lib/x86_64-linux-gnu"
export PKG_CONFIG_PATH="$L/pkgconfig"
export LC_ALL=C KBUILD_BUILD_USER=builder KBUILD_BUILD_HOST=unraid-test KBUILD_BUILD_TIMESTAMP='2026-11-21 00:00:00 UTC'
unset KBUILD_MODPOST_WARN KBUILD_EXTRA_SYMBOLS KBUILD_MODPOST_NOFINAL
test "$(git -C mirror-11.017.02 rev-parse HEAD)" = 7dc1fa8bd105beee812278dfaf96584c584f3f5c
git -C mirror-11.017.02 diff --exit-code HEAD
test "$("$B/gcc" -dumpfullversion)" = 16.2.0
"$B/gcc" --version | head -1
"$B/ld.bfd" --version | head -1
K=$scratch/linux-$version
O=$scratch/out
mkdir "$O"
tar -xf "linux-$version.tar.xz" -C "$scratch"
patch -d "$K" --batch --forward --fuzz=0 -p1 < "unraid-$version-context-audit.patch"
cp "$R"/drivers/md/{md_unraid.c,md_unraid.h,unraid.c} "$K/drivers/md/"
cp "$R/config" "$O/.config"
kmake() {
    /usr/bin/make -C "$K" O="$O" ARCH=x86 CC="$B/gcc -B$B/" LD="$B/ld.bfd" AS="$B/as" HOSTCC=/usr/bin/gcc HOSTCXX=/usr/bin/g++ -j10 "$@"
}
kmake olddefconfig
test "$(kmake -s kernelrelease)" = "$release"
python3 "$K/scripts/diffconfig" "$R/config" "$O/.config" | tee "$scratch/diff"
if grep -vE '^[-+ ]?(RUST|BINDGEN|HAVE_RUST)' "$scratch/diff"; then exit 1; fi
grep -Fx '# CONFIG_MODVERSIONS is not set' "$O/.config"
grep -Fx '# CONFIG_MODULE_SIG is not set' "$O/.config"
kmake modules_prepare
grep -Fx "#define UTS_RELEASE \"$release\"" "$O/include/generated/utsrelease.h"
python3 "$TOOLS/symbols.py" "$O/Module.symvers"
for trial in 1 2; do
    dest="$scratch/test$trial"
    mkdir "$dest"
    tar -xf r8127-11.017.02.tar.bz2 -C "$dest"
    M="$dest/r8127-11.017.02/src"
    diff -qr --exclude=.git --exclude=README.md --exclude=Makefile_linux24x mirror-11.017.02 "$M"
    cmp "$M/r8127_fiber.c" mirror-11.017.02/r8127_fiber.c
    if [[ $# == 2 && $2 == --trial ]]; then
        patch -d "$M" --batch --forward --fuzz=0 -p1 < "$TOOLS/../trial/r8127-11.017.02.patch"
    elif [[ $# != 1 ]]; then
        exit 2
    fi
    kmake M="$M" KCFLAGS="-fmacro-prefix-map=$K/=linux/" modules
    grep -F r8127_fiber.o "$M/r8127.mod"
    cp "$M/r8127.ko" "test$trial-r8127.ko"
    sha256sum "test$trial-r8127.ko"
done
cmp test1-r8127.ko test2-r8127.ko
modinfo test1-r8127.ko | sed -E 's|^(filename:[[:space:]]*).*/|\1|'
python3 "$TOOLS/symbols.py" --verify test1-r8127.ko

if strings -a test1-r8127.ko | grep -E '/tmp/|/mnt/|/home/'; then exit 1; fi
