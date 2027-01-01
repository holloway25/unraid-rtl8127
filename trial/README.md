# Experimental driver for RTL8127ATF SFP+

The [selector guide](../README.md#switching-between-standard-and-experimental) covers activation and recovery. Revision 4 patches Realtek 11.017.02. Standard remains the original driver. Both builds report the same vendor version. The plugin identifies the active variant separately.

**Physical testing is pending.** Simulated tests cover register timeouts, diagnostic reads, queue failures, recovery and VLAN handling. They cannot establish throughput, DAC compatibility or link reliability.

The patch only applies to the pinned 11.017.02 archive. The regular build still uses the unmodified driver. Remove or revise each part when a reviewed upstream release handles the same condition. Repeat the tests on any replacement.

| Path | Fault and expected behaviour |
| --- | --- |
| SerDes commands | A failed read must never supply data for a write. Check completion of every setup write. Invalidate the cached speed on failure and retry at the next scheduled capability check. A successful read of 0xffff remains valid. |
| Advertised rates | In automatic mode use the advertised speeds even when the previous link ran at a different rate. Leave a 10G-only request pending with a 1G module. Reject an empty rate mask. Restore the previous settings after programming failure. |
| Module changes | A link-down notification requests a fresh module check even if removal happened between polls. With an unspecified nominal rate, inspect explicit SFP optical or passive DAC compliance flags. Keep normal rate detection unchanged. |
| Pause frames | Reject unsupported one-way pause and independent changes to pause negotiation. Preserve the old setting if programming fails. |
| Energy Efficient Ethernet | A common partner mode alone cannot mark disabled EEE as active. |
| PCI probe | Failed per-CPU statistics allocation used to reach cleanup with a zero return code. Return `-ENOMEM` and preserve the existing cleanup path. |
| SFP+ identification | TX timeouts were ignored and an RX timeout returned the same value as a genuine extended-rate marker. Return a separate error, check the extended rate only when required, and retry at the next existing capability poll. |
| EEPROM access | Stop on a failed byte, preserve the error, disable the I²C controller and reject requests beyond the available address range. |
| Reconnect | Leave the connection unconfirmed on a failed read. Respect the requested speed when auto-negotiation is disabled. Verify this on the intended DAC before adopting the patch. |
| Diagnostic memory | Read the module declaration at offsets 92–94. Only allow direct access to A2 when supported. Split reads into up to 16 bytes per lock acquisition and stop if removal is detected. |
| Speed after reset | Invalidate the cached speed after an initial timeout so a later read can reprogram the same speed. Reject invalid forced fibre rates or half duplex. |
| Interrupt setup | Propagate failure of the last PCI vector allocation. Release mapped receive pages before freeing descriptor memory if interrupt registration fails. |
| Cleanup and resume | Skip restoration of an uninitialised MAC, clear PCI driver data on failed probe, release optional firmware before freeing private data and leave the interface detached if PCI reactivation fails. |
| VLAN and dropped frames | Read the VLAN tag before returning the descriptor to hardware. A dropped frame now advances the receive producer and fills an earlier empty slot if necessary. |
| Polling | Count discarded frames against the receive work limit. Respect the remaining budget across queues. Skip zero-budget completions and only rearm the miscellaneous interrupt after successful completion. |
| Queue recovery | Quiesce polling before rebuilding. Restore the DMA addresses of retained pages, request a reset on exhaustion, and retry a failed refill after one second with polling paused. |
| MTU and queue resizing | Restore the previous MTU, timer and receive buffer sizing on allocation failure. Retry the previous queue sizes if reopening fails. If neither size works, close the interface and report the failure. |

## Revision 4 validation

The simulated register tests compile the affected driver functions with hardware access mocked. They cover both controller revisions 08 and 09, initial configuration and insertion, all 12 command positions at 1G and six at 10G, repeated timeouts and recovery. A separate matrix varies the nominal rate byte, previous link speed and advertised modes. A link-down event is needed to detect a replacement if the presence pin never samples an empty socket.

The hardware test should start with a confirmed Standard link and independent management access. Try Experimental for one boot. Test the intended DAC and optics with link loss and reinsertion, then compare IPv4 and IPv6 traffic on the actual VLANs. Check switch pause counters and peer-side packet integrity. Tagged IPv6 offloads and transmit low-power idle controls are unchanged. No speed or CPU improvement has been measured.

## Reproducing the modules

Follow the [build instructions](../README.md) with the trial options enabled. The [patch](r8127-11.017.02.patch) applies to the original vendor archive in the GitHub release. The build checks its digest, builds twice, compares the results and checks the imports against the kernel. The packager verifies the [module hashes](pins.json) before signing. Run `python3 trial/faults.py /path/to/r8127-11.017.02.tar.bz2` to repeat the simulated driver checks.

Before adding any new vendor version, review each change against the new source and remove fixes already incorporated upstream. Validate each target on a test host before production use.
