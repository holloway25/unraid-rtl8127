<?php
// Run only inside the disposable Unraid integration root. ShowPlugins clears its alert file.
chdir('/usr/local/emhttp');
$_SERVER['DOCUMENT_ROOT']=getcwd();
$_SERVER['REQUEST_METHOD']='GET';
$_GET=['init'=>'true','check'=>'true'];
ob_start();
require 'plugins/dynamix.plugin.manager/include/ShowPlugins.php';
$html=ob_get_clean();
if (substr_count($html,'id="unraid-rtl8127"')!==1 ||
    !str_contains($html,'<strong>Realtek RTL8127 Driver</strong>') ||
    !str_contains($html,'<td>Holloway25</td>') ||
    !str_contains($html,'RTL8127ATF SFP+') ||
    !str_contains($html,'href="/Settings/RTL8127">Settings</a>') ||
    !preg_match("~<a href='(/Settings/RTL8127)' class='list'><i class='icon-network list'></i></a>~",$html,$match)) {
    throw new RuntimeException("Missing plugin listing or launch links: ".$html);
}
require_once 'webGui/include/PageBuilder.php';
$site=[];
build_pages('plugins/unraid-rtl8127/*.page');
$page=$site[basename($match[1])]??[];
if (($page['Menu']??'')!=='OtherSettings' || ($page['Title']??'')!=='Realtek RTL8127 Driver' ||
    ($page['Markdown']??'')!=='false') throw new RuntimeException('Broken settings route');
ob_start();
eval('?>'.parse_text($page['text']));
$settings=ob_get_clean();
if (!str_contains($settings,'verified locally') || !str_contains($settings,'RTL8127ATF SFP+') ||
    !str_contains($settings,'by Holloway25') || !str_contains($settings,'role="switch"') ||
    !str_contains($settings,'disabled>Try Experimental for one boot') ||
    !str_contains($settings,'disabled>Enable Experimental') || is_file('/boot/config/plugins/unraid-rtl8127/selection')) {
    throw new RuntimeException('Broken settings content');
}
echo "PASS Installed Plugins row, network icon, Settings link and page\n";
