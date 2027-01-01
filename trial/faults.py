"""Run the actual patched paths against simulated controller registers, no hardware."""
from pathlib import Path
import hashlib
import json
import subprocess
import sys
import tarfile
import tempfile

root=Path(__file__).resolve().parents[1]
archive=Path(sys.argv[1])
pin=json.loads((root/'targets/7.4.1/target.json').read_text())
if hashlib.sha256(archive.read_bytes()).hexdigest()!=pin['source_sha256']:
    raise ValueError('Use the pinned original Realtek archive')

def span(text,start,stop):
    i=text.index(start)
    return text[i:text.index(stop,i)]

with tempfile.TemporaryDirectory() as temp:
    d=Path(temp)
    with tarfile.open(archive) as tar:
        for f in ('r8127.h','r8127_fiber.c','r8127_fiber.h','r8127_n.c'):
            (d/f).write_bytes(tar.extractfile('r8127-11.017.02/src/'+f).read())
    original=(d/'r8127_n.c').read_text()
    subprocess.run(['patch','-d',d,'--batch','--forward','--fuzz=0','-p1','-i',
                    root/'trial/r8127-11.017.02.patch'],check=True)
    c=(d/'r8127_fiber.c').read_text()
    n=(d/'r8127_n.c').read_text()
    functions=[
        span(c,'#define R8127_SDS_IIC_EN','// sds address'),
        c[c.index('static int\nrtl8127_read_sfp_module_eeprom'):],
        span(c,'int\nrtl8127_sfp_target_speed(', 'static int\nrtl8127_hw_sds_phy_config('),
        span(n,'static void\nrtl8127_sds_sfp_cap_checker','/*\nstatic void\n#if LINUX_VERSION_CODE'),
        'static int alloc_check(struct net_device *dev) { int rc=0;\n'+
        span(n,'        if (!dev->tstats)','#endif //LINUX_VERSION_CODE')+
        'return 0;\nerr_out_1: return rc; }\n']
    (d/'paths.h').write_text('\n'.join(functions))
    subprocess.run(['cc','-std=c11','-Wall','-Wextra','-Werror','-I',d,root/'trial/faults.c',
                    '-o',d/'checks'],check=True)
    subprocess.run([d/'checks'],check=True)
    # Extract driver bodies so these fixtures exercise the same control flow
    # as the module, with stubbed hardware operations and allocator results.
    recovery=[
        span(n,'void rtl8127_enable_napi(struct','static void rtl8127_del_napi'),
        span(n,'static bool rtl8127_restart_ring','static void\nrtl8127_link_down_patch'),
        span(n,'static int\nrtl8127_change_mtu(','static inline void\nrtl8127_set_desc_dma_addr'),
        'static int resize(struct net_device *dev, struct ethtool_ringparam *ring) {\n'
        'struct rtl8127_private *tp=netdev_priv(dev);\n'+
        span(n,'        u32 new_rx_count, new_tx_count;', '\n#endif //LINUX_VERSION_CODE >= KERNEL_VERSION(2,6,0)'),
        'static int request_irq_check(struct rtl8127_private *tp) { int retval;\n'+
        span(n,'        retval = rtl8127_alloc_irq(tp);','        clear_bit(R8127_FLAG_RING_RETRY')+
        'return 0;\nerr_free_all_allocated_mem: rtl8127_free_alloc_resources(tp); return retval; }\n',
        span(n,'static int rtl8127_poll_msix_other(napi_ptr napi, napi_budget budget)\n{','static int rtl8127_poll_msix_rx'),
        span(n,'static u32\nrtl8127_rx_fill(', '#else //ENABLE_PAGE_REUSE'),
        span(n,'static void\nrtl8127_reuse_rx_buffer(', '#endif //ENABLE_PAGE_REUSE'),
        span(n,'static int\nrtl8127_rx_interrupt(', 'static bool\nrtl8127_linkchg_interrupt')]
    (d/'recovery.h').write_text('\n'.join(recovery))
    subprocess.run(['cc','-std=gnu11','-Wall','-Wextra','-Wno-unused-parameter','-Werror',
                    '-I',d,root/'trial/recovery.c','-o',d/'recovery'],check=True)
    subprocess.run([d/'recovery'],check=True)
    for version,source in enumerate((original,n)):
        probe=[
            span(source,'static int rtl8127_try_msi(struct','static void rtl8127_disable_msi('),
            'static int allocate_stats(struct net_device *dev) { int rc=0;\n'+
            span(source,'        if (!dev->tstats)','#endif //LINUX_VERSION_CODE')+
            'return 0;\nerr_out_1: return rc; }\n',
            'static int open_irq(struct rtl8127_private *tp) { int retval;\n'+
            span(source,'        retval = rtl8127_alloc_irq(tp);','        if (netif_msg_probe(tp))')+
            'return 0;\nerr_free_all_allocated_mem: rtl8127_free_alloc_resources(tp); return retval; }\n',
            span(source,'static int rtl8127_poll_msix_other(napi_ptr napi, napi_budget budget)\n{','static int rtl8127_poll_msix_rx')]
        (d/'compare.h').write_text('\n'.join(probe))
        subprocess.run(['cc','-std=gnu11','-Wall','-Wextra','-Wno-unused-parameter','-Werror',
                        '-DPATCHED='+str(version),'-I',d,root/'trial/compare.c','-o',d/'compare'],check=True)
        subprocess.run([d/'compare'],check=True)

    # Run actual fibre configuration, register polling and ethtool callbacks.
    # The fixture aborts before the unused copper setup branch.
    paths='\n'.join([
        span(n,'static void\nrtl8127_link_down_patch(', 'static void\n_rtl8127_check_link_status('),
        span(c,'static int\nrtl8127_sfp_10g_compliance', 'bool\nrtl8127_check_fiber_mode_support'),
        span(n, 'static void\nrtl8127_sds_sfp_cap_checker','/*\nstatic void\n#if LINUX_VERSION_CODE'),
        span(n, 'static bool\nrtl8127_is_speed_mode_valid','static bool\nrtl8127_is_duplex_mode_valid'),
        span(n, 'static int\nrtl8127_set_speed_xmii(', '        giga_ctrl = rtl8127_mdio_read(tp, MII_CTRL1000);'),
        '        abort(); /* copper path is outside this fixture */',
        span(n, '\nset_speed:\n', '#if LINUX_VERSION_CODE > KERNEL_VERSION(2,4,22)\nstatic int\nrtl8127_set_settings'),
        span(n, 'static void rtl8127_get_pauseparam(', 'static u32\nrtl8127_get_msglevel'),
        span(n, 'static int\nrtl_ethtool_get_eee(struct net_device *net, struct ethtool_keee *edata)',
             '#else\nstatic int\nrtl_ethtool_get_eee(')
    ])
    (d/'serdes.h').write_text(paths)
    for opt in ('-O0','-O2'):
        subprocess.run(['cc','-std=c11',opt,'-Wall','-Wextra','-Werror',
                        '-Wno-unused-variable','-Wno-unused-parameter','-I',d,
                        root/'trial/serdes.c','-o',d/'serdes'],check=True)
        subprocess.run([d/'serdes'],check=True)
