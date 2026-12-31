<?php
// SPDX-License-Identifier: GPL-2.0-only
declare(strict_types=1);
namespace RTL8127;
require $argv[1].'/driver.php';
function disk_free_space(string $dir): float|false {
    if (($GLOBALS['lowSpace']??false) && str_contains($dir,'/boot/')) return 1024;
    return \disk_free_space($dir);
}
function ok($test,$msg) { check($test,$msg); echo "PASS $msg\n"; }
function reject($fn,$msg) {
    try { $fn(); } catch (\Throwable $e) { echo "PASS $msg [".$e->getMessage()."]\n"; return; }
    throw new \RuntimeException("Expected refusal: $msg");
}
class Sim extends Driver {
    public bool $registerInterface=true;
    public array $notices=[];
    public bool $failNotify=false;
    function sendRestartNotice(array $next): void {
        if ($this->failNotify) throw new \RuntimeException('Notification service offline');
        $this->notices[]=$next['sha256'];
    }
    public string $release,$reply='';
    public string $update='bad';
    function downloadPlugin(): string { return $this->update; }
    public array $loaded=[];
    function kernel(): string { return $this->release; }
    function fetch(): string {
        if ($this->reply==='') throw new \RuntimeException('Offline');
        return $this->reply;
    }
    function bind(string $dev,array $r,string $ko): void {
        check($this->root!=='' && str_starts_with($dev,$this->root.'/sys/'),'Outside test root');
        $this->loaded[]=[$r['kernel'],$r['revision']];
        symlink('mock/r8127',$dev.'/driver');
        save($this->root.'/lib/modules/'.$r['kernel'].'/extra/unraid-rtl8127/r8127.ko',$ko);
        if ($this->registerInterface) save($dev.'/net/eth5/carrier',"1\n");
    }
}
$root=$argv[1];
$d=new Sim($root);
$lock=$d->lock();
reject(fn()=>$d->lock(),'Concurrent write blocked');
$all=read($root.'/remote.json');
$future=read($root.'/future.json');
ok($d->pluginUpdate($future)===null,'Plugin auto-install defaults off');
$d->autoPlugin(true);
ok($d->pluginUpdate($all)===null,'No reinstall of same plugin version');
reject(fn()=>$d->pluginUpdate($future),'Automatic plugin update requires matching signed digest');
$d->update='future';
ok(read($d->pluginUpdate($future))==='future','New signed plugin stages for native installation');
$d->autoPlugin(false);
$catalog=obj($all);
foreach ($catalog['records'] as $record) {
    $meta=obj(base64_decode($record['body'],true));
    $versions=$meta['releases'];
    foreach ($versions as $os=>$digest) $revisions[$os]=$meta['revision'];
    if (!isset($versions['7.4.0']) && !isset($versions['7.4.1'])) $extra=$record;
    if (isset($versions['7.4.0'])) $a=$record;
    if (isset($versions['7.4.1'])) $b=$record;
}
$revA=$revisions['7.4.0'];
$revB=$revisions['7.4.1'];
$next=$revB+1;
$first=json_encode(['records'=>[$a]]);
$slot='0000:03:00.0';
$dev=$root.'/sys/bus/pci/devices/'.$slot;
save("$dev/vendor","0x10ec\n");
save("$dev/device","0x8127\n");
save("$dev/driver_override","(null)\n");
save("$root/proc/cmdline","root=boot\n");
save("$root/boot/config/plugins/unraid-rtl8127.plg",'test');
function boot($os) {
    global $root,$d,$dev;
    @unlink($dev.'/driver');
    @unlink($d->run.'/active');
    $d->release=obj(read("$root/images.json"))[$os];
    save("$root/etc/unraid-version",'version="'.$os.'"');
    copy("$root/$os.bzimage","$root/boot/bzimage");
    save("$root/sys/kernel/notes",read("$root/$os.notes"));
    clearstatcache();
}
boot('7.4.0');
ok($d->stage($first)===1 && $d->slot()==='','First install leaves binding disabled');
ok(str_contains($d->status(),'PCIe link  unavailable'),'No made-up PCIe generation without readings');
foreach (['2.5','5.0','8.0','16.0','32.0','64.0','128.0'] as $n=>$rate) {
    save("$dev/current_link_speed","$rate GT/s PCIe\n");
    save("$dev/current_link_width","1\n");
    ok(str_contains($d->pcieLink($dev,'current')[0],'Gen '.($n+1).' x1 '),"PCIe $rate GT/s");
}
save("$dev/current_link_speed","Unknown speed\n");
save("$dev/current_link_width","255\n");
ok($d->pcieLink($dev,'current')[0]==='unavailable','Invalid PCIe speed and width');
save("$dev/current_link_speed","16 GT/s PCIe\n");
save("$dev/max_link_speed","16.0 GT/s PCIe\n");
save("$dev/current_link_width","1\n");
save("$dev/max_link_width","4\n");
ok(str_contains($d->status(),'below the card maximum'),'Narrow PCIe link shown with loader disabled');
save("$dev/max_link_width","1\n");
ok(!str_contains($d->status(),'below the card maximum'),'Equivalent PCIe rates and widths');
save("$root/boot/vers/test/bzimage",read("$root/boot/bzimage"));
save("$root/proc/cmdline","root=boot unraidvers=test");
ok(str_contains($d->status(),'Selected boot branch  6.18.60-Unraid') && $d->current()[0]['kernel']===$d->release,'Alternate boot path checked');
save("$root/proc/cmdline","root=boot unraidvers=../other");
reject(fn()=>$d->current(),'Invalid boot branch');
save("$root/proc/cmdline","root=boot");
save("$root/etc/unraid-version",'version="7.4.2-preview.1"');
reject(fn()=>$d->current(),'Unsupported release channel');
save("$root/etc/unraid-version",'version="7.4.0"');
reject(fn()=>$d->stage(json_encode(['records'=>[$a,$a]])),'Duplicate image rejected');
$badMeta=obj(read($root.'/wrong.json'))['records'][0];
reject(fn()=>$d->stage(json_encode(['records'=>[$extra,$badMeta]])),'Invalid last record rejects the batch');
ok(count(glob($d->base.'/cache/*/*.json'))===1,'No partial cache writes on invalid metadata');
reject(fn()=>$d->early($slot),'No driver binding before opt-in');
$d->configure($slot);
ok(trim(read($d->rule))===RULE,'Opt-in creates only the dedicated rule');
reject(fn()=>$d->early('0000:02:00.0'),'Incorrect PCI address');
save("$root/boot/unraidsafemode",'1');
reject(fn()=>$d->early($slot),'Safe mode flag');
unlink("$root/boot/unraidsafemode");
save("$root/proc/cmdline",'root=boot unraidsafemode');
reject(fn()=>$d->early($slot),'Safe mode command line');
save("$root/proc/cmdline",'root=boot');
save("$dev/driver_override","vfio-pci\n");
reject(fn()=>$d->early($slot),'Reserved PCI function');
save("$dev/driver_override","\n");
$other=$root.'/sys/bus/pci/devices/0000:04:00.0';
save("$other/vendor","0x10ec");
save("$other/device","0x0e10");
reject(fn()=>$d->early($slot),'Second compatible NIC blocked');
save("$other/device","0x8168");
symlink("mock/r8169","$dev/driver");
reject(fn()=>$d->early($slot),'Already bound device preserved');
unlink("$dev/driver");
$d->registerInterface=false;
reject(fn()=>$d->early($slot),'Driver binding without an interface cannot be marked active');
ok(!file_exists($d->run.'/active') && is_link("$dev/driver"),'No false active marker or forced detach');
boot('7.4.0');
$d->loaded=[];
$d->registerInterface=true;
$d->early($slot);
save("$dev/net/eth5/speed","1000\n");
ok(str_contains($d->status(),'Below 10 Gb/s'),'Unexpected 1 Gb/s link visible');
save("$dev/net/eth5/speed","10000\n");
ok(str_contains($d->status(),'Ethernet  eth5 / 10000 Mb/s'),'Ethernet speed independent of PCIe speed');
$d->confirm();
ok(str_contains($d->status(),"rev $revA / confirmed"),'Working boot revision identified');
ok($d->loaded===[['6.18.60-Unraid',$revA]],'Offline first boot selects 7.4.0');
reject(fn()=>$d->early($slot),'Repeated udev add cannot double-load');
save("$root/boot/previous/bzimage",read("$root/boot/bzimage"));
copy("$root/7.4.1.bzimage","$root/boot/bzimage");
ok(str_contains($d->status(),'Waiting for driver'),'Missing pending driver reported');
reject(fn()=>$d->refresh(),'Offline refresh');
$d->reply=substr($all,0,-21);
reject(fn()=>$d->refresh(),'Interrupted catalog transfer');
$d->reply=$all;
$lowSpace=true;
reject(fn()=>$d->refresh(),'Low storage blocks new package');
$lowSpace=false;
ok(str_contains($d->status(),'Rollback  6.18.60-Unraid') && str_contains($d->status(),'Waiting for driver'),'Low storage preserves existing package');
$d->refresh();
ok(!$d->notices && $d->pendingRestart()===null,'Future OS packages do not trigger restart alerts');
ok($d->stage($all)===0 && count($d->loaded)===1,'Automatic staging and reinstallation do not touch live driver');
ok(str_contains($d->status(),'Next boot  6.18.64-Unraid') && str_contains($d->status(),'Rollback  6.18.60-Unraid'),'Pending and previous images checked independently');
reject(fn()=>$d->current(),'Pending image does not match running kernel');
boot('7.4.0');
$d->early($slot);
ok(end($d->loaded)===['6.18.60-Unraid',$revA],'Deferred OS upgrade reboots offline');
boot('7.4.1');
copy("$root/7.4.0.notes","$root/sys/kernel/notes");
reject(fn()=>$d->early($slot),'Wrong running build ID');
copy("$root/7.4.1.notes","$root/sys/kernel/notes");
$d->early($slot);
ok(end($d->loaded)===['6.18.64-Unraid',$revB],'Offline 7.4.1 upgrade');
save("$dev/net/eth5/carrier","0");
ok(str_contains($d->status(),'eth5 / no carrier'),'Ignore stale speed on link loss');
reject(fn()=>$d->confirm(),'No confirmation without link');
save("$dev/net/eth5/carrier","1");
$d->confirm();
$id=sha("$root/boot/bzimage");
$path=$d->base."/cache/$id/".sprintf("%09d.json",$revB);
save($path,json_encode($a));
ok($d->stage($all)===1,'Repair misplaced signed cache entry');
save($path,'broken');
reject(fn()=>$d->confirm(),'Damaged cached driver cannot become a fallback');
reject(fn()=>$d->current(),'Corrupt cache entry');
ok($d->stage($all)===1,'Verified catalog repairs corrupt cache');
$bad=$b;
$bad['sig'][0]=$bad['sig'][0]==='A'?'B':'A';
reject(fn()=>$d->stage(json_encode(['records'=>[$bad]])),'Damaged signature');
reject(fn()=>$d->stage(read($root.'/wrong.json')),'Signed package with mismatched vermagic');
$d->reply=read($root.'/new.json');
$d->refresh();
ok(!$d->notices && !str_contains($d->status(),'Restart required'),'Same binary in a new revision stays quiet');
// Model an earlier running module while the real signed replacement is on disk.
$active=read($d->run.'/active');
$old=obj($active);
$old[4]=hash('sha256','simulated older binary');
save($d->run.'/active',json_encode($old));
$d->failNotify=true;
$d->refresh();
ok(!$d->notices && str_contains($d->status(),'Restart notification failed'),'Failed alert leaves staging intact');
$d->failNotify=false;
$d->refresh();
$d->refresh();
ok($d->notices===[$d->current()[0]['sha256']] && str_contains($d->status(),'Restart required to activate Realtek RTL8127'),
   'Repeated checks deliver one restart notice and a persistent status reminder');
