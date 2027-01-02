# RTL8127 for Unraid 7.4

**Release 2027.01.02e** · [Download the plugin](https://github.com/holloway25/unraid-rtl8127/releases/latest/download/unraid-rtl8127.plg) · [Release notes, source and checksums](https://github.com/holloway25/unraid-rtl8127/releases/latest)

In Unraid, go to **Plugins → Install Plugin** and paste this URL.

```text
https://raw.githubusercontent.com/holloway25/unraid-rtl8127/main/unraid-rtl8127.plg
```

Open **Plugins → Installed Plugins → Realtek RTL8127 Driver** and select the network icon or **Settings** link to check the driver cache and adapter status. The listing is available even without a card installed.

**Hardware validation is pending.** Use a spare system with a separate management adapter and independent console access. Installation stages the drivers and leaves the loader disabled on first install. Read the [review and recovery checklist](REVIEW.md) before enabling it. Initial binding, the second udev pass and 10 GbE operation still require a physical test.

| Unraid | x86-64 kernel | Realtek driver | Compressed module |
| --- | --- | --- | ---: |
| 7.4.0 | 6.18.60-Unraid | 11.017.02-NAPI-DASH | 70,832 bytes |
| 7.4.1 | 6.18.64-Unraid | 11.017.02-NAPI-DASH | 70,860 bytes |
| 7.4.2-rc.1 | 6.18.68-Unraid | 11.017.02-NAPI-DASH | 70,920 bytes |
| 7.4.2-rc.2 | 6.18.71-Unraid | 11.017.02-NAPI-DASH | 70,828 bytes |

## Checking drivers and status

- **Check for drivers** checks the online catalog and stages signed Standard driver packages. It reports how many packages were added or repaired, or shows an error. It leaves the running driver and plugin version alone.
- **Reload status** rereads local adapter and boot information, including the next boot image. It works offline and leaves the last online check unchanged.

Both actions show progress and a timestamped result. **Last driver check** records the latest manual or scheduled catalog check, including failures. If a restart is required, the status details show it separately.

## Automatic plugin updates

**If Settings reloads without saving on an older version**, use Unraid's **Plugins → Check for Updates** to update the plugin to 2027.01.02d or later. Reopen Settings before trying again. Check the displayed preference after saving.

In **Settings → Realtek RTL8127 Driver**, the **Automatic plugin updates** switch shows the saved setting. Select it once to change it. It defaults to **Off** and survives a restart or plugin upgrade. **Unknown** means the plugin could not verify the saved preference. Check boot storage before trying again.

- **On** lets the scheduled six-hour check verify the signed catalog and install a newer plugin through Unraid's plugin manager after the download matches the signed checksum.
- **Off** leaves plugin installation to the normal Unraid plugin manager. The scheduled check still downloads signed Standard drivers.
- **Check for drivers** only refreshes driver packages. Changing the switch does not start an installation, change the running driver, update Unraid or restart the server.

## Switching between Standard and Experimental

**Standard** is the default and uses the original Realtek driver. **Experimental** is a separately signed build with [SFP+, receive queue, VLAN and recovery changes](trial/README.md). Both variants are included for the four images above. The table shows Standard sizes. There is no measured performance advantage. Use a spare machine with a separate management link and console.

**Upgrading from 2027.01.02d?** All eight driver packages are unchanged. A valid saved revision 4 choice still applies to its matching image and PCI address.

**Upgrading from Experimental revision 3?** Revision 4 changes the Experimental package hash. The next normal boot uses Standard. Verify the link, confirm Standard if needed and select revision 4 explicitly. An existing choice only persists for the same adapter address, boot image and signed package. The plugin cannot distinguish two physical adapters installed at the same PCI address.

In **Settings → Realtek RTL8127 Driver**, enable the loader for the test adapter, restart manually and verify the Standard link and VLANs. Choose **Confirm working link** to establish a fallback. Under **Driver selection**, acknowledge console access and choose how to use Experimental.

| Control | What happens |
| --- | --- |
| **Try Experimental for one boot** | The next boot uses Experimental once. If the link and management access work, select **Keep Experimental** during that session to retain it. Otherwise the following boot returns to Standard. |
| **Enable Experimental** | The next boot uses Experimental directly. Once the driver binds and registers one interface, it stays enabled on subsequent boots for this adapter and image. No separate trial or confirmation is needed. |
| **Use Standard on next boot** | Cancels a pending selection or returns an enabled adapter to Standard. |
| **Disable for next boot** | Restores Unraid's normal driver choice. |

Restart manually when ready. No button changes the running driver. If the first direct activation fails during binding, restart to use Standard. A registered interface alone cannot prove connectivity. If the link fails after activation, use the independent management connection to select Standard, or follow the [console recovery steps](#local-bench-trial).

The first normal boot event for the selected adapter tries to consume a new request, even if the device is busy or the kernel does not match. If removal fails, the loader rejects Experimental for that boot and continues with verified Standard when possible. Duplicate device events cannot repeat the attempt. Safe Mode and unrelated events leave the request in place. A changed PCI address requires fresh confirmation. The plugin retains cached packages for rollback.

**If boot storage disappears**, the plugin stops staging drivers and retains pending cancellation warnings. Restore the original boot storage before retrying.

**If Settings reports cancellation pending**, repair boot storage before restarting. Choose **Use Standard on next boot** and verify the warning has cleared. If the original request could be identified, installation and driver checks can also finish cleanup automatically, even offline. If its identity was unreadable, only explicit Standard selection resolves the warning. If boot storage will accept neither removal nor replacement, the old request can survive a power cycle. The per-boot block lasts only until restart.

A different boot image, a changed Standard revision or a mismatched trial package invalidates the choice when evaluated. If a newer Experimental build replaces a running one-boot trial, **Keep Experimental** disappears. Return to Standard and select the new version separately. The normal update catalog contains only Standard records. Experimental packages ship in the plugin itself. A new kernel can receive Standard support before a matching Experimental build is reviewed.

## RTL8127ATF SFP+ focus

The target adapter is the RTL8127ATF SFP+. Realtek's shared r8127 module also supports copper adapters. The PCI ID alone does not identify the port type. The [driver checks fibre mode](https://github.com/openwrt/rtl8127/blob/11.017.02/r8127_fiber.c#L569-L583) during device setup. The package tests check for fibre detection, SFP presence, module EEPROM access and 10G capability code in every embedded module. A bench trial still needs to confirm the actual SFP+ port, transceiver or DAC, 10 Gb/s negotiation and link recovery.

### PCIe and network status

**Settings → Realtek RTL8127 Driver** displays the negotiated PCIe generation, lane count and per-lane transfer rate for each detected 10ec:8127 adapter, even before enabling the loader. The second reading is the maximum advertised by that card. The plugin reads the [Linux PCI device attributes](https://github.com/torvalds/linux/blob/master/drivers/pci/pci-sysfs.c) without changing them.

For example, a current link of **Gen 3 x1** with a **Gen 4 x1** card maximum prompts a slot and lane check. The slot, BIOS settings and upstream devices can constrain the link. Missing readings are identified as unavailable or unknown. The Ethernet line shows carrier and negotiated speed separately. A 10,000 Mb/s link does not measure sustained throughput.

## Finding new kernels

The watcher checks the [public release index](https://releases.unraid.net/json?includePublic=1), the [Next updater](https://releases.unraid.net/os?branch=next) and the [USB Creator list](https://releases.unraid.net/usb-creator). It considers 7.4 stable releases, betas and RCs. These queries need no server identity or licence. RCs may appear in the index without a usable download link.

The watcher reports missing required fields and defers only the affected release. A missing Next checksum or incomplete Next lookup stays pending even if USB Creator lists that version. Other releases continue through verification. A malformed download location, conflicting digest or failed archive check still stops the build.

The Next updater supplied the current RC checksum. USB Creator also listed the superseded RC. A USB Creator link contains an identifier that differs from the archive checksum. The builder measures the downloaded ZIP and looks up its SHA-256 with Unraid. The returned record must be public and published, with the same version, location, filename, byte size and digest. Verification precedes extraction. A release without a public download stays pending.

The builder reads the kernel release and build ID directly from the verified boot image. It reuses an existing module when the entire image matches. For a new image it checks the kernel source signature, Unraid patches, config, stock module and toolchain, then builds the driver twice. Changed patch inputs, a different kernel series from 6.18.x, unsupported build settings or new Realtek sources require review. In this run the two RCs shared one reviewed change in Unraid's storage code.

Starting with only 7.4.0 and 7.4.1 registered, the live check selected both RCs. After staging both, the same check returned no further builds. The release numbers and kernel versions in the target files record results. Future versions do not need to be added to the watcher in advance.

Beta coverage was tested with simulated Next and USB Creator entries. The live feeds supplied no 7.4 beta archive during this check. This release contains no historical beta drivers.

## Local bench trial

1. Verify the checksum and copy the downloaded `unraid-rtl8127.plg` to `/tmp/unraid-rtl8127.plg` on an isolated test machine. Keep a separate management adapter and a working copy of the boot configuration.
2. Run `plugin install /tmp/unraid-rtl8127.plg` from the test machine's local console. In **Settings → Realtek RTL8127 Driver**, check the pending image and the selected PCI device. All four included packages work offline.
3. The early loader starts disabled. Confirm the device address and recovery console before enabling it. This release requires exactly one matching Realtek card. It refuses an already bound or reserved device and never unbinds another driver. Multiple matching devices are unsupported.
4. Reboot the bench machine manually. Check `lspci -nnk`, `ethtool -i <interface>`, link speed, VLANs and management access. Verify the expected interface after the second udev pass. Exercise reconnect, cold boot and sustained traffic. Only then confirm the working link. Confirmation requires the selected interface to have carrier, the expected driver binding, a matching running kernel and a verified local package. Downloads never confirm a trial.
5. After staging a normal OS update, reload status. It rechecks the actual next image and previous image. A missing package means postpone the reboot. The status is advisory. Test deferral, offline upgrade and rollback in both directions before wider use.

**Incomplete installation**. If the boot-side loader is missing on 2027.01.01g, use the native Unraid plugin updater to install 2027.01.02 or later while boot storage is mounted. Then disable or remove the plugin as needed. The updated installer can finish removal even if both installed loader copies are gone. Cleanup is safe to repeat. If boot storage is unavailable, restore the original device first.

**Recovery** — Boot Unraid Safe Mode from the console to skip the loader. Alternatively remove only `/boot/config/plugins/unraid-rtl8127/slot` from the boot storage while offline. Disabling or removing the plugin leaves the running driver alone. Removal clears the plugin's own rule, schedule and settings page and retains its inactive driver cache. Use the stock rollback process if the OS itself must be rolled back.

## Missing recovery history

If the recovery state disappears but matching link confirmations remain, the loader restricts selection to verified Standard fallbacks for that PCI address and boot image. It checks the signed revision and module hash. Refreshing the catalog cannot release a staged replacement. If the last confirmed package is missing, restore it first.

After testing the last confirmed Standard fallback and management link, select **Confirm working link** to rebuild history. Reconstruction keeps an older fallback only after verifying its signed package and matching confirmation. A missing predecessor or damaged replacement is identified in Settings. The working revision remains usable. Choose **Check for drivers** to repair records available from the catalog. Inspect unresolved revisions before retrying. The block covers all higher staged revisions, including unreadable records. The newest staged replacement requires **Retry on next boot** and must verify before it can run. A genuinely new installation has no previous confirmation. If both the history and confirmations are lost, the plugin cannot identify the previous working revision.

For low runtime space, decompression errors or unavailable tools, correct the reported problem and recheck. A successful online or offline package repair removes its matching restoration instructions while keeping the original boot failure visible.

## Offline recovery

If a verified Standard fallback is missing or damaged, the plugin blocks an unconfirmed replacement unless another verified, previously confirmed fallback is available. **Check for drivers** can restore a revision that is still listed. When only a newer revision is listed, use a matching historical catalog.

1. In **Settings → Realtek RTL8127 Driver**, copy the full 64-character image hash and required **Standard** revision from the restore message. The image hash identifies the exact boot image. The revision is a number such as 1, independent of the plugin date.
2. On a connected machine, download the **catalog.json** asset from a [release containing that Standard revision](https://github.com/holloway25/unraid-rtl8127/releases). For Standard revision 1 on the four images in this release, use [this catalog](https://github.com/holloway25/unraid-rtl8127/releases/download/2027.01.01d/catalog.json). Transfer it to the Unraid host as /tmp/catalog.json using independent management or removable media. Leave the installed plugin and cache history in place.
3. With plugin 2027.01.01e or later installed, run the following at the Unraid console. Replace IMAGE_SHA256 and REVISION with the values from Settings.

    ~~~sh
    php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php restore /tmp/catalog.json IMAGE_SHA256 REVISION
    php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php status
    ~~~

4. Check the verified boot choice and recovery access before any manual restart. The restore command verifies signed package records and imports only the confirmed Standard revision for that image. It leaves the running driver, other images and failed-revision history unchanged. If the catalog lacks that revision, select a different historical release. A successful restore clears the matching repair instructions and keeps the time of the last refresh. Invalid history on another image is reported separately and blocks boot selection for that image. Scheduled plugin checks can still run. Never edit the state file to bypass recovery.

After a failed Standard replacement, boot the verified fallback and check the link. **Confirm working link** permits selection of a matching Experimental package again. The failed Standard revision stays blocked until an explicit retry or successful later Standard update.

## Restart notifications

Unraid sends a **Realtek RTL8127 driver update — restart required** notification when the enabled adapter is running the plugin's driver and a newer signed revision with different module contents is ready for the same boot image. The message shows the driver version and revision and links to **Settings → Realtek RTL8127 Driver**. It uses Unraid's normal notification settings. You decide when to restart.

The plugin checks after installation and successful manual or scheduled refreshes. Repeated checks for the same replacement do not send duplicate notices. The settings reminder clears once the new revision loads or is no longer the next eligible driver. A plugin-only change, a repair of the same binary, a future OS image, an unconfirmed replacement falling back to an older driver or a disabled loader does not trigger the alert. A failed notification command leaves the update staged and is retried on a later successful check.

## Update behaviour

The install/update hook and local checks at 00:17, 06:17, 12:17 and 18:17 use a fixed HTTPS catalog URL. Each signed record includes its compressed package. It is checked against the embedded public key, compressed and raw SHA-256, architecture, driver name, version, PCI alias, dependencies and kernel version string. Files are committed by same-directory rename and retained per image and revision. If storage drops below the reserve, staging stops.

Boot runs offline. The udev rule checks the configured PCI address, exact boot image, running kernel version and GNU build ID. It prepares a RAM copy for the stock reloader and uses a per-device override. Selection is by image and revision. After a known working revision has been confirmed, an unconfirmed replacement falls back to a verified working revision on the next matching boot. Later downloads can enter the cache but must wait for a successful recovery boot before they can run. If the replacement trial cannot be recorded, the loader checks the fallback against the exact boot image, kernel and build ID. Settings and the system log report this decision.

If boot storage could not record a successful recovery, restore write access and select **Confirm working link** while the exact Standard fallback and matching boot image are still in place. This restores the recovery record without another reboot. The failed revision stays blocked. Once the confirmed fallback is running, if no newer revision is pending, check recovery access and use **Retry on next boot** or run `php /usr/local/emhttp/plugins/unraid-rtl8127/driver.php retry` on the matching running image. This leaves the confirmed fallback intact.

A retry grants one attempt for the selected PCI address, boot image, failed revision and exact signed module hash. If that package is missing, damaged or changed at boot, the loader selects a verified confirmed fallback. It cannot substitute a different failed revision. While a retry is pending, Settings hides **Confirm working link** and the backend rejects stale confirmation requests. Previewing the boot choice and staging newer packages leave the exact retry in place.

The loader checks the running kernel version and build ID against a signed Standard package for the selected boot image. A verified mismatch stops loading and preserves the request for a matching boot. On writable boot storage the first eligible boot consumes the retry before driver selection, even if no readable signed record remains to establish a mismatch. If the working fallback is missing, repair it and boot the fallback. Use **Retry on next boot** again if another attempt is wanted. Restoring packages alone cannot revive a spent retry. Safe Mode, unrelated adapters and other boot images do not consume it. If the loader cannot clear a request it stays on the fallback. Repair storage and disable the loader to cancel a pending request before restarting.

Until the first confirmation for a new image there is no earlier working revision for that image.

The plugin code has a separate opt-in signed update check. Native plugin-manager checks use Unraid's normal trust model. The plugin never applies OS updates or initiates a reboot. Published plugins and catalogs use a dedicated release key. Local test builds use separate keys. Install the public plugin through Unraid to switch from a local test build.

## Build and verification

Use a case-sensitive x86-64 Linux workspace with the dependencies in [the workflow](.github/workflows/verify.yml). The target files pin each OS archive, boot image, Linux tree, reviewed kernel patch, stock configuration, toolchain and module digest. [OpenWrt's mirror](https://github.com/openwrt/rtl8127/releases/tag/11.017.02) supplies the original-format source archive. The [published source archive](https://github.com/holloway25/unraid-rtl8127/releases/download/2026.12.31d/r8127-11.017.02.tar.bz2) is the exact driver input used for the four modules. Its contents were compared with the pinned mirror tag. A separate comparison with a direct Realtek download remains outstanding.

```sh
set -e
BENCH_KEY=$(mktemp)
trap 'rm -f "$BENCH_KEY"' EXIT
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out "$BENCH_KEY"
python3 tests/discovery.py
python3 tools/watch.py
for target in targets/*; do python3 tools/prepare.py "$(basename "$target")" --with-trials; done
python3 tools/discover.py --stage
python3 tools/package.py --key "$BENCH_KEY" --version 2027.01.02e --experimental
python3 tests/run.py --images build --key "$BENCH_KEY"
python3 tests/variants.py --key "$BENCH_KEY"
for mode in mixed standard; do
    python3 tests/run.py --images build --key "$BENCH_KEY" --dist "build/variants/$mode"
done
```

The two additional fixtures use the same disposable key and Standard packages. The mixed fixture omits Experimental for 7.4.1 and keeps it on the other supported images. The Standard-only fixture omits all Experimental records. Run the variants step after a combined build.

For a standalone Standard-only build, omit `--with-trials` and `--experimental` and stop after the first `tests/run.py` command. Use an RSA test key outside the checkout. The workflow generates a disposable one. The kernel overlay has audited context adjustments for the pinned releases. The build derives a built-in-only export table from each shipped kernel, verifies it against System.map, runs standard modpost and checks both module builds. This method requires module versioning to be disabled and every imported symbol to be built in. Changes to those conditions require a new build review.

The optional `--lean` flag on `prepare.py` discards bulky build inputs after each build. Omit it for plugin manager integration tests. Running `discover.py` alone writes an unsigned local proposal. Adding `--stage` also writes new target pins and module files in the working copy. It leaves existing modules in place. If a new release uses a known image, its additional version is stored separately in `aliases.json` so the signed package stays identical.

The integration tests require Bubblewrap with unprivileged user namespaces. Put an earlier two-image plugin signed with the same test key at `build/previous/unraid-rtl8127.plg` or run `python3 tests/previous.py --key "$BENCH_KEY"` to generate a test fixture. Use full input directories containing bzimage, bzroot and bzmodules for each target. Run `prepare.py` again for newly discovered targets if needed.

```sh
for target in targets/*; do
    for mode in catalog native signed; do
        bash tests/integration.sh "$(basename "$target")" "$mode"
    done
done
```

These tests run the shipped userspace and plugin manager inside isolated filesystems with local download fixtures. The catalog test checks that the old plugin adds both RC packages, preserves both stable packages, leaves its own plugin file unchanged and writes no duplicate packages on the second refresh. The other modes test native and signed plugin upgrades, offline reinstalls and the PCIe status page with simulated devices. The separate boot tests simulate the hardware and use the actual boot images and kernel notes. None of the tests load a driver.

## Publication status

Run `python3 tools/verify_release.py` before pushing a release. The [published file check](.github/workflows/release.yml) also runs on pull requests and pushes that change either deployment file. It verifies the release and module signatures with the pinned public key, compares the embedded files and scripts with source, and checks the target metadata, module hashes and identity. No private key is needed. The full build archives the Standard and Experimental reports under **build-evidence**.

The [build workflow](.github/workflows/verify.yml) checks every six hours. Upstream driver checks run separately so a new vendor release can be flagged while a compatible pinned driver builds for new kernels. A new public release triggers a trial build, packaging with a disposable key and simulated boot tests. Pushes and manual runs also check existing builds. The workflow has read-only repository access and only uploads build evidence. Its working copy is temporary. Until new pins are saved to the repository, the next scheduled run can repeat the build.

A maintainer reviews target changes and signs the plugin and catalog separately. The live update paths are `catalog.json` and `unraid-rtl8127.plg` on the default branch. Versioned assets are also available under Releases. Keep release signing keys outside the checkout and build job.

## Licence

This project's original work, including the plugin and build scripts, is licensed under the [GNU General Public License, version 2 only](LICENSE) (`GPL-2.0-only`).

The Realtek driver and other third-party components retain their own licences and copyright notices. The build uses [Linux stable sources](https://www.kernel.org/). The context-adjusted kernel patch in `tools/unraid-context.patch` is derived from the Unraid kernel patches shipped in bzmodules and the corresponding Linux tree. The original input hashes are listed in `tools/unraid-layout.sha256`. The public key in `tools/linux-stable.gpg` verifies the upstream Linux release signature. The installer and catalog embed the compressed drivers. OS images and private keys are excluded. Each release includes the corresponding driver source and licence.
