// SPDX-License-Identifier: GPL-2.0-only

#include <stdio.h>
#include <stdint.h>
#include <stdbool.h>
#include <stdlib.h>
#include <errno.h>
#include <assert.h>
typedef uint8_t u8;
typedef uint16_t u16;
typedef uint32_t u32;
typedef uint64_t u64;
#define SPEED_UNKNOWN ((u32)-1)
#define SPEED_10000 10000
#define SPEED_5000 5000
#define SPEED_2500 2500
#define SPEED_1000 1000
#define SPEED_100 100
#define SPEED_10 10
#define AUTONEG_ENABLE 1
#define AUTONEG_DISABLE 0
#define DUPLEX_FULL 1
#define ADVERTISED_1000baseT_Full (1u<<5)
#define ADVERTISED_10000baseT_Full (1u<<12)
#define BOTH (ADVERTISED_1000baseT_Full | ADVERTISED_10000baseT_Full)
#define FIBER_MODE_RTL8127ATF 1
#define HW_FIBER_MODE_ENABLED(tp) ((tp)->HwFiberModeVer==FIBER_MODE_RTL8127ATF)
#define CFG_METHOD_2 2
#define min(a,b) ((a)<(b)?(a):(b))
#define unlikely(a) (a)
enum rtl8127_fc_mode {rtl8127_fc_none,rtl8127_fc_rx_pause,rtl8127_fc_tx_pause,rtl8127_fc_full};
struct ethtool_keee { unsigned long supported[1], advertised[1], lp_advertised[1];
    int tx_lpi_timer, tx_lpi_enabled, eee_enabled, eee_active; };
