// SPDX-License-Identifier: GPL-2.0-only
#include <assert.h>
#include <stdbool.h>
#include <stdint.h>
#include <stdio.h>
#include <errno.h>
typedef uint8_t u8;
typedef uint16_t u16;
typedef uint32_t u32;
#define U8_MAX UINT8_MAX
#define SFP_PHYS_ID 0
#define SFF8024_ID_SFP 3
#define SFP_COMPLIANCE 3
#define SFP_CABLE_SPEC 60
#define BIT_0 1
#define BIT_2 4
#define ADVERTISED_1000baseT_Full (1u<<5)
#define ADVERTISED_10000baseT_Full (1u<<12)
#define BIT_1 2
#define BIT_3 8
#define BIT_8 256
#define BIT_9 512
#define BIT_10 1024
#define SPEED_1000 1000U
#define SPEED_10000 10000U
#define SPEED_UNKNOWN UINT32_MAX
#define SFP_DIAGMON 92
#define SFP_DIAGMON_ADDRMODE 4
#define SFP_SFF8472_COMPLIANCE 94
#define ETH_MODULE_SFF_8079 1
#define ETH_MODULE_SFF_8472 2
#define ETH_MODULE_SFF_8079_LEN 256
#define ETH_MODULE_SFF_8472_LEN 512
#define HW_FIBER_MODE_ENABLED(p) ((p)->fiber)
#define netdev_priv(dev) ((dev)->priv)
struct ethtool_eeprom { u32 offset, len; };
struct ethtool_modinfo { u32 type, eeprom_len; };
#define AUTONEG_ENABLE 1
#define min(a,b) ((a)<(b)?(a):(b))
#define udelay(x) ((void)0)
#define netif_err(...) ((void)0)
struct net_device { void *tstats; struct rtl8127_private *priv; };
struct rtl8127_private {
    bool sds_sfp_connected, attached, detect;
    int autoneg, phy_lock, address, request, fail_tx, fail_rx, enabled;
    u32 speed, HwSerDesSfpCap, advertising;
    bool fiber;
    int bank, reads, unplug, a2_sessions;
    u8 eeprom[512];
};
#define r8127_spin_lock(p,f) do { (f)=0; assert(++*(p)==1); } while (0)
#define r8127_spin_unlock(p,f) do { (void)(f); assert(--*(p)==0); } while (0)
#define rtl8127_sds_sfp_connected_8127(p) ((p)->attached)
#define rtl8127_sds_phy_enable_mod_abs_pin_8127(p,v) ((p)->detect=(v))
#define _rtl8127_set_sds_phy_caps_8127(p,v) (((p)->HwSerDesSfpCap=(v)),0)
static void rtl8127_mac_ocp_write(struct rtl8127_private *p, u16 reg, u16 val)
{
    if (reg==0xe26c) { p->enabled=val; p->request=0; }
    if (reg==0xe204) {
        assert(val==0x50 || val==0x51);
        p->bank=(val-0x50)*256;
        if (p->bank) p->a2_sessions++;
    }
    if (reg!=0xe210) return;
    assert(p->enabled);
    if (val<256) { p->address=val; p->request=1; }
    else { assert(val==0x700 && p->request==1); p->request=2; }
}
static u16 rtl8127_mac_ocp_read(struct rtl8127_private *p, u16 reg)
{
    assert(p->enabled);
    if (reg==0xe270) {
        if (p->fail_tx==p->request+1) return 0;
        return BIT_1 | ((p->request==2 && p->address!=p->fail_rx) ? BIT_3 : 0);
    }
    assert(reg==0xe210 && p->request==2);
    p->request=0;
    if (++p->reads==p->unplug) p->attached=false;
    return p->eeprom[p->bank+p->address];
}
#include "paths.h"
int main(void)
{
    struct net_device dev={0};
    assert(alloc_check(&dev)==-ENOMEM);
    dev.tstats=&dev;
    assert(alloc_check(&dev)==0);
    struct rtl8127_private p={.attached=true,.autoneg=1,.speed=10000,.fail_rx=-1};
    p.advertising=ADVERTISED_1000baseT_Full | ADVERTISED_10000baseT_Full;
    p.eeprom[0]=3;
    p.eeprom[8]=4;
    p.eeprom[60]=1;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==1 && !p.enabled);
    for (int i=0;i<4;i++) {
        p.fail_rx=(int[]){0,3,8,60}[i];
        assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==-ETIMEDOUT && !p.enabled);
    }
    p.fail_rx=-1;
    p.eeprom[8]=0;
    assert(!rtl8127_sds_If_i2c_is_10g_sfp_cap(&p) && !p.enabled);
    p.eeprom[3]=0x10;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==1 && !p.enabled);
    p.eeprom[12]=103;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==1 && !p.enabled);
    p.eeprom[12]=13;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==0);
    p.eeprom[12]=255;
    p.eeprom[66]=40;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==1);
    p.eeprom[66]=39;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==0);
    for (p.fail_tx=1;p.fail_tx<=2;p.fail_tx++)
        assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==-ETIMEDOUT && !p.enabled);
    p.fail_tx=0;
    p.fail_rx=66;
    assert(rtl8127_sds_If_i2c_is_10g_sfp_cap(&p)==-ETIMEDOUT && !p.enabled);
    p.fail_rx=12;
    u8 buf[2]={0,37};
    assert(rtl8127_read_sfp_module_eeprom(&p,0xa0,11,2,buf)==-ETIMEDOUT);
    assert(buf[1]==37 && !p.enabled);
    p.HwSerDesSfpCap=10000;
    rtl8127_set_sds_phy_caps_8127(&p);
    assert(p.HwSerDesSfpCap==SPEED_UNKNOWN && p.detect);
    rtl8127_sds_sfp_cap_checker(&p);
    assert(!p.sds_sfp_connected && !p.phy_lock && !p.enabled && p.HwSerDesSfpCap==SPEED_UNKNOWN);
    p.fail_rx=-1;
    p.eeprom[66]=40;
    rtl8127_sds_sfp_cap_checker(&p);
    assert(p.sds_sfp_connected && p.HwSerDesSfpCap==10000);
    p.attached=false;
    rtl8127_sds_sfp_cap_checker(&p);
    assert(!p.sds_sfp_connected);
    p.attached=true;
    p.advertising=ADVERTISED_1000baseT_Full;
    p.speed=1000;
    rtl8127_sds_sfp_cap_checker(&p);
    assert(p.sds_sfp_connected && p.HwSerDesSfpCap==1000);
    p.autoneg=0;
    p.speed=10000;
    p.eeprom[12]=13;
    p.sds_sfp_connected=false;
    rtl8127_sds_sfp_cap_checker(&p);
    assert(p.HwSerDesSfpCap==10000 && !p.phy_lock);
    puts("PASS allocation failure, SFP speed, TX/RX timeouts, EEPROM, retry, reconnect and forced speed");
    dev.priv=&p;
    struct ethtool_modinfo info;
    u8 data[512];
    struct ethtool_eeprom ee={.offset=255,.len=2};
    assert(rtl8127_get_module_info(&dev,&info)==-EIO);
    p.fiber=true;
    assert(!rtl8127_get_module_info(&dev,&info) && info.eeprom_len==256);
    assert(rtl8127_get_module_eeprom(&dev,&ee,data)==-EINVAL && !p.a2_sessions);
    p.HwSerDesSfpCap=1000;
    p.eeprom[94]=3;
    assert(!rtl8127_get_module_info(&dev,&info) && info.eeprom_len==512);
    p.eeprom[92]=4;
    assert(!rtl8127_get_module_info(&dev,&info) && info.eeprom_len==256);
    p.eeprom[92]=0;
    p.fail_rx=94;
    assert(rtl8127_get_module_info(&dev,&info)==-ETIMEDOUT && !p.enabled && !p.phy_lock);
    p.fail_rx=-1;
    p.eeprom[255]=21;
    p.eeprom[256]=37;
    ee.len=1;
    assert(!rtl8127_get_module_eeprom(&dev,&ee,data) && data[0]==21 && !p.a2_sessions);
    ee.len=2;
    assert(!rtl8127_get_module_eeprom(&dev,&ee,data) && data[0]==21 && data[1]==37);
    ee.offset=0;
    ee.len=512;
    assert(!rtl8127_get_module_eeprom(&dev,&ee,data));
    for (int n=0;n<512;n++) assert(data[n]==p.eeprom[n]);
    ee.offset=511;
    assert(rtl8127_get_module_eeprom(&dev,&ee,data)==-EINVAL);
    ee.offset=UINT32_MAX;
    assert(rtl8127_get_module_eeprom(&dev,&ee,data)==-EINVAL);
    ee.offset=0;
    p.unplug=p.reads+10;
    assert(rtl8127_get_module_eeprom(&dev,&ee,data)==-EIO && !p.enabled && !p.phy_lock);
    puts("PASS module identification, A0/A2 boundaries, diagnostics, interrupted read and cable removal");
}
