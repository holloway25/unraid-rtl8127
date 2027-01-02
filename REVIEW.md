# Release review for 2027.01.02e

The Settings page now displays progress and a timestamped result beside the driver check and status reload buttons. The online check reports the number of signed Standard packages staged during that request. Reloading status reads local data and preserves the last catalog result. The heading omits the author credit. Installed Plugins still displays Holloway25.

- Sixteen cases through the Unraid Settings template covered offline reload, failed downloads, an unchanged catalog and repair of one and two packages. The test checked that local reload left the missing file and the last check record unchanged, then confirmed the online check restored the exact signed files.
- All 20 isolated installation and refresh scenarios, 419 combined checks, 258 mixed checks, 261 Standard-only checks, 28 discovery tests and six release rejection tests passed.

All eight signed driver records match 2027.01.02d. Physical RTL8127ATF SFP+ and multi-VLAN testing remain pending.

## Release review for 2027.01.02d

Reproduced the failed switch on 2027.01.02c with the Unraid 7.4.1 Settings template. Unraid validated and removed the native form token before the page ran. The plugin then rejected a valid submission. This affected the shared form for other Settings actions as well. The earlier browser and PHP tests missed the processing step between form submission and rendering.

The form now includes a separate plugin field checked against the current token. Native Unraid validation remains in place. Reopen Settings after upgrading so the browser has the new form.

- Sixteen isolated cases ran actual requests through Unraid PHP CGI, its request preprocessor and Settings template across all four supported images. Both switch positions persisted across fresh requests. Missing or stale native and plugin tokens were rejected without changing the setting.
- An Edge browser test submitted the rendered form to the isolated 7.4.1 CGI fixture with mouse and keyboard, then checked the saved state on a new page load in each direction.
- All 20 isolated upgrade and refresh scenarios, 419 combined, 258 mixed and 261 Standard-only checks, 28 discovery tests and six release rejection tests passed.

The default, saved preferences, driver loader and all eight driver records are unchanged from 2027.01.02c. Physical RTL8127ATF SFP+ and multi-VLAN testing remain pending.

## Release review for 2027.01.02c

The automatic plugin update switch reports the saved preference and confirms a change after reading it back. It defaults to Off. When the boot storage check fails the page shows Unknown and withholds the switch. The plugin list and Settings page credit Holloway25.

- The switch was tested without an RTL8127 installed. Tests covered enabled and disabled preferences across upgrades and offline installation, switching both ways, reloading, repeated submissions, stale sessions, lock contention and unavailable boot storage. Changing the setting left the loader and current installation alone.
- Browser tests exercised mouse and keyboard submission with light and dark Unraid styles, including a narrow viewport. The control exposes its name and current state to assistive technology.
- Local validation covered 419 combined, 258 mixed and 261 Standard-only checks, 28 discovery tests, six negative release tests and 20 isolated upgrade and refresh scenarios across the four supported Unraid images.

All eight signed driver records match 2027.01.02b. The loader, update schedule and driver selection logic are unchanged. Physical RTL8127ATF SFP+ and multi-VLAN testing remain pending.

## Release review for 2027.01.02b

Both findings were reproduced on 2027.01.02a. Standard remains the default. The four Standard and four opt-in Experimental revision 4 driver records are unchanged.

| Finding | Fix and regression coverage |
| --- | --- |
| P4-01 | A signed Standard record for the selected boot image identifies the expected kernel before the loader spends an exact retry. Version, build ID and combined mismatches preserved the request without binding the card. A matching boot then loaded revision 3 once and returned to revision 1 after no confirmation. Tests also covered a missing fallback, damaged replacement and only an older signed record remaining. Missing packages on an eligible boot still spend the retry. |
| P5-01 | Discovery reports incomplete listings and leaves independent releases eligible. Omitted and null fields were tested in the index, Next updater, checksum lookup and USB Creator. Supplied values still undergo validation and conflict checks. USB-only releases retain mandatory post-download confirmation. Incomplete final confirmations fail. |