struct ethtool_pauseparam { int autoneg,rx_pause,tx_pause; };
struct pci {u8 revision;} board={9};
struct net_device;
struct rtl8127_private {
    int phy_reg_aner, phy_reg_anlpar, phy_reg_gbsr, phy_reg_status_2500;
    int HwFiberModeVer, mcfg, enable_giga_lite, resume_not_chg_speed, rtk_enable_diag, DASH;
    struct pci *pci_dev;
    enum rtl8127_fc_mode fcpause;
    u32 speed,HwSerDesSfpCap;
    u8 duplex,autoneg;
    bool sds_sfp_connected;
    u64 advertising;
    struct ethtool_keee eee;
    int (*set_speed)(struct net_device *,u8,u32,u8,u64);
};
struct net_device { struct rtl8127_private *tp; };
#define rtl8127_disable_eee_plus(tp) ((void)0)
#define netif_carrier_off(dev) ((void)0)
#define netif_tx_disable(dev) ((void)0)
#define _rtl8127_wait_for_quiescence(dev) ((void)0)
#define rtl8127_hw_reset(dev) ((void)0)
#define rtl8127_tx_clear(tp) ((void)0)
#define rtl8127_restart_ring(dev) true
#define rtl8127_enable_hw_linkchg_interrupt(tp) ((void)0)
#define netdev_priv(dev) ((dev)->tp)
#define r8127_spin_lock(p,f) ((f)=0)
#define r8127_spin_unlock(p,f) ((void)(f))
#define rtl8127_clear_mac_ocp_bit(...) ((void)0)
#define rtl8127_set_mac_ocp_bit(...) ((void)0)
#define rtl8127_mdio_direct_write_phy_ocp(...) ((void)0)
#define rtl8127_clear_and_set_eth_phy_ocp_bit(...) ((void)0)
#define rtl8127_set_eth_phy_ocp_bit(...) ((void)0)
#define rtl8127_clear_eth_phy_ocp_bit(...) ((void)0)
#define rtl8127_disable_giga_lite(...) ((void)0)
#define rtl8127_enable_giga_lite(...) ((void)0)
#define rtl8127_set_d0_speedup_speed(...) ((void)0)
#define RTL_W8(...) ((void)0)
#define udelay(...) ((void)0)
static int read_value, absent, reads, commands, fail_at, busy_polls, data_in;
static u16 rd(u16 reg) {
    if(reg==0x234e) return read_value;
    if(reg==0x2400) return absent ? (1<<12) : 0;
    if(reg==0x2348 && (fail_at==-1 || (commands && commands==fail_at))) {
        busy_polls++;
        return 1;
    }
    return 0;
}
static void wr(u16 reg, u16 val) {
    if(reg==0x2348) commands++;
    if(reg==0x234c) data_in=val;
}
#define RTL_R16(tp,reg) rd(reg)
#define RTL_W16(tp,reg,val) wr(reg,val)
#define U8_MAX 255
static u8 eeprom[256];
#define rtl8127_sds_If_i2c_Init(tp) (reads++)
#define rtl8127_sds_If_i2c_read_byte(tp,addr) (eeprom[addr])
#define rtl8127_sds_If_i2c_disable(tp) ((void)0)
/* Model one common EEE bit. No electrical state or PHY negotiation is simulated. */
#define __ETHTOOL_DECLARE_LINK_MODE_MASK(x) unsigned long x[1]
#define linkmode_copy(a,b) (*(a)=*(b))
#define linkmode_empty(a) (!*(a))
#define linkmode_and(a,b,c) ((void)(*(a)=*(b)&*(c)))
#define linkmode_andnot(a,b,c) (*(a)=*(b)&~*(c))
#define rtl8127_mdio_direct_read_phy_ocp(tp,r) ((r)==0xA5D2?1:0)
#define mii_eee_cap1_mod_linkmode_t(a,v) (*(a)=(v))
#define mii_eee_cap2_mod_linkmode_sup_t(a,v) (*(a)|=(v))
#define rtl8127_device_lpi_t_to_ethtool_lpi_t(tp,t) (t)
static int mac_eee;
#define rtl8127_mac_ocp_read(tp,r) mac_eee
#define HW_HAS_WRITE_PHY_MCU_RAM_CODE(tp) 1
#define dev_printk(...) ((void)0)
#define rtl8127_adv_to_linkmode(a,b) (*(a)=1)
#define rtl8127_enable_eee(tp) (mac_eee=1)
#define rtl8127_disable_eee(tp) (mac_eee=0)
#define rtl_nway_reset(net) ((void)0)
#define BIT_0 (1u<<0)
#define BIT_1 (1u<<1)
#define BIT_2 (1u<<2)
#define BIT_3 (1u<<3)
#define BIT_4 (1u<<4)
#define BIT_5 (1u<<5)
#define BIT_6 (1u<<6)
#define BIT_7 (1u<<7)
#define BIT_8 (1u<<8)
#define BIT_9 (1u<<9)
#define BIT_10 (1u<<10)
#define BIT_11 (1u<<11)
#define BIT_12 (1u<<12)
#define BIT_13 (1u<<13)
#define BIT_14 (1u<<14)
#define BIT_15 (1u<<15)
#define SFP_PHYS_ID 0
#define SFF8024_ID_SFP 3
#define SFP_COMPLIANCE 3
#define SFP_CABLE_SPEC 60
#include "serdes.h"

