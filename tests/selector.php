<?php
// Runs only in the private test root after the Standard probe has succeeded.
namespace RTL8127;
function php_uname(string $mode='a'): string {
    return $mode==='r' ? trim(read('/tmp/test-kernel')) : \php_uname($mode);
}
require_once '/usr/local/emhttp/plugins/unraid-rtl8127/driver.php';
check(read('/sbin/insmod')===read('/tmp/mock-insmod'),'Isolated driver stub required');
$d=new Driver();
if (!obj(read($d->base.'/experimental.json'))) exit;
function page(string $action='',string $ack='',string $token='fixture'): string {
    $var=['csrf_token'=>'fixture'];
    $_SERVER['REQUEST_METHOD']=$action?'POST':'GET';
    $_POST=['csrf_token'=>$token,'rtl_action'=>$action,'trial_ack'=>$ack];
    ob_start();
    include APP.'/RTL8127.page';
    return ob_get_clean();
}
function restartFixture(Driver $d): array {
    $slot=$d->slot();
    $dev=$d->target($slot);
    $kernel=$d->kernel();
    unlink($d->run.'/active');
    @unlink($d->run.'/attempted');
    unlink($dev.'/driver');
    unlink("/lib/modules/$kernel/extra/unraid-rtl8127/r8127.ko");
    save("$dev/driver_override","(null)\n");
    run(['/sbin/depmod','-a',$kernel]);
    $d->onAdd($slot);
    return $d->active();
}
$standard=$d->active();
$html=page();
check(str_contains($html,'value="experimental"') && str_contains($html,'value="enable-experimental"'),'Missing driver choice');
check(str_contains(page('enable-experimental','yes','stale'),'renew the session'),'CSRF check failed');
check(str_contains(page('enable-experimental'),'Confirm the trial precautions'),'Missing acknowledgement accepted');
check(!is_file($d->base.'/selection'),'Rejected request changed selection');
save($d->run.'/cancel-pending','unreadable');
$html=page('enable-experimental','yes');
check(str_contains($html,'cancellation pending') && str_contains($html,'Use Standard on next boot') &&
      !str_contains($html,'value="experimental"') && !is_file($d->base.'/selection'),
      'Unknown cancellation must offer Standard even without a readable selection');
check(str_contains(page('standard'),'Standard selected') && !is_file($d->run.'/cancel-pending'),
      'Explicit cancellation failed');
echo "PASS Settings resolves unknown cancellation with explicit Standard\n";
check(str_contains(page('enable-experimental','yes'),'Use Standard on next boot'),'Enable failed');
check($standard===$d->active(),'Enable changed the running driver');
$first=restartFixture($d);
check(isset($first[5]) && $first[4]!==$standard[4],'Direct activation did not load Experimental');
check(str_contains(page(),'Experimental enabled') && restartFixture($d)===$first,'Direct activation did not persist');
check(str_contains(page('standard'),'Standard selected') && restartFixture($d)===$standard,'Standard not restored');
check(str_contains(page('experimental','yes'),'try Experimental once'),'Trial action missing');
check(restartFixture($d)===$first && str_contains(page(),'value="keep"'),'Trial did not offer Keep');
check(str_contains(page('keep','yes'),'Experimental confirmed') && restartFixture($d)===$first,'Keep action failed');
check(str_contains(page('standard'),'Standard selected') && restartFixture($d)===$standard,'Cancel failed');
if (is_file('/tmp/previous-experimental.json')) {
    $bundle=$d->base.'/experimental.json';
    $current=read($bundle);
    save($bundle,read('/tmp/previous-experimental.json'));
    check(str_contains(page('experimental','yes'),'try Experimental once'),'Could not stage previous release');
    $previous=restartFixture($d);
    check(isset($previous[5]) && $previous[2]===3 && str_contains(page(),'value="keep"'),'Expected running revision 3');
    save($bundle,$current);
    $html=page();
    check(!str_contains($html,'value="keep"') && !str_contains($html,'unless you keep Experimental') &&
          str_contains($html,'Select the new Experimental revision separately'),'Superseded package still offers Keep');
    page('keep','yes');
    check(!is_file($d->base.'/selection') && $d->active()===$previous,'Superseded Keep changed driver state');
    check(restartFixture($d)===$standard,'Superseded trial failed to return to Standard');
    echo "PASS actual signed Experimental 3 to 4 upgrade hides Keep and returns to Standard\n";
}
echo "PASS Settings actions, direct enable, repeated boots, trial, keep and Standard return\n";
