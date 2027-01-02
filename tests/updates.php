<?php
// Settings after an offline cold install in the isolated Unraid test root, before adding a NIC.
namespace RTL8127;
require_once '/usr/local/emhttp/plugins/unraid-rtl8127/driver.php';
$d=new Driver();
check($d->devices()===[] && !$d->slot() && !is_file($d->rule),'Expected a disabled loader without an adapter');
function updatesPage(string $action='',string $token='fixture'): string {
    $var=['csrf_token'=>'fixture'];
    $_SERVER['REQUEST_METHOD']=$action?'POST':'GET';
    // The native Unraid preprocessor consumes csrf_token before the page runs.
    $_POST=['rtl_csrf_token'=>$token,'rtl_action'=>$action];
    ob_start();
    include APP.'/RTL8127.page';
    return ob_get_clean();
}
function checkSwitch(string $html,bool $on): void {
    $value=$on?'auto-off':'auto-on';
    $checked=$on?'true':'false';
    $text=$on?'On':'Off';
    check(substr_count($html,'role="switch"')===1 && str_contains($html,'value="'.$value.'"') &&
          str_contains($html,'aria-checked="'.$checked.'"') && str_contains($html,"<strong>$text</strong>") &&
          str_contains($html,'Standard driver downloads continue either way'),'Incorrect update switch or help text');
}
$flag=$d->base.'/auto-plugin';
$original=getenv('MODE')==='signed';
checkSwitch(updatesPage(),$original);
$refresh=read($d->run.'/refresh');
$installed=sha('/boot/config/plugins/unraid-rtl8127.plg');
foreach ([!$original,$original] as $on) {
    $action=$on?'auto-on':'auto-off';
    $html=updatesPage($action,'stale');
    check(str_contains($html,'renew the session'),'Accepted stale session');
    checkSwitch($html,!$on);
    $lock=$d->lock();
    $html=updatesPage($action);
    fclose($lock);
    check(str_contains($html,'Another operation in progress'),'Missing lock failure');
    checkSwitch($html,!$on);
    $html=updatesPage($action);
    checkSwitch($html,$on);
    check(str_contains($html,'Automatic plugin updates are '.($on?'on.':'off.')),'Missing confirmation');
    check(is_file($flag)===$on && (!$on || read($flag)==="yes\n"),'Update preference not saved');
    checkSwitch(updatesPage($action),$on); // Replaying a POST must not invert the switch.
    checkSwitch(updatesPage(),$on);
}
check(rename('/boot/bzimage','/boot/bzimage-test'),'Cannot stage missing boot storage');
$html=updatesPage($original?'auto-off':'auto-on');
check(str_contains($html,'Automatic plugin updates · Unknown') && !str_contains($html,'role="switch"') &&
      str_contains($html,'Boot storage unavailable') && is_file($flag)===$original,'Unknown preference misreported');
check(rename('/boot/bzimage-test','/boot/bzimage'),'Cannot restore boot image fixture');
checkSwitch(updatesPage(),$original);
check($refresh===read($d->run.'/refresh') && $installed===sha('/boot/config/plugins/unraid-rtl8127.plg') &&
      !$d->slot() && !is_file($d->rule),'Changing the switch affected the loader or ran an update');
echo "PASS Settings preserves automatic plugin updates across upgrades and cold install, On/Off, reload, duplicate POST, stale session, lock and unavailable storage without a NIC\n";
