// SPDX-License-Identifier: GPL-2.0-only
// Same simulated errors with the vendor and experimental source bodies.
#include <assert.h>
#include <errno.h>
#include <stdint.h>
#include <stdio.h>
#define KERNEL_VERSION(a,b,c) ((a)*65536+(b)*256+(c))
#define LINUX_VERSION_CODE KERNEL_VERSION(6,18,64)
#define RTL_USE_NEW_INTR_API 1
#define HW_DASH_SUPPORT_DASH(t) 0
#define R8127_MAX_MSIX_VEC_8127 16
#define R8127_MAX_MSIX_VEC_8127AP 16
#define R8127_MAX_MSIX_VEC 16
#define R8127_MIN_MSIX_VEC_8127 12
#define R8127_MIN_MSIX_VEC_8127AP 12
#define RTL_FEATURE_MSI 1
#define RTL_FEATURE_MSIX 2
#define PCI_IRQ_MSIX 1
#define PCI_IRQ_ALL_TYPES 2
#define clamp_val(n,a,b) (n)
#define dev_info(...) ((void)0)
#define pci_dev_msi_enabled(p) 0
#define pci_alloc_irq_vectors(p,l,h,t) ((t)==PCI_IRQ_MSIX ? (p)->vectors : (p)->fallback)
struct pci_dev { int vectors,fallback; };
struct net_device { void *tstats; };
struct rtl8127_private {
    struct pci_dev *pci_dev;
    struct net_device *dev;
    int hw_supp_irq_nvecs,min_irq_nvecs,max_irq_nvecs,features,irq_nvecs;
    int task_flags,cleared,freed;
};
#define rtl8127_alloc_irq(t) (-EBUSY)
#define rtl8127_rx_clear(t) ((t)->cleared++)
#define rtl8127_free_alloc_resources(t) ((t)->freed++)
#define clear_bit(b,f) ((void)0)
struct r8127_napi { int index; struct rtl8127_private *priv; };
typedef struct r8127_napi *napi_ptr;
typedef int napi_budget;
#define RTL_GET_PRIV(n,t) (n)
#define RTL_GET_NETDEV(t) struct net_device *dev=(t)->dev;
#define RTL_NAPI_QUOTA(b,d) (b)
static int completes,rearms;
static int complete(void) { completes++; return 0; }
#define RTL_NETIF_RX_COMPLETE(d,n,w) complete()
#define rtl8127_enable_hw_layered_interrupt(t,i) (assert((i)==3),rearms++)
#include "compare.h"
int main(void)
{
    struct pci_dev pci={.vectors=-ENOSPC,.fallback=-ENOSPC};
    struct net_device dev={0};
    struct rtl8127_private tp={.pci_dev=&pci,.dev=&dev};
    struct r8127_napi napi={.priv=&tp,.index=3};
    int stats=allocate_stats(&dev),vectors=rtl8127_try_msi(&tp);
    int irq=open_irq(&tp),zero=rtl8127_poll_msix_other(&napi,0);
    assert(stats==(PATCHED?-ENOMEM:0));
    assert(vectors==(PATCHED?-ENOSPC:1));
    assert(irq==-EBUSY && tp.cleared==PATCHED && tp.freed==1);
    assert(zero==!PATCHED && completes==!PATCHED && rearms==!PATCHED);
    printf("PASS %s: stats error returned=%d, IRQ allocation error returned=%d, RX cleanup=%d, zero-budget completions=%d\n",
           PATCHED?"experimental":"original",stats<0,vectors<0,tp.cleared,completes);
    pci.fallback=1;
    assert(rtl8127_try_msi(&tp)==1 && !tp.features);
    pci.vectors=12;
    assert(rtl8127_try_msi(&tp)==12 && tp.features==RTL_FEATURE_MSIX);
}