Local tests passed 419 checks with full coverage, 258 with mixed coverage and 261 with Standard only. All 28 discovery tests and six negative release tests passed. Twelve isolated native, signed and catalog tests plus eight mixed and Standard-only upgrades passed across all four supported images. Physical RTL8127ATF SFP+ and multi-VLAN testing remain pending.

## Release review for 2027.01.02a

All three findings were reproduced against the 2027.01.02 source in isolation. All eight signed driver records are unchanged. Standard remains the default and Experimental revision 4 remains opt-in.

| Finding | Fix and regression coverage |
| --- | --- |
| P3-01 | Pending Standard retries block redundant link confirmation in Settings and the backend. Revision 3 remained selected with and without revision 4 staged. Direct confirmation attempts preserved the saved retry and original history. |
| P4-01 | An eligible boot consumes a retry before accessing cached drivers. Tests removed only the fallback and then both packages. Neither repair nor another device event revived the retry. A new explicit request worked. Safe Mode, unrelated adapters and other images preserved the original request. |
| P5-01 | Tests check Experimental availability on the active image. With the 7.4.1 Experimental record omitted, Standard still booted, Settings refused both Experimental actions and the other images retained Experimental support. GitHub runs all three package configurations. |

The combined suite passed 395 checks, the mixed suite 234 and Standard alone 237. All 23 discovery and six negative release checks passed. Twelve isolated release tests covered native updates, signed updates and catalog refresh. Eight additional signed upgrade tests covered mixed and Standard-only packages across all four Unraid images. The public package contains both driver variants for every image. Physical RTL8127ATF SFP+ and multi-VLAN testing remain pending.

## Release review for 2027.01.02

All three issues were reproduced using the 2027.01.01g source in isolation. All eight signed driver records are unchanged. Original Realtek remains Standard and Experimental revision 4 remains opt-in.

| Finding | Fix and regression coverage |
| --- | --- |
| P3-01 | Cleanup checks boot storage independently of the installed loader. The installer carries its own cleanup code. Tests remove loader files, interrupt removal, rerun cleanup and verify that a writable but unmounted directory is rejected. Native update from 2027.01.01g with a missing boot-side loader passed on 7.4.1. |
| P3-02 | The failed revision stays blocked. A single attempt is pinned to the selected adapter, image, revision and module hash. With revisions 2 and 3 both unconfirmed, retrying 3 selected 3 only when intact. Missing, damaged and mismatched cases all selected 1. Restoring the file after a spent request did not revive it. |
| P4-01 | After confirming the exact running fallback, history can be reconstructed without a missing predecessor or with a damaged intermediate or latest replacement. Settings identifies the affected records. Only independently verified predecessors qualify and staged replacements remain blocked. |