copy("$root/7.4.0.bzimage","$root/boot/bzimage");
ok($d->pendingRestart()===null,'Different pending image suppresses reminder');
copy("$root/7.4.1.bzimage","$root/boot/bzimage");
unlink("$dev/driver");
ok($d->pendingRestart()===null,'No restart reminder for a detached adapter');
symlink('mock/r8127',"$dev/driver");
save($d->run.'/active',$active);
$d->reply=$all;
ok($d->stage($all)===0 && $d->current()[0]['revision']===$next,'Older catalog cannot downgrade a signed revision');
boot('7.4.1');
$d->early($slot);
ok(end($d->loaded)[1]===$next,'New revision is tried on reboot');
ok(!str_contains($d->status(),'Restart required') && count($d->notices)===1,'Reminder clears after boot and ignores the older fallback');
$d->refresh();
ok(($d->state($id)['trial']??0)===$next && $d->state($id)['good']===$revB,'Catalog refresh cannot confirm a trial');
copy("$root/7.4.0.bzimage","$root/boot/bzimage");
reject(fn()=>$d->retry(),'Retry never resets an unrelated pending image');
boot('7.4.1');
$d->early($slot);
ok(end($d->loaded)[1]===$revB,'Unconfirmed update returns to last confirmed revision');
$d->retry();
ok($d->current()[0]['revision']===$next,'Explicit retry enables the blocked revision');
boot('7.4.1');
$d->early($slot);
$d->confirm();
ok($d->state($id)['good']===$next && !isset($d->state($id)['trial']),'Confirmed trial becomes the fallback');
$statePath=$d->base."/cache/$id/state";
$valid=read($statePath);
save($statePath,'{"trial":"invalid"}');
reject(fn()=>$d->current(),'Invalid recovery state blocks an unsafe selection');
save($statePath,$valid);
$d->reply='';
foreach (obj(read("$root/images.json")) as $os=>$kernel) {
    if (in_array($os,['7.4.0','7.4.1'],true)) continue;
    boot($os);
    $d->early($slot);
    ok(end($d->loaded)===[$kernel,$revisions[$os]],"Offline $os selects $kernel");
    $d->confirm();
}
boot('7.4.0');
$d->early($slot);
ok(end($d->loaded)===['6.18.60-Unraid',$revA],'Offline OS rollback');
save("$root/boot/bzimage",'changed');
ok(str_contains($d->status(),'Waiting for driver'),'Image changed after preflight');
save(dirname($d->rule).'/other.rules','preserve');
$d->configure('off');
ok(!file_exists($d->rule) && read(dirname($d->rule).'/other.rules')==='preserve' && is_file($path),'Disable keeps cache and unrelated rules');
