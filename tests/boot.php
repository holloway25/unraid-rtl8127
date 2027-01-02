<?php
// SPDX-License-Identifier: GPL-2.0-only
declare(strict_types=1);
namespace RTL8127;
require $argv[1].'/driver.php';
function unlink(string $path): bool {
    if (($GLOBALS['cannotDeleteChoice']??false) && str_ends_with($path,'/selection')) return false;
    return \unlink($path);
}
function hash_file(string $algo,string $file): string|false {
    if (($GLOBALS['hashFault']??false) && str_ends_with($file,'/selection')) return false;
    return \hash_file($algo,$file);
}
function disk_free_space(string $dir): float|false {
    if (($GLOBALS['lowRun']??false) && str_contains($dir,'/run/')) return 1024;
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
    public bool $loseStorageOnFetch=false;
    public string $unpackFailure='';
    function unpack(array $r): string {
        if ($this->unpackFailure!=='') throw new \RuntimeException($this->unpackFailure);
        return parent::unpack($r);
    }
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
        if ($this->loseStorageOnFetch)
            check(rename($this->root.'/boot',$this->root.'/detached'),'Cannot detach storage during download');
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
$experiments=obj(read($root.'/seed.json'))['experimental']??[];
$bundle=$d->base.'/experimental.json';
$choice=$d->base.'/selection';
function checkCoverage(Sim $d,array $experiments): void {
    $active=$d->active();
    $id=$active[1];
    if (isset($experiments[$id])) return;
    foreach (['once','enable'] as $mode) {
        $error='';
        try { $d->selectExperimental($mode); } catch (\Throwable $e) { $error=$e->getMessage(); }
        ok($error==='No Experimental build for this image' && !is_file($d->base.'/selection') &&
           !isset($active[5]) && $active===$d->active() && $d->current()[0]['sha256']===$active[4],
           $active[3]." Standard stays active and $mode is unavailable for this image");
    }
}
$all=read($root.'/remote.json');
$future=read($root.'/future.json');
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
save($d->base.'/driver.php',read("$root/driver.php"));
$mgmt=$root.'/sys/bus/pci/devices/0000:01:00.0';
save("$mgmt/vendor","0x15b3\n");
save("$mgmt/device","0x1017\n");
save("$mgmt/net/eth0/carrier","1\n");
symlink('mock/mlx5_core',"$mgmt/driver");
function boot($os) {
    global $root,$d,$dev;
    @unlink($dev.'/driver');
    @unlink($d->run.'/active');
    @unlink($d->run.'/attempted');
    @unlink($d->run.'/fallback');
    @unlink($d->run.'/cancel-pending');
    $d->release=obj(read("$root/images.json"))[$os];
    save("$root/etc/unraid-version",'version="'.$os.'"');
    copy("$root/$os.bzimage","$root/boot/bzimage");
    save("$root/sys/kernel/notes",read("$root/$os.notes"));
    clearstatcache();
}
boot('7.4.0');
ok($d->pluginUpdate($future)===null,'Plugin auto-install defaults off');
$d->autoPlugin(true);
ok($d->pluginUpdate($all)===null,'No reinstall of same plugin version');
reject(fn()=>$d->pluginUpdate($future),'Automatic plugin update requires matching signed digest');
$d->update='future';
ok(read($d->pluginUpdate($future))==='future','New signed plugin stages for native installation');
$d->autoPlugin(false);
save($bundle,json_encode($experiments));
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
reject(fn()=>$d->configure($slot),'Cannot enable a reserved adapter');
save("$dev/driver_override","\n");
$other=$root.'/sys/bus/pci/devices/0000:04:00.0';
save("$other/vendor","0x10ec");
save("$other/device","0x0e10");
reject(fn()=>$d->early($slot),'Second compatible NIC blocked');
save("$other/device","0x8127");
reject(fn()=>$d->configure($slot),'Two RTL8127 controllers require separate tests');
save("$other/device","0x8168");
symlink("mock/r8169","$dev/driver");
reject(fn()=>$d->onAdd($slot),'Already bound device preserved');
ok(is_file($d->run.'/error') && readlink("$dev/driver")==='mock/r8169','Stock binding survives a lost boot race');
unlink("$dev/driver");
$d->registerInterface=false;
reject(fn()=>$d->early($slot),'Driver binding without an interface cannot be marked active');
ok(!file_exists($d->run.'/active') && is_link("$dev/driver"),'No false active marker or forced detach');
boot('7.4.0');
$d->loaded=[];
$d->registerInterface=true;
$d->onAdd($slot);
$d->onAdd($slot);
$d->onAdd('0000:01:00.0');
ok(!file_exists($d->run.'/error') && count($d->loaded)===1,'Repeated and unrelated events leave successful boot status intact');
ok(readlink("$mgmt/driver")==='mock/mlx5_core' && trim(read("$mgmt/net/eth0/carrier"))==='1','Separate Mellanox management link preserved');
save("$dev/net/eth5/speed","1000\n");
ok(str_contains($d->status(),'Below 10 Gb/s'),'Unexpected 1 Gb/s link visible');
save("$dev/net/eth5/speed","10000\n");
ok(str_contains($d->status(),'Ethernet  eth5 / 10000 Mb/s'),'Ethernet speed independent of PCIe speed');
$d->confirm();
checkCoverage($d,$experiments);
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
$d->loseStorageOnFetch=true;
reject(fn()=>$d->refresh(),'Disappearing storage during download blocks staging');
$d->loseStorageOnFetch=false;
ok(!file_exists("$root/boot") && rename("$root/detached","$root/boot"),'Refresh never creates a temporary boot tree');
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
$id=sha("$root/boot/bzimage");
$hasTrial=isset($experiments[$id]);
if ($hasTrial) {
    reject(fn()=>$d->selectExperimental('enable'),'Direct activation requires confirmed Standard');
}
$d->confirm();
checkCoverage($d,$experiments);
// A corrupt offline image must remain blocked without stopping scheduled updates.
$other=$d->decode($a)['image'];
$otherState=$d->base."/cache/$other/state";
$oldState=read($otherState);
save($otherState,'invalid');
$d->autoPlugin(true);
$d->reply=$future;
ok(read($d->pluginUpdate($d->refresh()))==='future','Scheduled update survives unrelated invalid recovery history');
ok(str_contains(read($d->run.'/refresh'),$other.': Invalid recovery state') &&
   str_contains($d->status(),$other) && $d->current()[0]['image']===$id && read($otherState)==='invalid',
   'Refresh names the damaged image and leaves both histories alone');
reject(fn()=>$d->choose($other),'Damaged image remains blocked at boot');
$d->autoPlugin(false);
$d->reply=$all;
save($otherState,$oldState);
if ($hasTrial) {
    $good=$d->state($id);
    $record=$experiments[$id];
    $trial=$d->decode($record,2);
    foreach (['once','enable'] as $request) {
        $d->selectExperimental($request);
        $originalChoice=read($choice);
        boot('7.4.1');
        $cannotDeleteChoice=$lowSpace=$hashFault=true;
        $d->onAdd($slot);
        $cannotDeleteChoice=$lowSpace=$hashFault=false;
        ok(read($d->run.'/cancel-pending')==='unreadable' && !isset($d->active()[5]),
           "$request combined storage fault boots Standard with unknown identity");
        $d->retryCancellation();
        $d->refresh();
        ok(str_contains($d->status(),'cancellation pending') && read($choice)===$originalChoice,
           "$request becoming readable cannot silently dismiss cancellation");
        reject(fn()=>$d->selectExperimental($request),"$request cannot bypass unresolved cancellation");
        save($d->run.'/cancel-pending','truncated');
        $d->retryCancellation();
        ok(str_contains($d->status(),'cancellation pending'),"$request damaged marker still requires Standard");
        $d->standard();
        ok(!is_file($choice) && !is_file($d->run.'/cancel-pending') && is_file($d->run.'/attempted'),
           "$request explicit Standard clears the request without permitting another boot attempt");
        boot('7.4.1');
        $d->early($slot);
        ok(!isset($d->active()[5]) && !is_file($choice),"$request stays Standard on the next boot");
        $d->selectExperimental($request);
        $originalChoice=read($choice);
        boot('7.4.1');
        $cannotDeleteChoice=$lowSpace=true;
        $d->onAdd($slot);
        $cannotDeleteChoice=$lowSpace=false;
        $marker=$d->run.'/cancel-pending';
        $fingerprint=read($marker);
        foreach (["$root/boot",$d->base] as $directory) {
            check(rename($directory,"$root/detached"),'Cannot detach test storage');
            $d->retryCancellation();
            reject(fn()=>$d->standard(),"$request explicit cancellation refuses lost storage");
            reject(fn()=>$d->refresh(),"$request refresh refuses lost storage");
            reject(fn()=>$d->stage($all,true),"$request installation cannot substitute a temporary cache");
            ok(!file_exists($directory) && read($marker)===$fingerprint &&
               str_contains($d->status(),'cancellation pending') && str_contains(read($d->run.'/refresh'),'Boot storage unavailable'),
               "$request storage loss preserves warning and creates no temporary packages");
            check(rename("$root/detached",$directory),'Cannot restore test storage');
        }
        ok(read($choice)===$originalChoice,"$request disappeared storage kept the original selection");
        $d->refresh();
        ok(!file_exists($choice) && !is_file($marker),"$request verified storage recovery retries cleanup");
        boot('7.4.1');
        $d->early($slot);
        ok(!isset($d->active()[5]),"$request reboot after cleanup stays Standard");
        foreach ([false,true] as $readOnly) {
            $d->selectExperimental($request);
            $savedChoice=read($choice);
            boot('7.4.1');
            $cannotDeleteChoice=true;
            $lowSpace=$readOnly;
            $d->onAdd($slot);
            $count=count($d->loaded);
            $label=$request.($readOnly?' read-only storage':' deletion failure');
            ok(!isset($d->active()[5]) && $d->active()[2]===$revB && is_file($d->run.'/attempted'),
                "$label loads verified Standard with a spent boot attempt");
            ok(read($choice)===($readOnly?$savedChoice:'[]') && str_contains($d->status(),'cancellation pending') &&
               !str_contains($d->status(),'Driver choice  Experimental'),"$label reports outstanding cleanup");
            $d->onAdd($slot);
            ok(count($d->loaded)===$count,"$label duplicate event ignored");
            $d->retryCancellation();
            ok(is_file($choice),"$label retained while storage failure persists");
            $cannotDeleteChoice=$lowSpace=false;
            $reply=$d->reply;
            $d->reply='';
            reject(fn()=>$d->refresh(),"$label cleanup runs even when offline");
            $d->reply=$reply;
            ok(!is_file($choice) && !is_file($d->run.'/cancel-pending') && is_file($d->run.'/attempted'),
                "$label cleanup completed without allowing another attempt");
            boot('7.4.1');
            $d->early($slot);
            ok(!isset($d->active()[5]),"$label writable boot stays Standard");
        }
        $d->selectExperimental($request);
        boot('7.4.1');
        $cannotDeleteChoice=true;
        $d->onAdd($slot);
        $cannotDeleteChoice=false;
        boot('7.4.1');
        $d->onAdd($slot);
        ok(!isset($d->active()[5]) && !is_file($choice),"$request invalidated even if cleanup waited until reboot");
    }
    foreach (['once','enable','keep'] as $oldMode) {
        save($choice,json_encode([$slot,$id,str_repeat('a',64),$oldMode]));
        boot('7.4.1');
        $d->early($slot);
        ok(!isset($d->active()[5]) && !is_file($choice) && $d->state($id)===$good,
           "Replacing an Experimental build invalidates the previous $oldMode hash and preserves Standard");
    }
    reject(fn()=>$d->stage(json_encode(['records'=>[$record]])),'Experimental cannot enter Standard feed');
    reject(fn()=>$d->decode($b,2),'Standard cannot impersonate Experimental');
    reject(fn()=>$d->selectExperimental('keep'),'Cannot keep a driver before trying it');
    foreach (['once','enable'] as $request) {
        foreach (['bound','reserved','wrong-build','missing-plugin'] as $reason) {
            $d->selectExperimental($request);
            boot('7.4.1');
            save("$root/boot/unraidsafemode",'1');
            reject(fn()=>$d->onAdd($slot),"Safe Mode leaves $request untouched");
            unlink("$root/boot/unraidsafemode");
            $d->onAdd('0000:01:00.0');
            ok(is_file($choice) && !file_exists($d->run.'/attempted'),'Unrelated event and Safe Mode preserve the selection');
            $plg="$root/boot/config/plugins/unraid-rtl8127.plg";
            if ($reason==='missing-plugin') unlink($plg);
            if ($reason==='bound') symlink('mock/r8169',"$dev/driver");
            if ($reason==='reserved') save("$dev/driver_override","vfio-pci\n");
            if ($reason==='wrong-build') copy("$root/7.4.0.notes","$root/sys/kernel/notes");
            $before=count($d->loaded);
            reject(fn()=>$d->onAdd($slot),"$request rejected during preflight ($reason)");
            @unlink("$dev/driver");
            if ($reason==='missing-plugin') save($plg,'test');
            save("$dev/driver_override","\n");
            copy("$root/7.4.1.notes","$root/sys/kernel/notes");
            $d->onAdd($slot);
            ok(!is_file($choice) && count($d->loaded)===$before && is_file($d->run.'/error'),
               "$request expired, duplicate event ignored ($reason)");
            boot('7.4.1');
            $d->onAdd($slot);
            ok(!isset($d->active()[5]) && !is_file($choice),"No unexpected $request on later boot ($reason)");
        }
    }
    $confirmPath=$d->base.'/confirmed';
    $confirmRecord=read($confirmPath);
    unlink($confirmPath);
    ok(str_contains($d->status(),'awaiting confirmation'),'Legacy package history does not imply link confirmation');
    reject(fn()=>$d->selectExperimental('enable'),'Legacy Standard confirmation requires a fresh link check');
    $d->confirm();
    ok($d->confirmed($id,$revB,$d->active()[4]) && obj(read($confirmPath))['slot']===$slot,'Reconfirming the same revision records the exact adapter and module');
    $otherHash=obj($confirmRecord);
    $otherHash['images'][$id][$revB]=str_repeat('0',64);
    save($confirmPath,json_encode($otherHash));
    reject(fn()=>$d->selectExperimental('once'),'A different module hash cannot inherit a link check');
    $d->confirm();
    $original=$slot;
    foreach (['0000:05:00.0',$original] as $moved) {
        $d->configure('off');
        boot('7.4.1');
        $destination=dirname($dev).'/'.$moved;
        check(rename($dev,$destination),'Cannot relocate fixture');
        $dev=$destination;
        $slot=$moved;
        $d->configure($slot);
        $d->onAdd($slot);
        ok(str_contains($d->status(),'awaiting confirmation') && $d->state($id)===$good,
           'Changing adapter keeps cached revision history without link approval');
        reject(fn()=>$d->selectExperimental('enable'),'A moved adapter must confirm Standard first');
        $d->confirm();
        ok(str_contains($d->status(),"rev $revB / confirmed"),'New adapter confirmation accepted');
    }
    reject(fn()=>$d->selectExperimental('unknown'),'Invalid Experimental action rejected');
    save("$dev/net/eth5/carrier","0");
    reject(fn()=>$d->selectExperimental('enable'),'Direct enable requires the working Standard link');
    save("$dev/net/eth5/carrier","1");
    $d->selectExperimental('enable');
    ok(!isset($d->active()[5]) && obj(read($choice))[3]==='enable','Direct enable leaves the running Standard driver intact');
    $d->standard();
    ok(!is_file($choice),'Pending direct activation can be cancelled');
    $d->selectExperimental('enable');
    boot('7.4.1');
    $d->early($slot);
    ok($d->active()[4]===$trial['sha256'] && obj(read($choice))[3]==='keep','Direct activation becomes persistent after successful binding');
    boot('7.4.1');
    $d->early($slot);
    ok(isset($d->active()[5]) && $d->state($id)===$good,'Direct enable persists without touching Standard history');
    $d->standard();
    boot('7.4.1');
    $d->early($slot);
    ok(!isset($d->active()[5]),'Switch back from direct activation');
    $d->selectExperimental('enable');
    boot('7.4.1');
    $d->registerInterface=false;
    unlink("$dev/net/eth5/carrier");
    unlink("$dev/net/eth5/speed");
    rmdir("$dev/net/eth5");
    reject(fn()=>$d->early($slot),'Direct activation without an interface fails');
    $d->registerInterface=true;
    boot('7.4.1');
    $d->early($slot);
    ok(!is_file($choice) && !isset($d->active()[5]),'Failed direct activation restores Standard at next boot');
    save("$dev/net/eth5/speed","10000\n");
    $d->selectExperimental('once');
    ok(!isset($d->active()[5]) && is_file($choice),'Selecting a trial leaves the live driver untouched');
    $d->standard();
    ok(!is_file($choice),'Cancel before restart');
    $d->selectExperimental('once');
    boot('7.4.1');
    $d->early($slot);
    ok($d->active()[4]===$trial['sha256'] && !is_file($choice),'One-shot loads the pinned Experimental module and consumes selection');
    $liveTrial=$d->active();
    $trialFile=$root.'/lib/modules/'.$d->kernel().'/extra/unraid-rtl8127/r8127.ko';
    $liveBytes=read($trialFile);
    foreach (['revision','hash'] as $changed) {
        $stale=$liveTrial;
        if ($changed==='revision') $stale[2]--;
        else {
            save($trialFile,'previous module');
            $stale[4]=sha($trialFile);
        }
        save($d->run.'/active',json_encode($stale));
        $status=$d->status();
        ok(str_contains($status,'Select the new Experimental revision separately') &&
           !str_contains($status,'unless you keep Experimental'),"Superseded $changed cannot offer Keep");
        reject(fn()=>$d->selectExperimental('keep'),"Backend rejects superseded $changed");
        ok(!is_file($choice),"Rejected Keep preserves Standard return for stale $changed");
        save($trialFile,$liveBytes);
        save($d->run.'/active',json_encode($liveTrial));
    }
    reject(fn()=>$d->confirm(),'Standard confirmation blocked during Experimental');
    ok($d->state($id)===$good && $d->pendingRestart()===null,'Trial preserves Standard confirmation history and update alerts');
    boot('7.4.1');
    $d->early($slot);
    ok(!isset($d->active()[5]),'Unconfirmed Experimental reverts automatically');
    $d->selectExperimental('once');
    boot('7.4.1');
    $d->early($slot);
    save("$dev/net/eth5/carrier","0");
    reject(fn()=>$d->selectExperimental('keep'),'Cannot keep Experimental with link down');
    save("$dev/net/eth5/carrier","1");
    $d->selectExperimental('keep');
    boot('7.4.1');
    $d->early($slot);
    ok(isset($d->active()[5]) && is_file($choice),'Keep Experimental persists for the exact image');
    boot('7.4.1');
    save("$dev/driver_override","vfio-pci\n");
    reject(fn()=>$d->onAdd($slot),'Kept selection respects an existing reservation');
    save("$dev/driver_override","\n");
    ok(is_file($choice),'Kept selection survives preflight failure');
    boot('7.4.1');
    unlink($confirmPath);
    $d->onAdd($slot);
    ok(isset($d->active()[5]),'Previously kept exact selection survives a legacy upgrade');
    save($confirmPath,$confirmRecord);
    $d->standard();
    boot('7.4.1');
    $d->early($slot);
    ok(!isset($d->active()[5]) && $d->state($id)===$good,'Switching back restores intact Standard');
    $d->selectExperimental('once');
    save($bundle,'broken');
    boot('7.4.1');
    $d->early($slot);
    ok(!isset($d->active()[5]) && !is_file($choice),'Damaged trial falls back before binding');
    save($bundle,json_encode($experiments));
    $d->selectExperimental('once');
    boot('7.4.0');
    $d->early($slot);
    ok(!isset($d->active()[5]) && !is_file($choice),'OS rollback cannot inherit another image trial');
    boot('7.4.1');
    $d->early($slot);
    $d->selectExperimental('once');
    boot('7.4.1');
    $d->registerInterface=false;
    unlink("$dev/net/eth5/carrier");
    unlink("$dev/net/eth5/speed");
    rmdir("$dev/net/eth5");
    reject(fn()=>$d->early($slot),'Failed Experimental probe');
    $d->registerInterface=true;
    boot('7.4.1');
    $d->early($slot);
    ok(!isset($d->active()[5]) && $d->state($id)===$good,'Failed trial cannot retry itself');
    $d->selectExperimental('once');
    $d->configure('off');
    ok(!is_file($choice),'Disabling the loader clears the trial');
    $d->configure($slot);
}
$path=$d->base."/cache/$id/".sprintf("%09d.json",$revB);
$cacheHash=sha($path);
foreach (['Low space','xz failed','modinfo failed'] as $failure) {
    $lowRun=$failure==='Low space';
    $d->unpackFailure=$lowRun?'':$failure;
    $error='';
    try { $d->current(); } catch (\Throwable $e) { $error=$e->getMessage(); }
    $lowRun=false;
    $d->unpackFailure='';
    ok(str_contains($error,$failure) && !str_contains($error,'Restore signed') &&
       $d->current()[0]['revision']===$revB && sha($path)===$cacheHash,
       "$failure on a valid signed driver preserves the real error without historical recovery advice");
}
boot('7.4.1');
unlink($path);
reject(fn()=>$d->onAdd($slot),'Missing confirmed package causes a boot error');
$hint=$d->repairHint($id,$revB);
$otherHint=$d->repairHint($other,$revA);
$errorPath=$d->run.'/error';
$bootError=read($errorPath);
ok(str_contains($bootError,$hint),'Real missing driver provides offline instructions');
save($errorPath,'09:45 UTC '.$bootError.'. '.$otherHint);
$d->reply=$all;
$d->refresh();
ok(!str_contains($d->status(),$hint) && str_contains(read($errorPath),'09:45 UTC '.explode('. Restore',$bootError)[0]) &&
   str_contains(read($errorPath),$otherHint) && str_contains(read($d->run.'/refresh'),'1 new or repaired') &&
   $d->current()[0]['revision']===$revB,'Online repair clears only matching advice and preserves the boot failure');
$d->onAdd($slot);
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
save($path,'damaged');
reject(fn()=>$d->current(),'A replacement trial requires an intact working fallback');
$history=$d->state($id);
foreach (['damaged','missing'] as $type) {
    if ($type==='missing') unlink($path);
    $d->refresh();
    $hint="Restore signed Standard revision $revB for image $id";
    ok(str_contains(read($d->run.'/refresh'),$hint) && str_contains($d->status(),$hint),
       "A newer-only catalog reports the exact $type fallback");
    $otherWarning=$d->repairHint($other,$revA);
    $refreshLog=read($d->run.'/refresh');
    save($d->run.'/refresh',$refreshLog.'. '.$otherWarning);
    save($d->run.'/error','Boot failed. '.$d->repairHint($id,$revB));
    reject(fn()=>$d->restore($root.'/new.json',$id,$revB),'Newer-only recovery catalog cannot supply the fallback');
    reject(fn()=>$d->restore($root.'/new.json',$id,$next),'An unconfirmed revision cannot be imported as confirmed');
    save("$root/bad-restore.json",json_encode(['records'=>[$bad]]));
    reject(fn()=>$d->restore($root.'/bad-restore.json',$id,$revB),'Unsigned fallback refused');
    save("$root/bad-restore.json",json_encode(['records'=>[$a]]));
    reject(fn()=>$d->restore($root.'/bad-restore.json',$id,$revB),'Wrong image refused');
    reject(fn()=>$d->current(),'Refused recovery leaves replacement blocked');
    ok($d->restore($root.'/remote.json',$id,$revB)===1 && $d->state($id)===$history &&
       $d->current()[0]['revision']===$next,"Offline import repairs only the $type signed fallback without promotion");
    $expected=explode('. Restore signed Standard',$refreshLog)[0].'. '.$otherWarning;
    ok(read($d->run.'/refresh')===$expected && !str_contains($d->status(),$hint) &&
       str_contains($d->status(),$otherWarning) && str_contains($d->status(),'Boot failed'),
       "Repair of $type fallback clears only its own hint and retains the refresh time");
    unlink($d->run.'/error');
    ok($d->restore($root.'/remote.json',$id,$revB)===0,'Repeat recovery is a no-op');
}
ok(!$d->notices && !str_contains($d->status(),'Restart required'),'Same binary in a new revision stays quiet');
// Model an earlier running module while the real signed replacement is on disk.
$active=read($d->run.'/active');
$old=obj($active);
$old[4]=hash('sha256','simulated older binary');
save($d->run.'/active',json_encode($old));
$module="$root/lib/modules/".$d->kernel().'/extra/unraid-rtl8127/r8127.ko';
$moduleBytes=read($module);
ok($d->pendingRestart()===null && str_contains($d->status(),'Driver file changed'),'Mismatched reloader file blocks restart advice');
save($module,'simulated older binary');
save($d->base.'/driver.php','outdated');
ok($d->pendingRestart()===null && str_contains($d->status(),'Loader not ready'),'Stale boot script suppresses restart advice');
save($d->base.'/driver.php',read("$root/driver.php"));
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
ok(str_contains($d->status(),'Cannot verify active driver') && !str_contains($d->status(),'Loaded at boot'),'Lost second-pass binding clears verified status');
symlink('mock/r8127',"$dev/driver");
save($module,$moduleBytes);
save($d->run.'/active',$active);
$d->reply=$all;
ok($d->stage($all)===0 && $d->current()[0]['revision']===$next,'Older catalog cannot downgrade a signed revision');
$statePath=$d->base."/cache/$id/state";
$originalState=read($statePath);
boot('7.4.1');
$d->early($slot);
ok($d->active()[2]===$next,'Replacement active before loss of history');
unlink($statePath);
$d->reply=read($root.'/new.json');
$d->refresh();
reject(fn()=>$d->confirm(),'Running replacement cannot reconstruct missing history as its own confirmation');
$identity=read($d->base.'/confirmed');
$wrong=obj($identity);
$wrong['slot']='0000:08:00.0';
save($d->base.'/confirmed',json_encode($wrong));
ok($d->state($id)===[],'Another adapter cannot supply the missing history');
$wrong=obj($identity);
$wrong['images'][$id][$revB]=str_repeat('0',64);
save($d->base.'/confirmed',json_encode($wrong));
reject(fn()=>$d->current(),'Missing state requires the exact surviving module hash');
save($d->base.'/confirmed',$identity);
unlink($path);
reject(fn()=>$d->current(),'Missing history and missing fallback never promote the replacement');
ok($d->restore($root.'/remote.json',$id,$revB)===1 && !file_exists($statePath),
   'Offline repair with surviving confirmation preserves the history barrier');
foreach ([1,2] as $cycle) {
    boot('7.4.1');
    $d->onAdd($slot);
    $d->refresh();
    ok($d->active()[2]===$revB && $d->current()[0]['revision']===$revB && !file_exists($statePath)
       && str_contains($d->status(),'Recovery history missing') && $d->pendingRestart()===null,
       "Missing history boot $cycle stays on the exact fallback across refresh");
}
if ($hasTrial) reject(fn()=>$d->selectExperimental('once'),'Experimental waits for history repair');
$d->confirm();
ok($d->state($id)===['good'=>$revB,'previous'=>0,'trial'=>$next] && $d->current()[0]['revision']===$revB,
   'Reconfirming the fallback reconstructs history with the staged replacement blocked');
boot('7.4.1');
$d->early($slot);
ok($d->active()[2]===$revB,'Repaired history still requires explicit retry');
$beforeRetry=read($statePath);
$d->retry();
ok(read($statePath)===$beforeRetry && $d->current()[0]['revision']===$next &&
   str_contains($d->status(),'One retry pending'),'Retry keeps the trial barrier and grants one exact attempt');
reject(fn()=>$d->retry(),'Already queued retry cannot be replaced');
$d->configure('off');
$d->configure($slot);
ok($d->current()[0]['revision']===$revB,'Disabling the loader revokes a pending retry');
// Restore the independent low-space test to a first replacement attempt.
save($statePath,$originalState);
$d->reply=$all;
boot('7.4.1');
$lowSpace=true;
$d->early($slot);
$lowSpace=false;
ok($d->active()[2]===$revB && read($statePath)===$originalState &&
   str_contains($d->status(),"Using verified Standard revision $revB") && str_contains($d->status(),'Low space'),
   'Low boot space after staging selects the verified fallback and reports the reason');
ok($d->current()[0]['revision']===$next,'Replacement stays staged after storage recovery');
boot('7.4.1');
$d->early($slot);
$d->stage(read($root.'/later.json'));
$later=$next+1;
$laterPath=dirname($path).'/'.sprintf('%09d.json',$later);
ok(is_file($laterPath) && $d->current()[0]['revision']===$revB &&
   $d->state($id)['trial']===$next && str_contains($d->status(),'Recovery boot required'),
   'Newer revision stays cached behind the recovery barrier');
boot('7.4.1');
$d->registerInterface=false;
unlink("$dev/net/eth5/carrier");
if (is_file("$dev/net/eth5/speed")) unlink("$dev/net/eth5/speed");
rmdir("$dev/net/eth5");
reject(fn()=>$d->early($slot),'Failed fallback probe cannot complete recovery');
ok($d->current()[0]['revision']===$revB && $d->state($id)['trial']===$next,
   'Failed recovery cannot release an untested update');
$d->registerInterface=true;
boot('7.4.1');
$d->early($slot);
ok($d->active()[2]===$revB && $d->state($id)['trial']===$next,
   'Recovery boots the verified confirmed driver without replacing the trial marker');
ok($d->current()[0]['revision']===$later && str_contains($d->status(),'Recovery boot completed'),
   'Only completed recovery allows a later revision');
reject(fn()=>$d->retry(),'Cannot retry an older trial over a newer queued revision');
boot('7.4.1');
$d->early($slot);
ok($d->active()[2]===$later && $d->state($id)['trial']===$later && $d->current()[0]['revision']===$revB,
   'New revision gets a fresh recovery barrier');
$target=read($laterPath);
$trialPath=dirname($path).'/'.sprintf('%09d.json',$next);
$intermediate=read($trialPath);
boot('7.4.1');
$d->early($slot);
$barrier=read($statePath);
ok($d->active()[2]===$revB && $d->current()[0]['revision']===$revB,
   'Without retry both failed revisions remain blocked');
$ticket=$d->base.'/recovered/'.$id;
$fourth=dirname($path).'/'.sprintf('%09d.json',$later+1);
foreach (['kernel','build','both','missing fallback','damaged replacement','only older record'] as $case) {
    $d->retry();
    $saved=read($ticket);
    boot('7.4.1');
    if ($case!=='build') $d->release='6.18.999-Unraid';
    if ($case!=='kernel') copy("$root/7.4.0.notes","$root/sys/kernel/notes");
    if (in_array($case,['missing fallback','only older record'],true)) unlink($path);
    if (in_array($case,['damaged replacement','only older record'],true)) save($laterPath,'damaged');
    $before=count($d->loaded);
    reject(fn()=>$d->onAdd($slot),"Refuse mismatched running kernel ($case)");
    ok(count($d->loaded)===$before && !is_file($d->run.'/active') && !is_file($d->run.'/attempted') &&
       read($ticket)===$saved && read($statePath)===$barrier &&
       str_contains(read($d->run.'/error'),'retry retained'),"Mismatch preserves exact retry and barrier ($case)");
    if (!is_file($path)) $d->restore($root.'/remote.json',$id,$revB);
    save($laterPath,$target);
    boot('7.4.1');
    $d->onAdd($slot);
    ok($d->active()[2]===$later && !is_file($ticket),"Matching kernel spends the retained retry ($case)");
    boot('7.4.1');
    $d->onAdd($slot);
    ok($d->active()[2]===$revB,"Unconfirmed replacement falls back after retained retry ($case)");
}
foreach ([false,true] as $newer) {
    $label=$newer?'with a newer package':'without a newer package';
    $d->retry();
    $saved=read($ticket);
    if ($newer) $d->stage(read($root.'/queued.json'));
    $d->status($canRetry);
    ok(!$canRetry && $d->current()[0]['revision']===$later && read($ticket)===$saved,
       "Preview leaves retry intact $label");
    reject(fn()=>$d->confirm(),"Redundant link confirmation refused $label");
    ok(read($ticket)===$saved && read($statePath)===$barrier && $d->current()[0]['revision']===$later,
       "Confirmation leaves exact retry and history intact $label");
    boot('7.4.1');
    $d->onAdd($slot);
    ok($d->active()[2]===$later && !is_file($ticket),"Exact authorised retry boots once $label");
    if ($newer) unlink($fourth);
    boot('7.4.1');
    $d->onAdd($slot);
    ok($d->active()[2]===$revB,"Unconfirmed retry falls back $label");
}
foreach ([false,true] as $both) {
    $label=$both?'both packages absent':'only fallback absent';
    $d->retry();
    $saved=read($ticket);
    boot('7.4.1');
    save("$root/boot/unraidsafemode",'1');
    reject(fn()=>$d->early($slot),"Safe Mode ignores a retry with $label");
    unlink("$root/boot/unraidsafemode");
    $d->onAdd('0000:01:00.0');
    ok(read($ticket)===$saved && !is_file($d->run.'/attempted'),'Safe Mode and unrelated adapters preserve pending retry');
    boot('7.4.0');
    $d->onAdd($slot);
    ok($d->active()[1]!==$id && read($ticket)===$saved,'Different image boots independently without spending retry');
    boot('7.4.1');
    unlink($path);
    if ($both) unlink($laterPath);
    reject(fn()=>$d->onAdd($slot),"Matching boot refuses replacement with $label");
    ok(is_file($d->run.'/attempted') && !is_file($ticket) && read($statePath)===$barrier &&
       !is_file($d->run.'/active'),"Selection failure spends one retry and retains the barrier with $label");
    ok($d->restore($root.'/remote.json',$id,$revB)===1,'Restore signed working fallback after failed selection');
    if ($both) save($laterPath,$target);
    $d->onAdd($slot);
    ok(!is_file($d->run.'/active') && $d->current()[0]['revision']===$revB,
       "Repair plus repeated device event cannot restart the retry with $label");
    boot('7.4.1');
    $d->onAdd($slot);
    ok($d->active()[2]===$revB && $d->current()[0]['revision']===$revB && read($statePath)===$barrier,
       "Repaired boot stays on confirmed fallback with $label");
    $d->retry();
    boot('7.4.1');
    $d->onAdd($slot);
    ok($d->active()[2]===$later,"Renewed authorisation permits the exact replacement with $label");
    boot('7.4.1');
    $d->onAdd($slot);
}
foreach (['missing','corrupt','changed','wrong image','wrong slot','wrong hash','intact'] as $case) {
    $d->retry();
    $ticket=$d->base.'/recovered/'.$id;
    $saved=read($ticket);
    ok(str_contains($saved,$id) && str_contains($saved,$d->decode(obj($target))['sha256']) &&
       read($statePath)===$barrier && $d->current()[0]['revision']===$later,
       "$case retry binds the selected image, revision and module while preserving both failures");
    if ($case==='missing') unlink($laterPath);
    if ($case==='corrupt') save($laterPath,'damaged');
    if ($case==='changed') save($laterPath,json_encode(obj(read($root.'/changed.json'))['records'][0]));
    if ($case==='wrong image') save($ticket,str_replace($id,$other,$saved));
    if ($case==='wrong hash') save($ticket,substr($saved,0,-64).str_repeat('b',64));
    if ($case==='wrong slot') save($ticket,str_replace($slot,'0000:09:00.0',$saved));
    $expected=$case==='intact'?$later:$revB;
    ok($d->current()[0]['revision']===$expected,"$case retry preview cannot substitute the older failed trial");
    boot('7.4.1');
    $d->early($slot);
    ok($d->active()[2]===$expected && read($statePath)===$barrier &&
       $d->retryHash($id,$d->state($id))===null,"$case retry spent before binding and never selected revision $next");
    save($laterPath,$target);
    boot('7.4.1');
    $d->early($slot);
    ok($d->active()[2]===$revB && $d->current()[0]['revision']===$revB,
       "$case restoring a file cannot reactivate a spent retry");
}
foreach ([$trialPath,$laterPath] as $broken) {
    unlink($statePath);
    save($broken,'bad');
    boot('7.4.1');
    $d->early($slot);
    $d->confirm();
    $problem=(int)basename($broken);
    ok($d->active()[2]===$revB && $d->state($id)['trial']===$later && $d->current()[0]['revision']===$revB &&
       str_contains($d->status(),"Blocked unverifiable replacement $problem") && str_contains($d->status(),$id),
       "Damaged replacement $problem cannot prevent reconstruction or release another trial");
    if ($hasTrial) {
        $d->selectExperimental('once');
        ok(is_file($choice),'Reconstructed history permits matching Experimental on the verified link');
        $d->standard();
    }
    if ($broken===$laterPath) reject(fn()=>$d->retry(),'Damaged newest package cannot be retried');
    save($trialPath,$intermediate);
    save($laterPath,$target);
    ok($d->current()[0]['revision']===$revB,'Repair alone never authorises a failed replacement');
}
unlink($laterPath);
save($statePath,$originalState);
boot('7.4.1');
$d->early($slot);
ok(end($d->loaded)[1]===$next,'New revision is tried on reboot');
$d->status($canRetry);
ok(!$canRetry,'No retry button for a running trial');
reject(fn()=>$d->retry(),'Running trial cannot erase its own recovery marker');
ok(!str_contains($d->status(),'Restart required') && count($d->notices)===1,'Reminder clears after boot and ignores the older fallback');
$d->refresh();
ok(($d->state($id)['trial']??0)===$next && $d->state($id)['good']===$revB,'Catalog refresh cannot confirm a trial');
copy("$root/7.4.0.bzimage","$root/boot/bzimage");
reject(fn()=>$d->retry(),'Retry never resets an unrelated pending image');
boot('7.4.1');
$lowSpace=true;
$d->early($slot);
$failedState=$d->state($id);
ok(!$d->recovered($id,$failedState) && str_contains($d->status(),'Recovery not recorded'),
   'Low space leaves the running fallback without a completion marker');
reject(fn()=>$d->confirm(),'Cannot claim confirmation while recovery storage is full');
$lowSpace=false;
copy("$root/7.4.0.bzimage","$root/boot/bzimage");
reject(fn()=>$d->confirm(),'An unrelated pending boot image cannot complete recovery');
copy("$root/7.4.1.bzimage","$root/boot/bzimage");
save("$dev/net/eth5/carrier","0");
reject(fn()=>$d->confirm(),'Missing carrier cannot repair recovery');
save("$dev/net/eth5/carrier","1");
unlink("$dev/driver");
reject(fn()=>$d->confirm(),'Detached driver cannot repair recovery');
symlink('mock/r8127',"$dev/driver");
save($module,'changed');
reject(fn()=>$d->confirm(),'Changed module cannot repair recovery');
save($module,$moduleBytes);
ok(!$d->recovered($id,$failedState),'Rejected confirmations preserve the missing marker');
ok(end($d->loaded)[1]===$revB,'Unconfirmed update returns to last confirmed revision');
$d->status($canRetry);
ok($canRetry,'Retry is available after verified fallback');
if ($hasTrial) reject(fn()=>$d->selectExperimental('once'),'Missing recovery marker blocks Experimental');
$d->confirm();
ok($d->recovered($id,$failedState,true) && $d->state($id)===$failedState &&
   !str_contains($d->status(),'Recovery not recorded'),'Exact fallback confirmation repairs the marker without reboot');
if ($hasTrial) {
    $d->selectExperimental('once');
    ok(is_file($choice),'Repaired confirmation immediately allows a matching trial');
    $d->standard();
    save($d->base.'/recovered/'.$id,$d->recoveryToken($failedState));
    reject(fn()=>$d->selectExperimental('once'),'Recovered link needs fresh confirmation');
    $d->confirm();
    ok($d->state($id)===$failedState && $d->current()[0]['revision']===$revB,
       'Explicit link confirmation preserves the failed revision barrier');
    $d->selectExperimental('once');
    boot('7.4.1');
    $d->early($slot);
    ok(isset($d->active()[5]) && $d->state($id)===$failedState,'Experimental allowed on reconfirmed fallback');
    boot('7.4.1');
    $d->early($slot);
    ok(!isset($d->active()[5]) && $d->active()[2]===$revB && $d->state($id)===$failedState,
       'Expired Experimental returns to the fallback and never retries the failed revision');
}
$d->retry();
ok($d->current()[0]['revision']===$next,'Explicit retry enables the blocked revision');
boot('7.4.1');
$d->early($slot);
$d->confirm();
ok($d->state($id)['good']===$next && !isset($d->state($id)['trial']),'Confirmed trial becomes the fallback');
$statePath=$d->base."/cache/$id/state";
$valid=read($statePath);
$predecessor=read($path);
foreach (['missing','damaged','intact'] as $condition) {
    unlink($statePath);
    if ($condition==='missing') unlink($path);
    elseif ($condition==='damaged') save($path,'bad');
    else save($path,$predecessor);
    boot('7.4.1');
    $d->early($slot);
    $d->confirm();
    $prior=$condition==='intact'?$revB:0;
    ok($d->active()[2]===$next && $d->state($id)===['good'=>$next,'previous'=>$prior] &&
       ($prior || str_contains($d->status(),"Skipped confirmed predecessor $revB")),
       "$condition predecessor retains only independently verified history");
}
save($statePath,json_encode(['good'=>$next,'trial'=>$next]));
reject(fn()=>$d->current(),'A trial cannot be its own fallback');
save($statePath,'{"trial":"invalid"}');
reject(fn()=>$d->current(),'Invalid recovery state blocks an unsafe selection');
save($statePath,$valid);
$d->stage(read($root.'/later.json'));
$later=$next+1;
$laterPath=dirname($path).'/'.sprintf('%09d.json',$later);
save($statePath,json_encode(['good'=>$later,'previous'=>$revB]));
save($laterPath,'damaged');
boot('7.4.1');
$d->early($slot);
ok(end($d->loaded)[1]===$revB && !isset($d->state($id)['trial']),'Damaged confirmed module skips an unconfirmed intermediate revision');
$d->confirm();
ok($d->state($id)['good']===$later,'Using an older fallback preserves the confirmed revision for repair');
save($statePath,json_encode(['good'=>$later,'previous'=>0]));
reject(fn()=>$d->current(),'No silent downgrade to an unconfirmed predecessor');
ok($d->stage(read($root.'/later.json'))===1 && $d->current()[0]['revision']===$later,'Cache repair restores confirmed revision');
$d->reply='';
foreach (obj(read("$root/images.json")) as $os=>$kernel) {
    if (in_array($os,['7.4.0','7.4.1'],true)) continue;
    boot($os);
    $d->early($slot);
    ok(end($d->loaded)===[$kernel,$revisions[$os]],"Offline $os selects $kernel");
    $d->confirm();
    checkCoverage($d,$experiments);
}
boot('7.4.0');
$d->early($slot);
ok(end($d->loaded)===['6.18.60-Unraid',$revA],'Offline OS rollback');
save("$root/boot/bzimage",'changed');
ok(str_contains($d->status(),'Waiting for driver'),'Image changed after preflight');
save(dirname($d->rule).'/other.rules','preserve');
unlink($d->base.'/driver.php');
check(rename("$root/boot","$root/lost"),'Cannot detach test boot');
reject(fn()=>$d->configure('off'),'Disable refuses missing boot storage');
check(rename("$root/lost","$root/boot"),'Cannot restore test boot');
ok($d->slot()===$slot && is_file($d->rule),'Storage outage retains configuration');
$d->configure('off');
$d->configure('off');
ok($d->slot()==='' && !is_file($d->rule),'Repeated disable with missing boot loader clears slot and rule');
reject(fn()=>$d->configure($slot),'Missing boot loader still blocks enable');
check(rename($d->base,"$root/partial"),'Cannot prepare partial installation');
save($d->rule,RULE."\n");
$d->configure('off');
$d->autoPlugin(false);
ok(!file_exists($d->base) && !file_exists($d->rule),'Missing plugin directory is not recreated by cleanup');
check(rename("$root/partial",$d->base),'Cannot restore fixture');
$d->configure('off');
$d->onAdd($slot);
ok(!file_exists($d->run.'/error'),'Disabled event ignored');
ok(!file_exists($d->rule) && read(dirname($d->rule).'/other.rules')==='preserve' && is_file($path),'Disable keeps cache and unrelated rules');