The combined package passed 367 checks and Standard alone passed 201. All 23 discovery and six negative release tests passed. Twelve isolated tests covered native and signed updates and catalog refreshes on four Unraid images. Simulated driver insertion used private test filesystems. Physical RTL8127ATF SFP+ and multi-VLAN tests remain pending. See [recovery guidance](README.md#missing-recovery-history).

## Release review for 2027.01.01g

All five findings were reproduced against the 2027.01.01f source in isolation. All four Standard and four Experimental driver records are unchanged. Standard remains the default.

| Finding | Fix and regression coverage |
| --- | --- |
| P3-01 | A surviving link confirmation restricts boot to an exact signed Standard fallback for the same adapter and image when history is missing. Two boots and catalog refreshes selected the working revision. Reconfirmation rebuilt history while retaining the trial barrier. A different module hash, a missing fallback or a running unconfirmed replacement could not bypass it. |
| P3-02 | Staging and cancellation check boot storage. The tests detach the boot tree, detach the plugin directory and interrupt storage during a download. A separate mount test rejected a writable unmounted tree containing a kernel and driver. Both activation modes retained their warnings until recovery. |
| P4-01 | Online and offline repairs clear matching stale instructions while retaining the original boot failure, timestamp and unrelated diagnostics. |
| P4-02 | Low runtime space and simulated decompression or module inspection failures reported the actual error. The same unchanged package worked once resources were restored. Missing or corrupt confirmed packages still identify the required historical record. |
| P5-01 | Omitted and null sizes leave incomplete releases waiting. Other releases proceed. Invalid sizes, conflicts and failing final archive verification still stop processing. |

Local verification covered 321 combined package and simulated boot checks, 157 Standard-only checks, 23 discovery tests and six negative release tests. Isolated native upgrade, signed upgrade and catalog refresh tests cover all four supported images. Physical RTL8127ATF SFP+ and VLAN testing remain pending. See [recovery guidance](README.md#missing-recovery-history) for the limits when multiple records are lost.

## Release review for 2027.01.01f

All five findings were reproduced against 2027.01.01e in isolation. The four Standard and four Experimental driver records are unchanged. Standard remains the default.

| Finding | Fix and regression coverage |
| --- | --- |
| P3-01 | Both activation modes fall back to Standard when storage rejects removal and replacement. If the original fingerprint is unavailable, automatic retries preserve the warning and require an explicit Standard choice. Settings offers this action even when the selection is missing. Resolve the warning before rebooting. |
| P3-02 | The refresh report isolates invalid histories by image after signed staging. The scheduled update path accepts a verified newer plugin while the damaged image stays blocked. |
| P4-01 | Confirming the exact running fallback can recreate a missing recovery record after storage recovers. An image mismatch, changed module, detached driver or missing carrier prevents repair. The failed revision stays blocked. |
| P4-02 | [Offline recovery](README.md#offline-recovery) clears matching repair advice for both missing and damaged packages. The refresh timestamp and unrelated warnings survive. |
| P5-01 | Discovery checks archive sizes against both Next and USB Creator even if the index omits the URL. Equal numeric and string sizes agree. A missing size can still be supplied by the other channel. |

Local tests passed 279 combined package and simulated boot checks, 138 Standard-only checks, 21 discovery tests and six negative release tests. Isolated Unraid tests cover signed upgrades, native upgrades and catalog refreshes on all four images. Binding was simulated. Testing on a physical RTL8127ATF SFP+ adapter remains pending.

## Release review for 2027.01.01e

This plugin update preserves all four Standard and four Experimental package records from 2027.01.01d. Standard remains the default. Physical adapter testing is pending.

| Finding | Change and regression coverage |
| --- | --- |
| P2-01 | Failed cancellation rejects the pending activation and allows verified Standard to load. Both activation modes were tested with failed removal, failed replacement, duplicate events and cleanup after storage recovery. An unwritable boot device can retain the original request across a restart. |
| P3-01 | The repair message identifies the boot image and revision. [Offline recovery](README.md#offline-recovery) restores only a previously confirmed signed Standard record. Tests include missing and damaged files, a newer-only catalog, wrong images, bad signatures and preserved history. |
| P4-01 | Explicit confirmation of a recovered Standard link restores access to matching Experimental builds. The failed Standard revision remains blocked after the trial expires. |
| P4-02 | Settings, status and the backend check the active image, revision and module hash. Tests exercise an upgrade during a one-boot trial with signed revision 3 and 4 packages. |
| P4-03 | Transport errors in the secondary Next checksum lookup defer that release and leave unrelated USB Creator discovery running. Conflicts, invalid digests and unpublished archives still fail validation. |

Local tests passed 252 package and simulated boot checks, 125 Standard-only checks, 20 discovery and download checks, and six negative release tests. Four isolated Unraid userspaces exercised the plugin update and recovery paths. Driver loading was simulated.

## Release review for 2027.01.01d

Standard remains the default. All four signed Standard records match 2027.01.01c. [Experimental revision 4](trial/README.md) changes speed setup and retry, module detection, pause settings and Energy Efficient Ethernet reporting. Previous Experimental selections are tied to the old module hash and revert to Standard at the next normal boot. Loading remains disabled on a new installation.

The four Experimental modules each built twice with identical results. The simulated register tests exercise 72 timeout cases and 3,072 rate combinations. The combined package passed 197 checks, including all eight modules and the three previous selection modes. The Standard-only package passed 110 checks. The four isolated Unraid userspaces passed native upgrade, signed upgrade and catalog refresh tests with disposable keys. The release verifier checks the published files against the project public key.

Physical validation is pending. For VLAN tests compare tagged and untagged traffic with the same MTU and peer, measure CPU use, and check transmit checksum and segmentation on the receiving system. Tagged IPv6 offload settings are unchanged.

## Release review for 2027.01.01c

The four Standard and four Experimental modules are byte-for-byte unchanged from 2027.01.01b. This update changes the loader, settings, release checks and build evidence.

| Finding | Change and regression coverage |
| --- | --- |
| P2-01 | A new Experimental request expires on the first normal event for the selected address. Both activation modes were tested against an occupied or reserved device, a mismatched kernel build and a missing installer. Duplicate events, Safe Mode, unrelated devices and previously kept selections are covered. |
| P2-02 | The next matching boot must register a verified fallback before a later revision can run. Tests stage revision 3 over an unconfirmed revision 2, fail a recovery probe, then recover on revision 1. A separate recovery record keeps the failed revision blocked. |
| P3-01 | Standard link approval follows the selected PCI address, boot image, revision and module hash. Changing the selected address clears the old approvals while preserving boot packages. Tests cover moving the adapter, moving it back, a changed module hash and earlier installations without adapter records. |
| P3-02 | If the trial record cannot be written after staging, the loader verifies the fallback against the running kernel and build ID. The simulated low-space boot retains the storage reserve and reports its choice. |
| P4-01 | A separate workflow validates the checked-in installer and catalog against the pinned public key, source files and target metadata. Six negative tests cover signatures, manifest drift, catalog mismatch, source changes, module pins and altered signed bodies. |
| P5-01 | The build evidence includes each Experimental build log, import report and target record alongside Standard reports. |

The package and simulated boot suite passed 190 checks. Test doubles cover device discovery and binding. Registering an interface does not prove external connectivity. A physical card, VLANs and recovery under real traffic still need validation.

## Direct enable release 2027.01.01b

Direct enable and the one-boot trial both require a confirmed Standard fallback with a live link. The loader clears a new request before binding the device. Only direct enable saves a persistent selection after registering one interface. This check cannot establish VLAN, management or physical link health. Previously kept selections continue to work.

The test suite now includes 128 package and simulated boot checks. The isolated settings-page tests exercise both controls, missing acknowledgements, stale sessions, repeated simulated boots and switching back to Standard. Driver packages and the update feed's four Standard records are unchanged. Physical hardware validation remains pending.

## Selector release 2027.01.01a

Standard retains the same four signed driver records as 2027.01.01. [Experimental](trial/README.md) has a distinct signed record format and never enters the Standard driver catalog. A trial requires a working Standard link and is consumed before binding. Keeping it requires explicit confirmation. Disabling the loader clears the selection.

The loader checks ownership before updating the module index, releases its reservation on a failed insert and rechecks the interface before confirming a working revision. Signed plugin upgrades verify the installed copy. The upstream watcher uses the workflow's read-only GitHub access for the release lookup.

Local testing covered 118 package and simulated boot checks, 12 discovery tests and the patched driver fault tests. The isolated Unraid tests cover native updates, signed updates, driver-only refresh, offline reinstalls, listing links and removal. Driver insertion uses a test substitute. Physical validation, throughput, VLAN reliability and the order of device discovery on real hardware remain open.

## Listing release 2027.01.01

The listing update retains the four signed driver records from 2026.12.31d. The integration test checks the Installed Plugins entry, both settings links and the settings content after an upgrade and offline reinstall. Removal must clear the plugin directory. Physical hardware testing is still pending.

## Previous release 2026.12.31d

**Status — Initial public release. Physical hardware validation is pending.**

## Local checks

| Area | Result |
| --- | --- |
| Rebuilds | All four pinned modules matched their recorded SHA-256. Each target compiled twice with identical results. The build checked 177 imported symbols per image. |
| Discovery | 12 offline checks covered simulated betas, a missing channel, a changed digest, duplicate aliases and interrupted downloads. The live scan covered 7.4.0, 7.4.1 and both 7.4.2 RCs. |
| Package and simulated boot | 82 checks covered signatures, SFP+ code, PCIe readings, wrong image or build ID, low storage, rejected probes, deferral, trial confirmation, rollback and restart notices. The udev rule also passed syntax verification. |
| Plugin manager | All 12 combinations of four stock Unraid userspaces and three update paths passed in isolated filesystems. Network downloads and device readings were simulated. Native and signed upgrades included an offline reinstall. A simulated update decision exercised the stock notification program in isolation. Delivery to external agents and email was not tested. |
| Workflow | The workflow passed actionlint and the shell scripts passed ShellCheck locally. See [GitHub Actions](https://github.com/holloway25/unraid-rtl8127/actions/workflows/verify.yml) for the hosted results. |

## Behaviour that matters during a trial

- Check the exact PCI address before enabling the early loader. The shared driver also supports copper. A PCI ID alone cannot establish an ATF fibre port.
- If binding returns without one network interface, the plugin records a failure and withholds the active marker. It leaves the live binding alone.
- Verify the PCIe generation and width, Ethernet carrier, speed and management path before confirming. A successful download through a second NIC cannot confirm a replacement.
- Retain an independent management NIC and console. Test cold boot, the second udev pass, link loss and recovery, cable reinsertion, 10 Gb/s negotiation under load, VLANs, Safe Mode and offline rollback on a spare machine.
- Check stock driver ownership and device overrides. The loader refuses an occupied device and multiple matching NICs. It never globally blacklists r8169.
- A signed record with a bad payload or conflicting revision blocks the batch before any writes. A storage failure during a later write can leave a partial set of individually verified additions. Existing valid revisions remain available. Restore free space, refresh and check the exact boot image again.

## Remaining Standard driver risks

The reviewed Realtek 11.017.02 source is unchanged. The [SFP EEPROM read](https://github.com/openwrt/rtl8127/blob/7dc1fa8bd105beee812278dfaf96584c584f3f5c/r8127_fiber.c#L176-L218) can return the same byte on timeout as a valid extended-rate marker. The [reconnect check](https://github.com/openwrt/rtl8127/blob/7dc1fa8bd105beee812278dfaf96584c584f3f5c/r8127_n.c#L15283-L15315) can then select an unexpected speed. The status page flags links below 10 Gb/s. It cannot prove the cause or repair transceiver communication.

The [probe allocation path](https://github.com/openwrt/rtl8127/blob/7dc1fa8bd105beee812278dfaf96584c584f3f5c/r8127_n.c#L15825-L15868) can reach [cleanup](https://github.com/openwrt/rtl8127/blob/7dc1fa8bd105beee812278dfaf96584c584f3f5c/r8127_n.c#L16021-L16047) with a zero return value. The plugin checks interface creation independently. Hardware behaviour under allocation failure remains untested. Any vendor change needs its own source review, build revision and regression tests.

## Release maintenance and production readiness

1. Verify a clean hosted build and the target pins. Review toolchain, patch or driver changes explicitly. Preserve every previously supported image and revision.
2. Keep the exact driver source and licence with each release. Where available, compare the mirror with a direct Realtek archive.
3. Before production use, complete the hardware checks above. Resolve any observed boot, SFP+ and recovery failures.
4. Use a protected production signing key outside the build job. Keep test keys separate. A production installer requires a trusted first install. A new driver for an existing boot image requires an increased record revision.
5. Verify the signed plugin and catalog together before publishing. Test the published pair from a separate bench system. Native plugin-manager updates use the normal Unraid trust path. The opt-in signed update path checks the downloaded plugin against the signed digest.
6. Keep release publication separate from the read-only build workflow. The scheduled job cannot commit new pins, publish downloads, change a running server or reboot it.