static struct rtl8127_private p;
static struct net_device dev={&p};
static void start(int ten) {
    p=(struct rtl8127_private){.HwFiberModeVer=1,.mcfg=2,.pci_dev=&board,
         .autoneg=1,.speed=10000,.duplex=1,.advertising=BOTH,.set_speed=rtl8127_set_speed_xmii};
    for(int i=0;i<256;i++) eeprom[i]=0;
    eeprom[12]=ten?103:13;
    read_value=reads=commands=busy_polls=fail_at=absent=mac_eee=data_in=0;
}
static void poll_module(void) { rtl8127_sds_sfp_cap_checker(&p); }
static void replace(void) { absent=1; poll_module(); absent=0; eeprom[12]=103; poll_module(); }
static int fail_speed(struct net_device *d,u8 a,u32 s,u8 du,u64 adv) {return -EINVAL;}
static void command_faults(int ten) {
    start(ten);
    poll_module();
    int count=commands;
    u32 rate=ten?10000:1000;
    assert(count==(ten?6:12) && p.sds_sfp_connected && !busy_polls);
    for(int bad=1;bad<=count;bad++) {
        for(int reset=0;reset<=1;reset++) {
            start(ten);
            fail_at=bad;
            if(reset) {
                p.HwSerDesSfpCap=rate;
                p.sds_sfp_connected=true;
                assert(rtl8127_hw_fiber_phy_config(&p)==-ETIMEDOUT);
            } else {
                poll_module();
            }
            assert(busy_polls==100 && commands==bad);
            assert(!p.sds_sfp_connected && p.HwSerDesSfpCap==SPEED_UNKNOWN);
            assert(data_in!=0xfff3);
            fail_at=0;
            poll_module();
            assert(p.HwSerDesSfpCap==rate && p.sds_sfp_connected);
            int old_reads=reads;
            poll_module();
            assert(commands==bad+count && old_reads==reads);
        }
    }
    start(ten);
    fail_at=-1;
    for(int i=1;i<=4;i++) {
        poll_module();
        assert(commands==i && busy_polls==100*i && !p.sds_sfp_connected);
    }
    fail_at=0;
    poll_module();
    assert(p.sds_sfp_connected && p.HwSerDesSfpCap==rate);
    printf("PASS %u Mb/s rev %02x: %d timeout positions on insertion and reset, persistent fault and recovery\n",
           rate,board.revision,count);
}

static void speed_tests(void) {
    start(1);
    read_value=0xffff;
    poll_module();
    assert(p.sds_sfp_connected && data_in==0xfff3); /* genuine all-ones register */
    for(int known=0;known<=1;known++) {
        start(0);
        poll_module();
        int before=commands;
        assert(!rtl8127_set_speed(&dev,1,known?1000:SPEED_UNKNOWN,1,ADVERTISED_10000baseT_Full));
        assert(p.speed==10000 && p.HwSerDesSfpCap==SPEED_UNKNOWN);
        poll_module();
        assert(!p.sds_sfp_connected && commands==before);
        replace();
        assert(p.HwSerDesSfpCap==10000 && p.sds_sfp_connected);
        assert(!rtl8127_set_speed(&dev,1,10000,1,ADVERTISED_1000baseT_Full));
        assert(p.speed==1000 && p.HwSerDesSfpCap==1000);
        assert(!rtl8127_set_speed(&dev,1,1000,1,BOTH));
        assert(p.speed==10000 && p.HwSerDesSfpCap==10000);
    }
    start(0);
    poll_module();
    eeprom[12]=103;
    rtl8127_link_down_patch(&dev); /* removal occurred entirely between samples */
    assert(!p.sds_sfp_connected);
    poll_module();
    assert(p.HwSerDesSfpCap==10000);
    assert(rtl8127_set_speed(&dev,1,1000,1,0)==-EINVAL);
    assert(rtl8127_set_speed(&dev,0,2500,1,0)==-EINVAL);
    assert(rtl8127_set_speed(&dev,0,1000,0,0)==-EINVAL);
    assert(!rtl8127_set_speed(&dev,0,1000,1,0));
    replace();
    assert(p.HwSerDesSfpCap==1000 && !p.autoneg);
    start(1);
    absent=1;
    assert(!rtl8127_set_speed(&dev,1,SPEED_UNKNOWN,1,BOTH));
    assert(commands==0 && reads==0);
    replace();
    assert(p.HwSerDesSfpCap==10000);
    fail_at=commands+2;
    assert(rtl8127_set_speed(&dev,0,1000,1,0)==-ETIMEDOUT);
    assert(p.autoneg && p.speed==10000 && p.advertising==BOTH && !p.sds_sfp_connected);
    poll_module();
    assert(p.HwSerDesSfpCap==10000);
    puts("PASS valid 0xffff, automatic and forced rates, no common rate, hot swap, absent module, rollback");
}

