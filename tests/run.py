"""Test the exact files embedded in the plugin with real driver packages and simulated PCI/boot state."""
import argparse, base64, json, lzma, shutil, subprocess, sys, tempfile
from pathlib import Path
from xml.etree import ElementTree as ET
ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tools'))
import package
parser=argparse.ArgumentParser()
parser.add_argument('--key',type=Path,required=True)
parser.add_argument('--dist',type=Path,default=ROOT/'dist')
parser.add_argument('--images',type=Path,required=True,help='folder with <version>/bzimage and <version>/kernel.notes')
a=parser.parse_args()
with tempfile.TemporaryDirectory() as td:
    d=Path(td)
    xml=ET.parse(a.dist/'unraid-rtl8127.plg').getroot()
    assert xml.attrib['pluginURL']==package.URL and xml.attrib['name']=='unraid-rtl8127'
    for f in xml.findall('FILE'):
        if f.get('Name'):
            data=base64.b64decode(f.findtext('INLINE'),validate=True)
            assert package.sha(data)==f.findtext('SHA256')
            path=d/Path(f.get('Name')).name
            path.write_bytes(data)
            if path.suffix in ('.php','.page'): subprocess.run(['php','-l',path],check=True)
            else:
                if path.name=='unraid-rtl8127': subprocess.run(['bash','-n',path],check=True)
        else: subprocess.run(['bash','-n'],input=f.findtext('INLINE').encode(),check=True)
    remote=json.loads((a.dist/'catalog.json').read_bytes())
    seed=json.loads((d/'seed.json').read_bytes())
    assert seed['records']==remote['records']
    signed=json.loads(base64.b64decode(remote['plugin']['body'],validate=True))
    assert signed['version']==xml.attrib['version']
    assert signed['sha256']==package.sha((a.dist/'unraid-rtl8127.plg').read_bytes())
    # The shared driver must retain the ATF fibre and SFP+ code in every shipped module.
    required={'rtl8127_check_fiber_mode_support','rtl8127_sds_sfp_connected_8127',
              'rtl8127_sds_If_i2c_is_10g_sfp_cap','rtl8127_read_sfp_module_eeprom'}
    entries=[('Standard',None,record) for record in remote['records']]
    entries.extend(('Experimental',image,record) for image,record in seed['experimental'].items())
    for variant,image,record in entries:
        m=json.loads(base64.b64decode(record['body'],validate=True))
        if image is not None:
            assert m['image']==image and m['format']==2 and m['revision']==package.EXPERIMENTAL_REVISION
        else:
            assert m['format']==1
        ko=d/'r8127.ko'
        ko.write_bytes(lzma.decompress(base64.b64decode(m['xz'],validate=True)))
        assert package.sha(ko.read_bytes())==m['sha256']
        lines=subprocess.check_output(['nm','--defined-only',ko],text=True).splitlines()
        present={line.split()[-1] for line in lines if len(line.split())==3 and line.split()[1] in ('t','T')}
        expected=required | ({'rtl8127_sfp_target_speed'} if image is not None else set())
        missing=expected-present
        if missing: raise ValueError('Review SFP+ code for '+m['kernel']+': '+str(sorted(missing)))
        print('PASS',variant,m['kernel'],'contains fibre detection, SFP presence, EEPROM and 10G capability code',flush=True)
    (d/'remote.json').write_bytes(package.compact(remote))
    remote['plugin']=package.signed(dict(name='unraid-rtl8127',version='2099.01.01',sha256=package.sha(b'future')),a.key)
    (d/'future.json').write_bytes(package.compact(remote))
    print('PASS XML structure and embedded files',flush=True)
    kernels={}
    for target in sorted((ROOT/'targets').glob('*/target.json')):
        os=target.parent.name
        kernels[os]=json.loads(target.read_text())['kernel']
        shutil.copyfile(a.images/os/'bzimage',d/(os+'.bzimage'))
        shutil.copyfile(a.images/os/'kernel.notes',d/(os+'.notes'))
    (d/'images.json').write_bytes(package.compact(kernels))
    orig=next(m for m in (json.loads(base64.b64decode(r['body'])) for r in remote['records']) if '7.4.1' in m['releases'])
    for file,meta in [('new',dict(orig,revision=orig['revision']+1)),('later',dict(orig,revision=orig['revision']+2)),('queued',dict(orig,revision=orig['revision']+3)),('wrong',dict(orig,revision=orig['revision']+1,vermagic=orig['vermagic']+' wrong'))]:
        (d/(file+'.json')).write_bytes(package.compact({'records':[package.signed(meta,a.key)]}))
    # A separately signed, same-revision fixture with a different module hash.
    changed=dict(orig,revision=orig['revision']+2,sha256='a'*64)
    (d/'changed.json').write_bytes(package.compact({'records':[package.signed(changed,a.key)]}))
    subprocess.run(['php',ROOT/'tests/boot.php',d],check=True)
    if shutil.which('udevadm') and 'verify' in subprocess.check_output(['udevadm','--help'],text=True):
        rule=subprocess.check_output(['php','-r',r'require $argv[1]; echo \RTL8127\RULE, PHP_EOL;',d/'driver.php'])
        (d/'59-unraid-rtl8127.rules').write_bytes(rule)
        subprocess.run(['udevadm','verify',d/'59-unraid-rtl8127.rules'],check=True)
