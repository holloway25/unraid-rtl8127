<?php
// SPDX-License-Identifier: GPL-2.0-only
declare(strict_types=1);
namespace RTL8127;
const KEY = <<<'KEY'
@@PUBKEY@@
KEY;
const URL = 'https://raw.githubusercontent.com/holloway25/unraid-rtl8127/main/catalog.json';
const PLUGIN_URL = 'https://raw.githubusercontent.com/holloway25/unraid-rtl8127/main/unraid-rtl8127.plg';
const VERSION = '@@VERSION@@';
const RULE = 'ACTION=="add", SUBSYSTEM=="pci", ATTR{vendor}=="0x10ec", ATTR{device}=="0x8127", PROGRAM=="/usr/bin/php /boot/config/plugins/unraid-rtl8127/driver.php early %k", ENV{RTL8127_SELECTED}="1"';
const APP = '/usr/local/emhttp/plugins/unraid-rtl8127';
const OS_VERSION = '/^version="7\.4\.\d{1,4}(?:-(?:beta|rc)\.?\d{1,4})?"\s*$/m';
function check($ok,string $msg): void {
    if (!$ok) throw new \RuntimeException($msg);
}
function read(string $p): string {
    $data=@file_get_contents($p);
    check($data!==false,'Cannot read '.basename($p));
    return $data;
}
function obj(string $data): array { return json_decode($data,true,16,JSON_THROW_ON_ERROR); }
function sha(string $p): string {
    $h=@hash_file('sha256',$p);
    check($h!==false,'Missing '.basename($p));
    return $h;
}
function save(string $p,string $data): void {
    check(!is_link($p),'Refusing symbolic link');
    $hash=hash('sha256',$data);
    if (is_file($p) && sha($p)===$hash) return;
    $dir=dirname($p);
    check(is_dir($dir)||@mkdir($dir,0700,true)||is_dir($dir),'Cannot create directory');
    check(disk_free_space($dir)>strlen($data)+4194304,'Low space. Existing files retained');
    $tmp=$p.'.'.bin2hex(random_bytes(8)).'.tmp';
    try {
        $f=fopen($tmp,'xb');
        check($f,'Temporary file failed');
        try { check(fwrite($f,$data)===strlen($data) && fflush($f) && fsync($f),'Short write'); }
        finally { fclose($f); }
        check(sha($tmp)===$hash && rename($tmp,$p),'Cannot commit verified file');
    } finally { if (is_file($tmp)) unlink($tmp); }
}
function run(array $cmd,int $limit=65536): string {
    $proc=proc_open($cmd,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
    check(is_resource($proc),'Cannot launch '.basename($cmd[0]));
    $data=stream_get_contents($pipes[1],$limit+1);
    fclose($pipes[1]);
    check(proc_close($proc)===0 && $data!==false && strlen($data)<=$limit,basename($cmd[0]).' failed');
    return $data;
}
function buildId(string $notes): string {
    for ($i=0;$i+12<=strlen($notes);) {
        [$n,$s,$t]=array_values(unpack('V3',substr($notes,$i,12)));
        $i+=12;
        $owner=substr($notes,$i,$n);
        $i+=(($n+3)&~3);
        if ($owner==="GNU\0" && $t===3 && $s===20 && $i+20<=strlen($notes)) return bin2hex(substr($notes,$i,20));
        $i+=(($s+3)&~3);
    }
    throw new \RuntimeException('Missing kernel build ID');
}

class Driver {
    public string $base,$run,$rule;
    function __construct(public string $root='',public string $key=KEY) {
        $this->base=$root.'/boot/config/plugins/unraid-rtl8127';
        $this->run=$root.'/run/unraid-rtl8127';
        $this->rule=$root.'/boot/config/udev/59-unraid-rtl8127.rules';
    }
    function lock() {
        check(is_dir($this->run)||@mkdir($this->run,0700,true)||is_dir($this->run),'Runtime directory missing');
        $fd=fopen($this->run.'/lock','c');
        check($fd && flock($fd,LOCK_EX|LOCK_NB),'Another operation in progress');
        return $fd;
    }
    function verified(array $entry): array {
        $body=base64_decode($entry['body']??'',true);
        $sig=base64_decode($entry['sig']??'',true);
        check($body && $sig && openssl_verify($body,$sig,$this->key,OPENSSL_ALGO_SHA256)===1,'Invalid package signature');
        return obj($body);
    }
    function decode(array $entry,int $format=1): array {
        $r=$this->verified($entry);
        check($r['format']===$format && $r['arch']==='x86_64' && is_int($r['revision']) && $r['revision']>0 && $r['revision']<=999999999,'Unsupported package');
        foreach (['image','sha256','xz_sha256','source_sha256'] as $k) check(preg_match('/\A[a-f0-9]{64}\z/',$r[$k]),'Invalid checksum');
        check(preg_match('/\A[a-f0-9]{40}\z/',$r['build_id']) && preg_match('/\A6\.18\.\d{1,4}-Unraid\z/',$r['kernel']),'Invalid kernel');
        check(str_starts_with($r['vermagic'],$r['kernel'].' ') && preg_match('/\A[0-9.]+(?:-[a-zA-Z0-9-]+)?\z/',$r['driver']),'Invalid module metadata');
        check(is_array($r['releases']) && $r['releases'],'Missing release');
        foreach ($r['releases'] as $v=>$h) check(preg_match('/\A7\.4\.\d+(?:-(?:beta|rc)\.?\d+)?\z/i',$v) && preg_match('/\A[a-f0-9]{64}\z/',$h),'Unsupported OS');
        $xz=base64_decode($r['xz'],true);
        check($xz && hash('sha256',$xz)===$r['xz_sha256'],'Damaged module archive');
        return $r;
    }
    function unpack(array $r): string {
        $tmp=$this->run.'/'.bin2hex(random_bytes(8)).'.ko';
        try {
            save($tmp.'.xz',base64_decode($r['xz'],true));
            $ko=run(['/usr/bin/xz','--memlimit-decompress=64MiB','-dc',$tmp.'.xz'],2097152);
            check(hash('sha256',$ko)===$r['sha256'] && substr($ko,0,6)==="\x7fELF\x02\x01" && substr($ko,16,4)==="\x01\0\x3e\0",'Wrong module hash or architecture');
            save($tmp,$ko);
            foreach (['name'=>'r8127','version'=>$r['driver'],'vermagic'=>$r['vermagic'],'depends'=>''] as $f=>$value)
                check(trim(run(['/sbin/modinfo','-F',$f,$tmp]))===$value,"Module $f mismatch");
            check(preg_match('/^pci:v000010ECd00008127sv/m',run(['/sbin/modinfo','-F','alias',$tmp])),'Wrong PCI alias');
            return $ko;
        } finally { @unlink($tmp); @unlink($tmp.'.xz'); }
    }
    // A missing mount can expose a writable directory in the RAM filesystem.
    // Never create a substitute boot tree or treat it as a cleared selection.
    function bootStorage(bool $allowMissingBase=false): void {
        clearstatcache();
        $boot=$this->root.'/boot';
        $error='Boot storage unavailable. Restore access before changing the driver or restarting';
        if ($this->root==='') {
            $mounts=@file_get_contents('/proc/self/mountinfo');
            check($mounts!==false && preg_match('~^\d+ \d+ \d+:\d+ \S+ /boot ~m',$mounts),$error);
        }
        check(is_file($boot.'/bzimage') && is_readable($boot.'/bzimage') &&
              is_dir(dirname($this->base)) && is_readable(dirname($this->base)),$error);
        $entries=@scandir(dirname($this->base));
        check($entries!==false,$error);
        if (!$allowMissingBase || in_array(basename($this->base),$entries,true))
            check(!is_link($this->base) && is_dir($this->base) && @scandir($this->base)!==false,$error);
    }
    function storage(bool $install=false): void {
        $this->bootStorage($install && !is_file($this->run.'/cancel-pending'));
        if (!$install) check(is_readable($this->base.'/driver.php'),'Boot loader missing or unreadable');
    }
    function stage(string $json,bool $install=false): int {
        $this->storage($install);
        check(strlen($json)<=16777216,'Catalog too large');
        $entries=obj($json)['records']??[];
        check(is_array($entries) && array_is_list($entries) && $entries,'Empty catalog');
        $pending=@hash_file('sha256',$this->root.'/boot/bzimage');
        $jobs=$versions=[];
        foreach ($entries as $e) {
            $r=$this->decode($e);
            $id=$r['image'];
            check(!isset($jobs[$id]),'Duplicate kernel image');
            foreach ($r['releases'] as $version=>$digest) {
                check(!isset($versions[$version]),'Multiple images for one release');
                $versions[$version]=true;
            }
            // Persist only the two verified fields, never unrelated remote data.
            $signed=['body'=>$e['body'],'sig'=>$e['sig']];
            $jobs[$id]=[$r,json_encode($signed,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)];
        }
        if (isset($jobs[$pending])) $jobs=[$pending=>$jobs[$pending]]+$jobs;
        $writes=[];
        foreach ($jobs as $id=>[$r,$data]) {
            $path=$this->base.'/cache/'.$id.'/'.sprintf('%09d',$r['revision']).'.json';
            if (is_file($path)) {
                if (sha($path)===hash('sha256',$data)) continue;
                try { $old=$this->decode(obj(read($path))); } catch (\Throwable) { $old=null; }
                check($old===null || $old['image']!==$id || $old['revision']!==$r['revision'] || $old===$r,'Conflicting signed revision');
            }
            $this->unpack($r);
            $writes[$id]=[$path,$data,$r['revision']];
        }
        // Reject a bad record anywhere in the catalog before changing any cached revision.
        foreach ($writes as $id=>[$path,$data,$revision]) {
            $this->storage($install);
            save($path,$data);
            // Only a successful write repairs this specific cached record.
            $this->clearRepairHint($id,$revision);
        }
        return count($writes);
    }
    function repairHint(string $id,int $revision): string {
        return "Restore signed Standard revision $revision for image $id from a matching historical catalog. See Offline recovery in the plugin guide.";
    }
    function cachedStandard(string $id,int $revision): array {
        $file=$this->base."/cache/$id/".sprintf('%09d.json',$revision);
        $r=$this->decode(obj(read($file)));
        check($r['image']===$id && $r['revision']===$revision,'Wrong cached image or revision');
        return $r;
    }
    // Only defects in the signed cache justify historical restoration.
    // Runtime space, xz and modinfo failures are independent of cache health.
    function needsRepair(string $id,int $revision): bool {
        try { $this->cachedStandard($id,$revision); }
        catch (\Throwable) { return true; }
        return false;
    }
    // Import only the previously confirmed Standard record. Do not install the
    // older plugin, import other records, or change the recovery history.
    function restore(string $catalog,string $id,int $revision): int {
        check($revision>0 && ($this->state($id)['good']??0)===$revision,
              'Restore requires the confirmed image and revision');
        $size=@filesize($catalog);
        check(is_file($catalog) && $size!==false && $size<=16777216,'Missing or oversized recovery catalog');
        $entries=obj(read($catalog))['records']??null;
        check(is_array($entries) && array_is_list($entries),'Invalid recovery catalog');
        $found=null;
        foreach ($entries as $entry) {
            $r=$this->decode($entry);
            if ($r['image']!==$id || $r['revision']!==$revision) continue;
            check($found===null,'Duplicate recovery record');
            $expected=$this->confirmations()[$id][$revision]??null;
            check($expected===null || $expected===$r['sha256'],'Recovery module differs from the confirmed driver');
            $this->unpack($r);
            $found=$entry;
        }
        check($found!==null,$this->repairHint($id,$revision));
        $n=$this->stage(json_encode(['records'=>[$found]],JSON_THROW_ON_ERROR));
        if (!$n) $this->clearRepairHint($id,$revision);
        return $n;
    }
    function clearRepairHint(string $id,int $revision): void {
        // Match only this image and revision. Keep boot errors and timestamps.
        $hint='. '.$this->repairHint($id,$revision);
        foreach (['refresh','error'] as $name) {
            $path=$this->run.'/'.$name;
            $text=@file_get_contents($path);
            if ($text!==false && str_contains($text,$hint)) {
                $updated=str_replace($hint,'',$text);
                if ($name==='error') $updated.='. Fallback restored since this boot attempt.';
                save($path,$updated);
            }
        }
    }
    function fetch(): string {
        return run(['/usr/bin/curl','-q','-fsS','--proto','=https','--connect-timeout','5','--max-time','40','--max-filesize','16777216',URL],16777216);
    }
    function active(): array {
        $a=obj(read($this->run.'/active'));
        check(array_is_list($a) && (count($a)===5 || (count($a)===6 && $a[5]==='experimental')),'Invalid boot record');
        [$slot,$image,$rev,$kernel,$hash]=$a;
        check($slot===$this->slot() && $kernel===$this->kernel() && is_int($rev) && $rev>0 &&
              $rev<=999999999 && preg_match('/\A[a-f0-9]{64}\z/',$image) &&
              preg_match('/\A[a-f0-9]{64}\z/',$hash),'Boot record does not match selection');
        $dev=$this->target($slot);
        check(basename((string)@readlink("$dev/driver"))==='r8127' &&
              count(glob("$dev/net/*")?:[])===1,'RTL8127 binding or interface changed since boot');
        check(sha($this->root."/lib/modules/$kernel/extra/unraid-rtl8127/r8127.ko")===$hash,'Driver file changed since boot');
        return $a;
    }
    function loaderReady(): void {
        check(is_file($this->root.'/boot/config/plugins/unraid-rtl8127.plg'),'Plugin missing');
        check(is_file($this->rule) && trim(read($this->rule))===RULE,'Boot rule missing or changed');
        check(is_file($this->base.'/driver.php') && sha($this->base.'/driver.php')===sha(__FILE__),'Boot loader missing or outdated');
        check(!file_exists($this->root.'/boot/unraidsafemode'),'Safe mode flag set');
    }
    function pendingRestart(): ?array {
        $slot=$this->slot();
        if (!$slot || !is_file($this->run.'/active') || !is_file($this->rule) ||
            !is_file($this->root.'/boot/config/plugins/unraid-rtl8127.plg')) return null;
        try {
            $this->loaderReady();
            $active=$this->active();
            [,$image,$rev,,$hash]=$active;
            if (isset($active[5])) $rev=$this->state($image)['good']??0;
            // Use the same signed, fallback-aware selection as the early loader.
            // A staged OS image with a different kernel must not prompt a reboot.
            [$next]=$this->current();
            if ($next['image']!==$image || $next['revision']<=$rev || $next['sha256']===$hash) return null;
            return $next;
        } catch (\Throwable $e) {
            // An unverified package or unknown boot target cannot justify a restart.
            return null;
        }
    }
    function sendRestartNotice(array $next): void {
        check($this->root==='','Notifications disabled in simulated filesystems');
        $driver=$next['driver'];
        $rev=$next['revision'];
        run(['/usr/local/emhttp/plugins/dynamix/scripts/notify',
             '-e','RTL8127 driver '.substr($next['sha256'],0,12),'-x','-i','normal',
             '-s','Realtek RTL8127 driver update — restart required',
             '-d',"Restart Unraid when convenient to activate $driver (revision $rev). The current driver stays active until then.",
             '-l','/Settings/RTL8127']);
    }
    function notifyRestart(): void {
        try {
            $next=$this->pendingRestart();
            if (!$next) return;
            $marker=$this->run.'/notified-'.$next['sha256'];
            if (is_file($marker)) return;
            $this->sendRestartNotice($next);
            save($marker,"sent\n");
            @unlink($this->run.'/notification-error');
        } catch (\Throwable $e) {
            // Retry on the next check without failing installation or driver staging.
            try { save($this->run.'/notification-error','Restart notification failed. Will retry on the next check.'); }
            catch (\Throwable $ignored) { error_log('RTL8127 restart notification failed'); }
        }
    }
    function refresh(?int &$staged=null): string {
        // Local cleanup must also run when the network is unavailable.
        try {
            $this->storage();
            $this->retryCancellation();
            $json=$this->fetch();
            $n=$this->stage($json);
            $this->notifyRestart();
            $msg="$n new or repaired packages";
            foreach (obj($json)['records'] as $entry) {
                $id=$this->decode($entry)['image'];
                // This is an advisory check after the entire signed batch
                // passed staging. Boot selection still requires valid history.
                try { $good=$this->state($id)['good']??0; }
                catch (\RuntimeException $e) {
                    $msg.=". Image $id: ".$e->getMessage();
                    continue;
                }
                if (!$good) continue;
                if ($this->needsRepair($id,$good)) $msg.=". ".$this->repairHint($id,$good);
            }
            $staged=$n;
            return $json;
        } catch (\Throwable $e) {
            $msg='Refresh failed. '.$e->getMessage();
            throw $e;
        } finally { save($this->run.'/refresh',gmdate('Y-m-d H:i:s').' UTC - '.$msg); }
    }
    function autoPlugin(bool $enabled): void {
        if ($enabled) $this->storage();
        else $this->bootStorage(true);
        if ($enabled) save($this->base.'/auto-plugin',"yes\n");
        elseif (is_file($this->base.'/auto-plugin')) check(unlink($this->base.'/auto-plugin'),'Cannot disable auto-update');
    }
    function pluginUpdate(string $json): ?string {
        if (!is_file($this->base.'/auto-plugin')) return null;
        $meta=$this->verified(obj($json)['plugin']??[]);
        check(($meta['name']??'')==='unraid-rtl8127' && preg_match('/\A\d{4}\.\d{2}\.\d{2}[a-z]?\z/',$meta['version']),'Bad plugin update');
        if (strcmp($meta['version'],VERSION)<=0) return null;
        $bytes=$this->downloadPlugin();
        check(hash('sha256',$bytes)===$meta['sha256'],'Unverified plugin update');
        $path=$this->run.'/unraid-rtl8127.plg';
        save($path,$bytes);
        return $path;
    }
    function downloadPlugin(): string {
        return run(['/usr/bin/curl','-q','-fsS','--proto','=https','--connect-timeout','5','--max-time','45','--max-filesize','25165824',PLUGIN_URL],25165824);
    }
    function state(string $id): array {
        check(preg_match('/\A[a-f0-9]{64}\z/',$id),'Invalid state image');
        $path=$this->base.'/cache/'.$id.'/state';
        if (!is_file($path)) {
            check(!file_exists($path) && !is_link($path),'Invalid recovery state path');
            // Link evidence is scoped to the selected adapter and image. It
            // can restrict boot, but cannot tell us which trials have failed.
            $images=$this->confirmations(true);
            if (!array_key_exists($id,$images)) return [];
            $known=$images[$id];
            check(is_array($known) && $known,'Invalid confirmation history');
            foreach ($known as $rev=>$hash)
                check(is_int($rev) && $rev>0 && $rev<=999999999 && is_string($hash) &&
                      preg_match('/\A[a-f0-9]{64}\z/',$hash),'Invalid confirmation history');
            krsort($known,SORT_NUMERIC);
            $revisions=array_keys($known);
            return ['good'=>$revisions[0],'previous'=>$revisions[1]??0,'missing'=>true];
        }
        try {
            $s=obj(read($path));
            foreach ($s as $key=>$value)
                check(in_array($key,['good','previous','trial'],true) && is_int($value) &&
                      $value>=($key==='previous'?0:1) && $value<=999999999,'Invalid revision');
            check(isset($s['good']) && ($s['previous']??0)<$s['good'] &&
                  (!isset($s['trial']) || $s['trial']>$s['good']),'Invalid fallback history');
            return $s;
        } catch (\Throwable $e) { throw new \RuntimeException('Invalid recovery state. Inspect the cache before retrying'); }
    }
    // Revision history protects the shared package cache. A link confirmation
    // has a narrower scope and must never follow the package to another NIC.
    function confirmations(bool $strict=false): array {
        $path=$this->base.'/confirmed';
        if (!is_file($path)) return [];
        try {
            $record=obj(read($path));
            check(is_array($record['images']??null) && is_string($record['slot']??null),'Invalid confirmations');
            if ($record['slot']===$this->slot()) return $record['images'];
        } catch (\Throwable) {
            if ($strict) throw new \RuntimeException('Invalid confirmation history. Inspect the cache before retrying');
        }
        return [];
    }
    function confirmed(string $id,int $rev,string $hash): bool {
        return ($this->confirmations()[$id][$rev]??null)===$hash;
    }
    function remember(string $slot,string $id,int $rev,string $hash): void {
        $images=$this->confirmations();
        if (!is_array($images[$id]??null)) $images[$id]=[];
        $images[$id][$rev]=$hash;
        save($this->base.'/confirmed',json_encode(['slot'=>$slot,'images'=>$images],JSON_THROW_ON_ERROR));
    }
    function recoveryToken(array $state): string {
        return json_encode([$this->slot(),$state['good'],$state['trial']],JSON_THROW_ON_ERROR);
    }
    function recovered(string $id,array $state,bool $requireConfirmation=false): bool {
        if (!isset($state['trial'])) return false;
        $token=$this->recoveryToken($state);
        $saved=@file_get_contents($this->base.'/recovered/'.$id);
        return $saved===$token."\nconfirmed" || (!$requireConfirmation && $saved===$token);
    }
    // A retry replaces the recovery-completed token, never the trial barrier.
    // Older loaders also treat this record as requiring a fallback boot.
    function retryHash(string $id,array $state): ?string {
        if (!isset($state['trial'])) return null;
        $saved=@file_get_contents($this->base.'/recovered/'.$id);
        $prefix=$this->recoveryToken($state)."\nretry:".$id.':';
        if (!is_string($saved) || !str_starts_with($saved,$prefix)) return null;
        $hash=substr($saved,strlen($prefix));
        return preg_match('/\A[a-f0-9]{64}\z/',$hash) ? $hash : null;
    }
    function resetRecovery(string $id): void {
        $path=$this->base.'/recovered/'.$id;
        if (file_exists($path) || is_link($path)) check(unlink($path),'Cannot reset recovery record');
    }
    function fallbackNotice(string $message): void {
        if ($this->root==='' && function_exists('syslog')) syslog(LOG_WARNING,'unraid-rtl8127: '.$message);
        try { save($this->run.'/fallback',$message); } catch (\Throwable) {}
    }
    function choose(string $id,?string $kernel=null,?string $build=null,bool $fallbackOnly=false): array {
        check(preg_match('/\A[a-f0-9]{64}\z/',$id),'Invalid image');
        $state=$this->state($id);
        $retry=$fallbackOnly ? null : $this->retryHash($id,$state);
        return $this->chooseStandard($id,$kernel,$build,$fallbackOnly,$state,$retry);
    }
    private function chooseStandard(string $id,?string $kernel,?string $build,bool $fallbackOnly,
                                    array $state,?string $retry): array {
        $files=glob($this->base.'/cache/'.$id.'/?????????.json')?:[];
        rsort($files,SORT_STRING);
        $bad=$state['trial']??0;
        $good=$state['good']??0;
        // A newer download cannot jump the queue ahead of a recovery boot.
        $missing=isset($state['missing']);
        if ($missing || ($bad && $retry===null && !$this->recovered($id,$state))) $fallbackOnly=true;
        $reason='Waiting for driver';
        foreach ($files as $path) {
            try {
                if ($fallbackOnly && !in_array((int)basename($path),[$good,$state['previous']??0],true)) continue;
                $r=$this->decode(obj(read($path)));
                check($r['image']===$id && basename($path)===sprintf('%09d.json',$r['revision']),'Wrong boot image or revision');
                if ($kernel!==null) check($r['kernel']===$kernel && $r['build_id']===$build,'Running kernel mismatch');
                if ($missing)
                    check($this->confirmed($id,$r['revision'],$r['sha256']),'Fallback does not match the confirmed module');
                // Never silently promote a skipped or failed older revision if the
                // confirmed file is missing. Only the recorded predecessor is safe.
                if ($r['revision']<$good && $r['revision']!==($state['previous']??0)) {
                    $reason='Confirmed package unavailable. Refresh the driver cache';
                    continue;
                }
                if ($retry!==null && $r['revision']>$good) {
                    // No substitution, even if a newer package arrived after approval.
                    if ($r['revision']!==$bad || $r['sha256']!==$retry) continue;
                } elseif ($bad && $r['revision']<=$bad && $r['revision']>$good) {
                    $reason='Previous trial unconfirmed. Check recovery access before retrying';
                    continue;
                }
                if (!$fallbackOnly && $good && $r['revision']>$good) {
                    // A replacement is only a recoverable trial while there is
                    // still a verified copy of at least one working revision.
                    try { $this->choose($id,$r['kernel'],$r['build_id'],true); }
                    catch (\Throwable) { throw new \RuntimeException('Repair the confirmed fallback before trying a replacement'); }
                }
                return [$r,$this->unpack($r)];
            } catch (\Throwable $e) { $reason=$e->getMessage(); }
        }
        if ($good && $this->needsRepair($id,$good)) $reason.='. '.$this->repairHint($id,$good);
        throw new \RuntimeException($reason);
    }
    function bootImage(): string {
        $cmd=read($this->root.'/proc/cmdline');
        if (preg_match('/(?:^|\s)unraidvers=(\S+)/',$cmd,$m)) {
            check(preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]*\z/',$m[1]),'Unknown boot branch');
            return $this->root.'/boot/vers/'.$m[1].'/bzimage';
        }
        return $this->root.'/boot/bzimage';
    }
    function slot(): string { return trim((string)@file_get_contents($this->base.'/slot')); }
    function devices(): array {
        $ids=[];
        foreach (glob($this->root.'/sys/bus/pci/devices/*')?:[] as $d) {
            if (trim((string)@file_get_contents("$d/vendor"))!=='0x10ec') continue;
            $dev=trim((string)@file_get_contents("$d/device"));
            if ($dev==='') $ids[basename($d)]='unknown';
            if (in_array($dev,['0x8127','0x0e10'],true)) $ids[basename($d)]=$dev;
        }
        return $ids;
    }
    function target(string $slot): string {
        check(preg_match('/\A[0-9a-f]{4}:[0-9a-f]{2}:[01][0-9a-f]\.[0-7]\z/',$slot) && $this->devices()===[$slot=>'0x8127'],'Select exactly one RTL8127. Multiple matching devices are unsupported');
        return $this->root.'/sys/bus/pci/devices/'.$slot;
    }
    function kernel(): string { return php_uname('r'); }
    private function currentTarget(): array {
        check(php_uname('m')==='x86_64','Unsupported architecture');
        check(preg_match(OS_VERSION,read($this->root.'/etc/unraid-version')),'Requires Unraid 7.4');
        return [sha($this->bootImage()),$this->kernel(),buildId(read($this->root.'/sys/kernel/notes'))];
    }
    function current(): array {
        return $this->choose(...$this->currentTarget());
    }
    // Standard is always verified first. Experimental is tied to one known-good
    // Standard build, boot image, selected PCI function and exact trial hash.
    function experimental(array $standard,bool $legacyKeep=false): array {
        $id=$standard['image'];
        $state=$this->state($id);
        check(!isset($state['missing']),'Confirm the working Standard fallback to rebuild recovery history');
        if (isset($state['trial'])) {
            check($this->recovered($id,$state),'Boot the working Standard fallback before trying Experimental');
            check($this->recovered($id,$state,true),'Confirm the recovered Standard link before trying Experimental');
            $legacyKeep=false;
        }
        check(($state['good']??0)===$standard['revision'] &&
              ($legacyKeep || $this->confirmed($id,$standard['revision'],$standard['sha256'])),
              'Confirm a working Standard driver for this adapter and image first');
        $entry=obj(read($this->base.'/experimental.json'))[$id]??null;
        check(is_array($entry),'No Experimental build for this image');
        $r=$this->decode($entry,2);
        foreach (['image','kernel','build_id','source_sha256','driver','vermagic'] as $field)
            check($r[$field]===$standard[$field],'Experimental package does not match Standard');
        check($r['standard_sha256']===$standard['sha256'] && $r['standard_revision']===$standard['revision']
              && $r['sha256']!==$standard['sha256'] && preg_match('/\A[a-f0-9]{64}\z/',$r['patch_sha256']),
              'Experimental unavailable for this Standard revision');
        return [$r,$this->unpack($r)];
    }
    function standard(): void {
        $this->bootStorage();
        $path=$this->base.'/selection';
        if (file_exists($path) || is_link($path)) check(@unlink($path),'Cannot clear Experimental selection');
        if (is_file($this->run.'/cancel-pending')) {
            $this->bootStorage();
            $entries=@scandir($this->base);
            check($entries!==false && !in_array('selection',$entries,true),'Cannot verify cancellation on boot storage');
            check(@unlink($this->run.'/cancel-pending'),'Cannot clear pending cancellation marker');
            $this->fallbackNotice('Experimental selection cleared after storage recovery. Standard selected.');
        }
    }
    function cancellationFailed(): void {
        $path=$this->base.'/selection';
        // A replacement may still succeed when unlink is denied. An empty
        // selection cannot authorise a later boot to load Experimental.
        try { $this->storage(); save($path,'[]'); }
        catch (\Throwable) {}
        $hash=@hash_file('sha256',$path);
        try { save($this->run.'/cancel-pending',$hash ?: 'unreadable'); }
        catch (\Throwable) {}
        $this->fallbackNotice('Cannot clear Experimental selection. Using Standard for this boot.');
    }
    function retryCancellation(): void {
        $marker=$this->run.'/cancel-pending';
        if (!is_file($marker)) return;
        try { $this->storage(); } catch (\RuntimeException) { return; }
        $path=$this->base.'/selection';
        // With no reliable original fingerprint, a later read cannot tell
        // the original from a replacement. Only explicit Standard may clear it.
        $original=@file_get_contents($marker);
        if (!is_string($original) || !preg_match('/\A[a-f0-9]{64}\z/',$original)) return;
        $hash=@hash_file('sha256',$path);
        if ($hash===false && is_file($path)) return;
        if ($hash!==false && $hash!==$original) {
            @unlink($marker);
            return;
        }
        try { $this->standard(); }
        catch (\Throwable) { return; }
    }
    function checkActiveChoice(array $active,array $expected,bool $keep): void {
        check($active[1]===$expected['image'] && $active[2]===$expected['revision'] &&
              $active[4]===$expected['sha256'] && isset($active[5])===$keep,
              $keep ? 'The running Experimental package has been replaced. Standard will return at the next boot. Select the new Experimental revision separately.'
                    : 'Running driver does not match the requested action');
    }
    function selectExperimental(string $mode): void {
        $this->storage();
        check(in_array($mode,['once','enable','keep'],true),'Invalid Experimental mode');
        check(!is_file($this->run.'/cancel-pending'),'Select Standard to finish the pending cancellation first');
        $keep=$mode==='keep';
        $this->loaderReady();
        $active=$this->active();
        [$slot,$id]=$active;
        $net=glob($this->target($slot).'/net/*/carrier')?:[];
        check(count($net)===1 && trim(read($net[0]))==='1','Check the active link first');
        [$standard]=$this->current();
        [$trial]=$this->experimental($standard);
        $this->checkActiveChoice($active,$keep ? $trial : $standard,$keep);
        save($this->base.'/selection',json_encode([$slot,$id,$trial['sha256'],$mode]));
    }
    function takeSelection(): ?array {
        $path=$this->base.'/selection';
        if (!is_file($path)) return null;
        try { $selection=obj(read($path)); }
        catch (\Throwable) { $selection=[]; }
        if (($selection[3]??null)!=='keep') {
            // Spend the request before checking ownership, availability or the
            // kernel. A second udev add must not retry this boot attempt.
            save($this->run.'/attempted','1');
            try { $this->standard(); }
            catch (\Throwable) {
                $this->cancellationFailed();
                return null;
            }
        }
        return $selection;
    }
    function selectedTrial(array $standard,array $selection): array {
        $mode=$selection[3]??'';
        check(in_array($mode,['once','enable','keep'],true) &&
              ($selection[0]??null)===$this->slot() && ($selection[1]??null)===$standard['image'],
              'Experimental selection no longer matches this adapter or image');
        // A kept selection from an earlier release already pins the slot,
        // image and signed patch. It cannot grant a new Standard confirmation.
        [$trial,$ko]=$this->experimental($standard,$mode==='keep' && !is_file($this->base.'/confirmed'));
        check($selection===[$this->slot(),$standard['image'],$trial['sha256'],$mode],
              'Experimental selection no longer matches this package');
        return [$trial,$ko,$mode];
    }
    function bootDriver(?array $selection,array $standard,string $ko): array {
        if ($selection===null) return [$standard,$ko,null];
        try {
            $this->loaderReady();
            return $this->selectedTrial($standard,$selection);
        } catch (\Throwable $e) {
            try { $this->standard(); }
            catch (\Throwable) {
                $this->cancellationFailed();
                return [$standard,$ko,null];
            }
            $this->fallbackNotice('Using Standard. '.$e->getMessage());
            return [$standard,$ko,null];
        }
    }
    function clearRetries(): void {
        foreach (glob($this->base.'/recovered/*')?:[] as $path) {
            if (is_file($path) && !is_link($path) && preg_match('/\A[a-f0-9]{64}\z/',basename($path)) &&
                str_contains(read($path),"\nretry:"))
                check(@unlink($path),'Cannot cancel pending retry');
        }
    }
    function configure(string $slot): void {
        if ($slot==='off') {
            // Disable the entry points even if a later cleanup step needs a retry.
            $this->bootStorage(true);
            $path=$this->base.'/slot';
            if (file_exists($path) || is_link($path)) check(@unlink($path),'Cannot disable slot');
            if (is_file($this->rule) && trim(read($this->rule))===RULE) check(unlink($this->rule),'Cannot disable rule');
            if (is_dir($this->base)) {
                $this->standard();
                $this->clearRetries();
            }
            return;
        }
        $this->storage();
        $dev=$this->target($slot);
        check(in_array(basename((string)@readlink("$dev/driver")),['','r8169','r8127'],true) &&
              in_array(trim(read("$dev/driver_override")),['','(null)','r8127'],true),'Device reserved for another driver');
        $this->current();
        check(!file_exists($this->rule)||trim(read($this->rule))===RULE,'Conflicting udev rule');
        if ($slot!==$this->slot()) {
            $this->standard();
            $this->clearRetries();
            $path=$this->base.'/confirmed';
            if (is_file($path)) {
                try { $previous=obj(read($path))['slot']??null; } catch (\Throwable) { $previous=null; }
                if ($previous!==$slot) check(unlink($path),'Cannot clear prior adapter confirmation');
            }
        }
        save($this->rule,RULE."\n");
        save($this->base.'/slot',$slot);
    }
    function bind(string $dev,array $r,string $ko): void {
        check($this->root==='' && !file_exists('/sys/module/r8127'),'Module already present or simulated environment');
        $path='/lib/modules/'.$r['kernel'].'/extra/unraid-rtl8127/r8127.ko';
        check(!file_exists($path),'Module path already occupied');
        check(!preg_grep('~(?:^|/)r8127\.ko(?:\.[a-z0-9]+)?:~',
              explode("\n",read('/lib/modules/'.$r['kernel'].'/modules.dep'))),'Another r8127 driver is installed');
        $override="$dev/driver_override";
        $owned=false;
        $installed=false;
        try {
            clearstatcache();
            check(!is_link("$dev/driver") && in_array(trim(read($override)),['','(null)'],true),'Device in use');
            // Reserve this PCI function before rebuilding the module index.
            // Another udev worker may be loading r8169 for an unrelated NIC.
            check(file_put_contents($override,"r8127\n")===6,'Override rejected');
            $owned=true;
            save($path,$ko);
            $installed=true;
            run(['/sbin/depmod','-a',$r['kernel']]);
            check(trim(run(['/sbin/modinfo','-k',$r['kernel'],'-n','r8127']))===$path,'Conflicting module installed');
            clearstatcache();
            check(!is_link("$dev/driver") && trim(read($override))==='r8127','Device ownership changed');
            run(['/sbin/insmod',$path]);
            clearstatcache();
            check(basename((string)@readlink("$dev/driver"))==='r8127','Probe did not bind');
        } catch (\Throwable $e) {
            if ($owned && trim((string)@file_get_contents($override))==='r8127') @file_put_contents($override,"\n");
            if ($installed && @unlink($path)) {
                try { run(['/sbin/depmod','-a',$r['kernel']]); } catch (\Throwable) {}
            }
            throw $e;
        }
    }
    function onAdd(string $slot): void {
        // Unraid can replay add events when it regenerates network rules.
        // Disabled, unrelated and already handled events are normal.
        if ($slot==='' || $slot!==$this->slot() || is_file($this->run.'/active') ||
            is_file($this->run.'/attempted') || is_link($this->root.'/var/log/plugins/unraid-rtl8127.plg')) return;
        try {
            $this->early($slot);
            @unlink($this->run.'/error');
        } catch (\Throwable $e) {
            save($this->run.'/error',$e->getMessage());
            throw $e;
        }
    }
    private function checkRetryKernel(string $id,string $kernel,string $build,array $state): void {
        // A signed record for this exact bzimage identifies the kernel even
        // when one side of the retry is gone. Never infer a mismatch from
        // unreadable packages or let a broken cache extend the retry.
        $revisions=[$state['good'],$state['trial']];
        foreach (glob($this->base.'/cache/'.$id.'/?????????.json')?:[] as $file)
            $revisions[]=(int)basename($file);
        foreach (array_unique($revisions) as $revision) {
            try { $r=$this->cachedStandard($id,$revision); }
            catch (\Throwable) { continue; }
            check($r['kernel']===$kernel && $r['build_id']===$build,
                  'Running kernel mismatch. Standard retry retained for the matching kernel and build.');
            return;
        }
    }
    function early(string $slot): void {
        check(!file_exists($this->root.'/boot/unraidsafemode') && !preg_match('/\bunraidsafemode\b/',read($this->root.'/proc/cmdline')),'Safe mode');
        check($slot!=='' && $this->slot()===$slot && !file_exists($this->run.'/active') &&
              !file_exists($this->run.'/attempted'),'Unselected or already handled');
        $this->storage();
        $selection=$this->takeSelection();
        check(is_file($this->root.'/boot/config/plugins/unraid-rtl8127.plg'),'Plugin missing');
        $dev=$this->target($slot);
        check(!is_link("$dev/driver") && in_array(trim(read("$dev/driver_override")),['','(null)'],true),'Device reserved or bound');
        [$id,$kernel,$build]=$this->currentTarget();
        $s=$this->state($id);
        $retry=$this->retryHash($id,$s);
        $fallbackOnly=false;
        if ($retry!==null) {
            $this->checkRetryKernel($id,$kernel,$build,$s);
            // Spend the attempt before selection, even if no package is usable.
            save($this->run.'/attempted','1');
            try { $this->resetRecovery($id); }
            catch (\Throwable) {
                $retry=null;
                $fallbackOnly=true;
                $this->fallbackNotice('Cannot clear pending retry. Repair boot storage before restarting.');
            }
        }
        $standard=$this->chooseStandard($id,$kernel,$build,$fallbackOnly,$s,$retry);
        [$r,$ko,$mode]=$this->bootDriver($selection,...$standard);
        if ($retry!==null && $r['revision']!==$s['trial'])
            $this->fallbackNotice('Requested retry unavailable. Staying on the confirmed Standard fallback.');
        if ($r['format']===1 && isset($s['good']) && $r['revision']>$s['good']) {
            try {
                if (isset($s['trial']) && $r['revision']<=$s['trial'])
                    check($s['trial']===$r['revision'] && $retry===$r['sha256'],'Retry no longer authorised');
                if ($retry===null) $this->resetRecovery($id);
                save($this->base."/cache/$id/state",json_encode(['trial'=>$r['revision']]+$s));
            } catch (\Throwable $e) {
                $blocked=$r['revision'];
                [$r,$ko]=$this->choose($id,$r['kernel'],$r['build_id'],true);
                $this->fallbackNotice("Cannot record trial $blocked. ".$e->getMessage().
                                      " Using verified Standard revision ".$r['revision'].'.');
            }
        }
        $this->bind($dev,$r,$ko);
        // A PCI driver symlink alone does not prove the probe registered a NIC.
        // Leave any live binding alone and withhold the active marker on failure.
        check(count(glob("$dev/net/*")?:[])===1,'Driver bound without exactly one network interface');
        $active=[$slot,$id,$r['revision'],$r['kernel'],$r['sha256']];
        if ($r['format']===2) $active[]='experimental';
        save($this->run.'/active',json_encode($active));
        // A failed bind or missing interface must leave the rollback barrier in place.
        if (isset($s['trial']) && $r['format']===1 && $r['revision']<=$s['good'] &&
            !$this->recovered($id,$s)) {
            try {
                $this->active();
                save($this->base.'/recovered/'.$id,$this->recoveryToken($s));
            } catch (\Throwable $e) {
                $this->fallbackNotice('Recovery not recorded. Staying on the fallback. '.$e->getMessage());
            }
        }
        if ($mode==='enable') {
            // Reuse the persistent format understood by earlier selector releases.
            $this->storage();
            save($this->base.'/selection',json_encode([$slot,$id,$r['sha256'],'keep']));
        }
    }
    function confirm(): void {
        $this->storage();
        $active=$this->active();
        check(!isset($active[5]),'Use Keep Experimental to confirm a patched driver');
        [$slot,$id,$rev,$kernel,$hash]=$active;
        $dev=$this->target($slot);
        $net=glob("$dev/net/*/carrier")?:[];
        check(count($net)===1 && trim(read($net[0]))==='1','No link');
        $cached=$this->decode(obj(read($this->base."/cache/$id/".sprintf('%09d.json',$rev))));
        check($cached['image']===$id && $cached['revision']===$rev && $cached['sha256']===$hash &&
              $cached['kernel']===$kernel && $cached['build_id']===buildId(read($this->root.'/sys/kernel/notes')),
              'Active driver no longer matches the cached package');
        $state=$this->state($id);
        check($this->retryHash($id,$state)===null,'A Standard retry is pending. Link confirmation is unavailable.');
        if (isset($state['missing'])) {
            check($state['good']===$rev && $this->confirmed($id,$rev,$hash) && sha($this->bootImage())===$id,
                  'Rebuild history only on the matching confirmed Standard fallback');
            // Treat all staged replacements as unconfirmed. Keep the newest
            // blocked until an explicit retry, even after history is rebuilt.
            unset($state['missing']);
            $issues=[];
            $state['previous']=0;
            $known=$this->confirmations()[$id]??[];
            krsort($known,SORT_NUMERIC);
            foreach ($known as $prior=>$expected) {
                if ($prior>=$rev) continue;
                try {
                    $r=$this->cachedStandard($id,$prior);
                    check($r['sha256']===$expected && $r['kernel']===$kernel &&
                          $r['build_id']===$cached['build_id'],'Previous fallback differs from confirmation');
                    $this->unpack($r);
                    $state['previous']=$prior;
                    break;
                } catch (\Throwable $e) {
                    $issues[]="Skipped confirmed predecessor $prior. ".$e->getMessage();
                }
            }
            $entries=@scandir($this->base."/cache/$id");
            check($entries!==false,'Cannot inspect staged replacements');
            foreach ($entries as $file) {
                if (!preg_match('/\A[0-9]{9}\.json\z/',$file)) continue;
                $candidate=(int)$file;
                if ($candidate<=$rev) continue;
                // A filename can only raise the block. It cannot grant trust.
                $state['trial']=max($state['trial']??0,$candidate);
                try { $this->cachedStandard($id,$candidate); }
                catch (\Throwable $e) {
                    $issues[]="Blocked unverifiable replacement $candidate. ".$e->getMessage();
                }
            }
            $this->resetRecovery($id);
            save($this->base."/cache/$id/state",json_encode($state,JSON_THROW_ON_ERROR));
            if ($issues) $this->fallbackNotice("History rebuilt for image $id. ".implode(' ',$issues).
                ' Check for drivers to repair available records. Inspect unresolved cache files before retrying.');
        }
        $recovering=isset($state['trial']) && $state['good']===$rev;
        if ($recovering)
            check(sha($this->bootImage())===$id,'Recovery confirmation requires the matching boot image');
        if (($state['good']??0)<$rev) {
            $previous=isset($state['good']) ? $this->choose($id,$kernel,$cached['build_id'],true)[0]['revision'] : 0;
            save($this->base."/cache/$id/state",json_encode(['good'=>$rev,'previous'=>$previous]));
        }
        $this->remember($slot,$id,$rev,$hash);
        if ($recovering) {
            // The fallback boot may have run out of space before writing its
            // marker. Recreate it without releasing the failed revision.
            save($this->base.'/recovered/'.$id,$this->recoveryToken($state)."\nconfirmed");
            if (str_starts_with((string)@file_get_contents($this->run.'/fallback'),'Recovery not recorded.'))
                @unlink($this->run.'/fallback');
        }
    }
    function retryTarget(): array {
        $this->loaderReady();
        $id=sha($this->bootImage());
        $state=$this->state($id);
        check(isset($state['trial']),'No failed trial for this image');
        check($this->retryHash($id,$state)===null,'A retry is already pending');
        $active=$this->active();
        check(!isset($active[5]) && !is_file($this->base.'/selection'),'Select Standard before retrying');
        [,$activeImage,$rev,,$hash]=$active;
        check($activeImage===$id && $rev===$state['good'] && $this->confirmed($id,$rev,$hash) &&
              $this->current()[0]['revision']===$rev,
              'Retry requires the confirmed fallback running on this image and no newer pending revision');
        $r=$this->decode(obj(read($this->base."/cache/$id/".sprintf('%09d.json',$state['trial']))));
        check($r['image']===$id && $r['revision']===$state['trial'] && $r['kernel']===$this->kernel()
              && $r['build_id']===buildId(read($this->root.'/sys/kernel/notes')),'Retry requires the matching running image');
        $this->unpack($r);
        return [$id,$state,$r['sha256']];
    }
    function retry(): void {
        $this->storage();
        [$id,$state,$hash]=$this->retryTarget();
        save($this->base.'/recovered/'.$id,$this->recoveryToken($state)."\nretry:".$id.':'.$hash);
    }
    function pcieLink(string $device,string $which): array {
        $speed=trim((string)@file_get_contents("$device/{$which}_link_speed"));
        $width=trim((string)@file_get_contents("$device/{$which}_link_width"));
        $rates=['2.5'=>1,'5'=>2,'8'=>3,'16'=>4,'32'=>5,'64'=>6,'128'=>7];
        $rate=null;
        if (preg_match('~^([0-9]{1,3}(?:\.[0-9]{1,3})?)\s+GT/s(?: PCIe)?$~i',$speed,$m)) {
            $rate=(string)(float)$m[1];
            if ((float)$rate<=0) $rate=null;
        }
        $lanes=in_array($width,['1','2','4','8','12','16','32'],true) ? (int)$width : null;
        $label=isset($rates[$rate]) ? 'Gen '.$rates[$rate] : 'Gen unknown';
        $label.=$lanes ? ' x'.$lanes : ' / width unknown';
        if ($rate!==null) $label.=" ($rate GT/s)";
        if ($rate===null && $lanes===null) $label='unavailable';
        return [$label,$rate,$lanes];
    }
    function adapterStatus(string $slot): array {
        $device=$this->root.'/sys/bus/pci/devices/'.$slot;
        [$now,$rate,$lanes]=$this->pcieLink($device,'current');
        [$max,$maxRate,$maxLanes]=$this->pcieLink($device,'max');
        $binding=basename((string)@readlink("$device/driver"))?:'unbound';
        $lines=["Adapter  $slot / $binding","  PCIe link  $now","  Card maximum  $max"];
        if (($rate!==null && $maxRate!==null && (float)$rate<(float)$maxRate) ||
            ($lanes!==null && $maxLanes!==null && $lanes<$maxLanes))
            $lines[]='  PCIe link is below the card maximum. Check the slot and lane allocation.';
        foreach (glob("$device/net/*")?:[] as $iface) {
            $carrier=trim((string)@file_get_contents("$iface/carrier"));
            $speed=trim((string)@file_get_contents("$iface/speed"));
            $link=match ($carrier) {
                '0'=>'no carrier',
                '1'=>preg_match('/^\d+$/',$speed) && (int)$speed>0 ? "$speed Mb/s" : 'up, speed unknown',
                default=>'link unknown',
            };
            $lines[]='  Ethernet  '.basename($iface).' / '.$link;
            if ($carrier==='1' && preg_match('/^\d+$/',$speed) && (int)$speed>0 && (int)$speed<10000)
                $lines[]='  Below 10 Gb/s. Check the link partner, cable and SFP+ module if applicable.';
        }
        return $lines;
    }
    function status(?bool &$canRetry=null): string {
        $canRetry=false;
        $devices=$this->devices();
        $lines=['Running kernel  '.$this->kernel(),'Selected PCI device  '.($this->slot()?:'disabled'),
                'Detected candidates  '.(implode(', ',array_keys($devices))?:'none')];
        $pendingCancel=is_file($this->run.'/cancel-pending');
        if ($pendingCancel)
            $lines[]='Experimental cancellation pending. Repair boot storage and select Standard before restarting. The saved request may still run on a future boot.';
        elseif (!is_file($this->base.'/selection')) $lines[]='Driver choice  Standard';
        foreach ($devices as $addr=>$device) {
            if ($device==='0x8127') array_push($lines,...$this->adapterStatus($addr));
        }
        $paths=['Next boot'=>$this->root.'/boot/bzimage','Rollback'=>$this->root.'/boot/previous/bzimage'];
        try {
            $branch=$this->bootImage();
            if ($branch!==$paths['Next boot']) {
                $paths=['Selected boot branch'=>$branch,'Default image'=>$paths['Next boot'],'Rollback'=>$paths['Rollback']];
            }
        } catch (\Throwable $e) {
            $lines[]='Boot image selection unknown. '.$e->getMessage();
            $paths=['Default image'=>$paths['Next boot'],'Rollback'=>$paths['Rollback']];
        }
        foreach ($paths as $label=>$p) {
            if ($label==='Rollback' && !is_file($p)) continue;
            try {
                $id=sha($p);
                [$r]=$this->choose($id);
                if (!$pendingCancel && $p===($branch??null) && is_file($this->base.'/selection')) {
                    try {
                        [$r,,$mode]=$this->selectedTrial($r,obj(read($this->base.'/selection')));
                        $lines[]='Driver choice  Experimental '.match ($mode) {
                            'once'=>'for one boot',
                            'enable'=>'will stay enabled after the first successful startup',
                            'keep'=>'enabled',
                        };
                    } catch (\Throwable $e) { $lines[]='Using Standard. '.$e->getMessage(); }
                }
                $lines[]="$label  ".$r['kernel'].' / '.$r['driver'].' / rev '.$r['revision'].' verified locally';
                $state=$this->state($id);
                if ($this->retryHash($id,$state)!==null) {
                    $lines[]=$r['revision']===$state['trial'] ?
                        'One retry pending for Standard revision '.$state['trial'].'.' :
                        'Requested retry unavailable. The confirmed Standard fallback will load.';
                } elseif (isset($state['trial'])) {
                    $lines[]='Revision '.$state['trial'].' unconfirmed. Last working revision '.$state['good'].'. '.
                        ($this->recovered($id,$state)?'Recovery boot completed.':'Recovery boot required before another update.');
                }
                if (isset($state['missing']))
                    $lines[]='Recovery history missing. Only verified confirmed Standard drivers are allowed. Confirm the working fallback to rebuild history.';
                if (isset($state['good']) && $r['revision']<$state['good']) {
                    $lines[]='Using the previously confirmed revision.';
                    if ($this->needsRepair($id,$state['good'])) $lines[]=$this->repairHint($id,$state['good']);
                }
            } catch (\Throwable $e) { $lines[]="$label  ".$e->getMessage(); }
        }
        if ($this->slot()) {
            try { $this->target($this->slot()); $this->loaderReady(); }
            catch (\Throwable $e) { $lines[]='Loader not ready. '.$e->getMessage(); }
        }
        if (is_file($this->run.'/active') && $this->slot()) {
            try {
                $active=$this->active();
                [$slot,$image,$rev,$kernel]=$active;
                $state=$this->state($image);
                $confirmed=in_array($rev,[$state['good']??0,$state['previous']??0],true) &&
                           $this->confirmed($image,$rev,$active[4]);
                if (isset($active[5])) {
                    $lines[]="Loaded at boot  $slot / $kernel / Experimental rev $rev";
                    if (!is_file($this->base.'/selection')) {
                        try {
                            [$trial]=$this->experimental($this->current()[0]);
                            $this->checkActiveChoice($active,$trial,true);
                            $lines[]='Standard will resume at the next boot unless you keep Experimental.';
                        } catch (\Throwable $e) { $lines[]=$e->getMessage(); }
                    }
                } else $lines[]="Loaded at boot  $slot / $kernel / rev $rev / ".($confirmed?'confirmed':'awaiting confirmation');
                if (isset($state['trial']) && $rev===$state['good'] && $this->retryHash($image,$state)===null) {
                    try { $this->retryTarget(); $canRetry=true; }
                    catch (\Throwable $e) { $lines[]='Retry unavailable. '.$e->getMessage(); }
                }
            } catch (\Throwable $e) { $lines[]='Cannot verify active driver. '.$e->getMessage(); }
        }
        if ($pending=$this->pendingRestart()) {
            $lines[]='Restart required to activate Realtek RTL8127 '.$pending['driver'].' (revision '.$pending['revision'].').';
            if (is_file($this->run.'/notification-error')) $lines[]=read($this->run.'/notification-error');
        }
        foreach (['error','refresh','plugin-update','fallback'] as $f) {
            if (is_file($this->run.'/'.$f))
                $lines[]=($f==='refresh'?'Last driver check':ucfirst($f)).'  '.read($this->run.'/'.$f);
        }
        $lines[]='Cached kernel images  '.count(glob($this->base.'/cache/*',GLOB_ONLYDIR)?:[]);
        return implode("\n",$lines)."\n";
    }
}
function main(array $argv): void {
    $d=new Driver();
    $action=$argv[1]??'status';
    $lock=$d->lock();
    switch ($action) {
        case 'install':
            check(preg_match(OS_VERSION,read('/etc/unraid-version')),'Requires Unraid 7.4');
            $d->retryCancellation();
            $seed=read(APP.'/seed.json');
            $d->stage($seed,true);
            $d->storage(true);
            $trials=obj($seed)['experimental']??[];
            save($d->base.'/experimental.json',json_encode($trials,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
            save($d->base.'/driver.php',read(__FILE__));
            save($d->base.'/rtl8127.cron',"17 */6 * * * /usr/bin/php ".APP."/driver.php scheduled 2>&1 | /usr/bin/logger -t unraid-rtl8127\n");
            $d->notifyRestart();
            echo "RTL8127 packages staged. Existing network unchanged.\n";
            break;
        case 'scheduled':
        case 'refresh':
            $json=$d->refresh();
            // A successful download can use a different NIC. Only explicit confirmation
            // may replace a known working revision.
            if ($action==='scheduled') {
                try {
                    if ($update=$d->pluginUpdate($json)) {
                        fclose($lock);
                        echo run(['/usr/local/sbin/plugin','install',$update]);
                        check(sha('/boot/config/plugins/unraid-rtl8127.plg')===sha($update),'Installed plugin file does not match download');
                    }
                    @unlink($d->run.'/plugin-update');
                } catch (\Throwable $e) {
                    save($d->run.'/plugin-update','Signed plugin update failed. '.$e->getMessage());
                    throw $e;
                }
            }
            break;
        case 'early':
            $d->onAdd($argv[2]??'');
            break;
        case 'enable': $d->configure($argv[2]??''); break;
        case 'disable': $d->configure('off'); break;
        case 'confirm': $d->confirm(); break;
        case 'restore':
            check(count($argv)===5 && preg_match('/\A[1-9][0-9]{0,8}\z/',$argv[4]),
                  'Usage: restore /path/to/catalog.json IMAGE_SHA256 REVISION');
            $n=$d->restore($argv[2],$argv[3],(int)$argv[4]);
            echo $n ? "Confirmed Standard package restored.\n" : "Confirmed Standard package already present.\n";
            break;
        case 'retry': $d->retry(); break;
        case 'remove':
            $d->configure('off');
            $d->autoPlugin(false);
            foreach (['rtl8127.cron','driver.php','experimental.json','confirmed'] as $f) if (is_file($d->base.'/'.$f)) check(unlink($d->base.'/'.$f),'Removal failed');
            foreach (['RTL8127.page','README.md','seed.json','driver.php'] as $f)
                if (is_file(APP.'/'.$f) || is_link(APP.'/'.$f)) check(@unlink(APP.'/'.$f),'Cannot remove '.$f);
            @rmdir(APP);
            echo "Loader and schedule removed. Inactive driver cache retained for recovery.\n";
            break;
        case 'status': echo $d->status(); break;
        default: throw new \InvalidArgumentException('Unknown action');
    }
}
if (PHP_SAPI==='cli' && realpath($argv[0])===__FILE__) {
    try { main($argv); }
    catch (\Throwable $e) { fwrite(STDERR,'RTL8127: '.$e->getMessage()."\n"); exit(1); }
}
