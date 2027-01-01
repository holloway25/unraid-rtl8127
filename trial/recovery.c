// SPDX-License-Identifier: GPL-2.0-only
// Userspace fixtures for the 6.18, NAPI and page reuse configuration only.
#include <stdint.h>
#include <string.h>
#include <errno.h>
#include <assert.h>
#include <stdbool.h>
#include <stdio.h>
#define KERNEL_VERSION(a,b,c) ((a)*65536+(b)*256+(c))
#define LINUX_VERSION_CODE KERNEL_VERSION(6,18,64)
#define CONFIG_R8127_NAPI 1
#define ENABLE_PAGE_REUSE 1
typedef uint32_t u32;
typedef uint8_t u8;
struct page { int refs; bool reuse; };
struct RxDesc { u32 status, vlan; };
struct sk_buff { struct net_device *dev; u32 len,protocol,pkt_type; };
struct rtl8127_rx_buffer { struct page *page; u32 page_offset,dma; void *data; struct sk_buff *skb; };
struct rtl8127_rx_ring {
    u32 index,num_rx_desc,cur_rx,dirty_rx;
    struct RxDesc *RxDescArray;
    struct rtl8127_rx_buffer rx_buffer[4];
};
struct ethtool_ringparam { u32 rx_mini_pending,rx_jumbo_pending,tx_pending,rx_pending; };
struct r8127_napi { int index; struct rtl8127_private *priv; };
struct rtl8127_private {
    struct net_device *dev;
    int irq_nvecs, task_flags, alloc_errors, open_errors, resets, rearmed, irq_error, cleared;
    int (*link_ok)(struct net_device *);
    struct { u32 tx_lpi_timer; } eee;
    struct rtl8127_rx_ring rx_ring[1];
    struct { u32 num_tx_desc; } tx_ring[1];
    u32 rx_buf_page_size,rx_buf_sz,page_reuse_fail_cnt;
    bool recheck_desc_ownbit;
};
struct net_device {
    struct rtl8127_private *priv;
    u32 mtu,features;
    bool running;
    struct { u32 rx_packets,rx_bytes,rx_errors,rx_length_errors,rx_dropped,multicast; } stats;
};
enum { R8127_FLAG_RING_RETRY=1, R8127_FLAG_NAPI_ACTIVE=2, R8127_FLAG_TASK_RESET_PENDING=4 };
static int pollers, poll_completions, interrupts, deliveries;
static bool complete_ok;
static struct sk_buff packet;
#define netdev_priv(d) ((d)->priv)
#define netif_running(d) ((d)->running)
#define test_and_set_bit(b,f) (((f)&(b)) ? 1 : ((f)|=(b),0))
#define test_and_clear_bit(b,f) (((f)&(b)) ? ((f)&=~(b),1) : 0)
#define set_bit(b,f) ((f)|=(b))
#define clear_bit(b,f) ((f)&=~(b))
#define RTL_NAPI_ENABLE(d,n) assert(++pollers<=tp->irq_nvecs)
#define RTL_NAPI_DISABLE(d,n) assert(--pollers>=0)
#define rtl8127_down(d) rtl8127_disable_napi((d)->priv)
#define netdev_warn(...) ((void)0)
#define netdev_err(...) ((void)0)
#define mod_delayed_work(q,t,h) (tp->resets++)
#define rtl8127_set_rxbufsize(t,d) ((t)->rx_buf_sz=(d)->mtu+18)
#define rtl8127_link_on_patch(d) assert(pollers==tp->irq_nvecs)
#define rtl8127_link_down_patch(d) assert(pollers==tp->irq_nvecs)
#define netdev_update_features(d) ((void)0)
#define ETH_HLEN 14
#define ETH_FCS_LEN 4
#define clamp_t(t,v,a,b) (v)
#define rtl8127_close(d) ((void)0)
#define dev_close(d) ((d)->running=false)
#define rtl8127_set_ring_size(t,r,x) do { (t)->rx_ring[0].num_rx_desc=(r); (t)->tx_ring[0].num_tx_desc=(x); } while (0)
#define rtl8127_alloc_irq(t) ((t)->irq_error)
#define rtl8127_rx_clear(t) ((t)->cleared++)
#define rtl8127_free_alloc_resources(t) assert((t)->cleared==1)
static int link_up(struct net_device *d) { return 1; }
static int rtl8127_init_ring(struct net_device *d) {
    assert(!pollers);
    if (!d->priv->alloc_errors) return 0;
    d->priv->alloc_errors--;
    return -ENOMEM;
}
static int rtl8127_open(struct net_device *d) {
    if (!d->priv->open_errors) return 0;
    d->priv->open_errors--;
    return -ENOMEM;
}
typedef struct r8127_napi *napi_ptr;
typedef int napi_budget;
#define RTL_GET_PRIV(p,t) (p)
#define RTL_GET_NETDEV(t) struct net_device *dev=(t)->dev;
#define RTL_NAPI_QUOTA(b,d) (b)
#define RTL_NETIF_RX_COMPLETE(d,n,w) (assert((w)==0),poll_completions++,complete_ok)
#define rtl8127_enable_hw_layered_interrupt(t,i) (assert((i)==9),interrupts++)
#define rtl8127_alloc_rx_page(t,r,b) (-ENOMEM)
#define dma_sync_single_range_for_device(...) ((void)0)
#define dma_sync_single_range_for_cpu(...) ((void)0)
#define dma_unmap_page_attrs(...) ((void)0)
#define rtl8127_get_rxdesc(t,a,i) (&(a)[i])
#define rtl8127_reuse_rx_ok(p) ((p)->reuse)
#define page_ref_inc(p) ((p)->refs++)
#define DescOwn 0x80000000u
static void rtl8127_map_to_asic(struct rtl8127_private *tp,struct rtl8127_rx_ring *r,
                                struct RxDesc *desc,u32 addr,u32 sz,u32 i) {
    assert(r->rx_buffer[i].page && addr==r->rx_buffer[i].dma+r->rx_buffer[i].page_offset);
    desc->status=DescOwn;
    desc->vlan=0;
    tp->rearmed++;
}
#define RTL_RX_QUOTA(b) (b)
#define rtl8127_rx_quota(n,b) ((n)<(b)?(n):(b))
#define le32_to_cpu(v) (v)
#define rtl8127_rx_desc_opts1(t,d) ((d)->status)
#define FALSE false
#define rtl8127_desc_quirk(t) ((void)0)
#define rmb() ((void)0)
#define likely(x) (x)
#define unlikely(x) (x)
#define rtl8127_check_rx_desc_error(d,t,s) ((s)==1?-1:0)
#define netif_msg_rx_err(t) false
#define netif_msg_intr(t) false
#define printk(...) ((void)0)
#define RTLDEV dev
#define NETIF_F_RXALL 1
#define NETIF_F_RXFCS 2
#define rtl8127_is_sop(t,s) true
#define rtl8127_is_non_eop(t,s) false
#define rtl8127_fragmented_frame(t,s) false
#define RTL_BUILD_SKB_INTR(...) (&packet)
#define R8127_USE_NAPI_ALLOC_SKB 0
#define skb_reserve(...) ((void)0)
#define skb_put(p,n) ((p)->len=(n))
#define rtl8127_rx_csum(...) ((void)0)
#define skb_add_rx_frag(...) assert(0)
#define eth_type_trans(...) 1
#define PACKET_MULTICAST 2
#define skb_record_rx_queue(s,i) assert((i)==0)
#define rtl8127_rx_vlan_skb(t,d,s) (assert((d)->vlan==37),-1)
#define rtl8127_rx_skb(...) (deliveries++)
#define rtl8127_schedule_reset_work(t) ((t)->resets++)
#include "recovery.h"
int main(void) {
    struct rtl8127_private tp={.irq_nvecs=2,.link_ok=link_up,.rx_buf_page_size=4096};
    struct net_device d={.priv=&tp,.mtu=1500,.running=true};
    tp.dev=&d;
    tp.irq_error=-EBUSY;
    assert(request_irq_check(&tp)==-EBUSY && tp.cleared==1);
    rtl8127_enable_napi(&tp);
    tp.eee.tx_lpi_timer=777;
    tp.alloc_errors=1;
    assert(rtl8127_change_mtu(&d,9000)==-ENOMEM && d.mtu==1500 && tp.eee.tx_lpi_timer==777);
    assert(pollers==2 && tp.rx_buf_sz==1518);
    tp.alloc_errors=3;
    assert(rtl8127_change_mtu(&d,9000)==-ENOMEM && d.mtu==1500 && !pollers);
    rtl8127_disable_napi(&tp);
    assert(!rtl8127_restart_ring(&d) && !pollers && tp.resets==2);
    assert(rtl8127_restart_ring(&d) && pollers==2 && !(tp.task_flags&R8127_FLAG_RING_RETRY));
    assert(!rtl8127_change_mtu(&d,9000) && d.mtu==9000 && pollers==2);
    struct ethtool_ringparam request={.tx_pending=2,.rx_pending=2};
    rtl8127_set_ring_size(&tp,4,4);
    tp.open_errors=1;
    assert(resize(&d,&request)==-ENOMEM && d.running && tp.rx_ring[0].num_rx_desc==4);
    tp.open_errors=2;
    assert(resize(&d,&request)==-ENOMEM && !d.running && tp.tx_ring[0].num_tx_desc==4);
    puts("PASS IRQ failure cleanup, MTU rollback, repeated refill failure, ring size rollback and double failure");
    struct r8127_napi napi={.priv=&tp,.index=9};
    assert(!rtl8127_poll_msix_other(&napi,0) && !poll_completions && !interrupts);
    assert(!rtl8127_poll_msix_other(&napi,64) && poll_completions==1 && !interrupts);
    complete_ok=true;
    assert(!rtl8127_poll_msix_other(&napi,64) && interrupts==1);
    struct rtl8127_rx_ring *r=&tp.rx_ring[0];
    struct RxDesc desc[4]={0};
    struct page pages[4]={0};
    r->RxDescArray=desc;
    for (u32 i=0;i<4;i++) {
        pages[i].reuse=true;
        r->rx_buffer[i].page=&pages[i];
        r->rx_buffer[i].dma=4096*(i+1);
    }
    assert(rtl8127_rx_fill(&tp,r,&d,0,4,0)==4 && tp.rearmed==4);
    desc[0].status=1;
    desc[1].status=64; desc[1].vlan=37;
    assert(rtl8127_rx_interrupt(&d,&tp,r,2)==2 && deliveries==1 && d.stats.rx_errors==1);
    assert(r->dirty_rx==2 && r->rx_buffer[0].page==pages && r->rx_buffer[1].page==pages+1);
    pages[2].reuse=false;
    desc[2].status=64; desc[2].vlan=37;
    desc[3].status=5;
    assert(rtl8127_rx_interrupt(&d,&tp,r,2)==2 && deliveries==2);
    assert(r->dirty_rx==3 && r->rx_buffer[2].page==pages+3 && !r->rx_buffer[3].page);
    assert(d.stats.rx_dropped==1 && d.stats.rx_packets==2);
    for (u32 i=0;i<3;i++) {
        r->rx_buffer[i].page->reuse=false;
        desc[i].status=64; desc[i].vlan=37;
    }
    tp.resets=0;
    assert(rtl8127_rx_interrupt(&d,&tp,r,4)==3 && tp.resets==1 && deliveries==5);
    puts("PASS zero budget, deferred completions, retained DMA buffers, dropped frames, VLAN order and RX exhaustion");
}