/* Cross check policy against every combination of advertised speeds,
 * previously reported link speed and nominal rate byte. */
static void speed_matrix(void) {
    const u32 reported[]={SPEED_UNKNOWN,1000,10000};
    const u64 masks[]={0,ADVERTISED_1000baseT_Full,ADVERTISED_10000baseT_Full,BOTH};
    int cases=0;
    for(int m=0;m<4;m++) for(int prior=0;prior<3;prior++) {
        for(int rate=0;rate<=255;rate++) {
            start(1);
            eeprom[12]=rate;
            eeprom[66]=40;
            int rc=rtl8127_set_speed(&dev,1,reported[prior],1,masks[m]);
            cases++;
            if(!m) {
                assert(rc==-EINVAL && !commands && !reads);
                continue;
            }
            assert(!rc && p.speed==((m&2)?10000u:1000u));
            poll_module();
            if(m==2 && rate<100) {
                assert(!p.sds_sfp_connected && p.HwSerDesSfpCap==SPEED_UNKNOWN && !commands);
                continue;
            }
            assert(p.sds_sfp_connected);
            assert(p.HwSerDesSfpCap==((m&2) && rate>=100?10000u:1000u));
            int before=commands;
            rtl8127_link_down_patch(&dev);
            poll_module();
            assert(p.sds_sfp_connected && commands==before);
        }
    }
    printf("PASS %d automatic rate combinations including invalid masks and unchanged modules after link loss\n",cases);
}

static void pause_tests(void) {
    start(1);
    struct ethtool_pauseparam q={1,1,0},out={0};
    assert(rtl8127_set_pauseparam(&dev,&q)==-EOPNOTSUPP);
    q=(struct ethtool_pauseparam){1,0,1};
    assert(rtl8127_set_pauseparam(&dev,&q)==-EOPNOTSUPP);
    q=(struct ethtool_pauseparam){0,0,0};
    assert(rtl8127_set_pauseparam(&dev,&q)==-EOPNOTSUPP);
    assert(!commands && p.fcpause==rtl8127_fc_none);
    q=(struct ethtool_pauseparam){1,1,1};
    p.resume_not_chg_speed=1;
    assert(rtl8127_set_pauseparam(&dev,&q)==-EBUSY);
    p.resume_not_chg_speed=0;
    p.set_speed=fail_speed;
    assert(rtl8127_set_pauseparam(&dev,&q)==-EINVAL && p.fcpause==rtl8127_fc_none);
    p.set_speed=rtl8127_set_speed_xmii;
    fail_at=6;
    assert(rtl8127_set_pauseparam(&dev,&q)==-ETIMEDOUT && p.fcpause==rtl8127_fc_none);
    poll_module();
    assert(p.sds_sfp_connected && !data_in);
    assert(!rtl8127_set_pauseparam(&dev,&q));
    rtl8127_get_pauseparam(&dev,&out);
    assert(out.rx_pause && out.tx_pause && out.autoneg);
    int before=commands;
    assert(!rtl8127_set_pauseparam(&dev,&q) && before==commands);
    q=(struct ethtool_pauseparam){1,0,0};
    assert(!rtl8127_set_pauseparam(&dev,&q) && p.fcpause==rtl8127_fc_none);
    puts("PASS symmetric pause, asymmetric rejection, negotiation mismatch, no-op and failure rollback");
}

int main(void) {
    for(board.revision=8;board.revision<=9;board.revision++) {
        command_faults(0);
        command_faults(1);
    }
    speed_tests();
    speed_matrix();
    pause_tests();
    start(1);
    p.eee.supported[0]=1;
    for(int on=0;on<=1;on++) {
        struct ethtool_keee e={.advertised={1},.eee_enabled=on},got={0};
        assert(!rtl_ethtool_set_eee(&dev,&e));
        assert(!rtl_ethtool_get_eee(&dev,&got));
        assert(got.eee_enabled==on && got.eee_active==on);
    }
    puts("PASS disabled EEE stays inactive with an overlapping partner mode");
}
