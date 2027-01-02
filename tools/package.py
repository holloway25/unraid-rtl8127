"""Build a single-file Unraid plugin. Use disposable test keys in CI."""
import argparse, base64, hashlib, json, lzma, re, subprocess, xml.etree.ElementTree as ET
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
EXPERIMENTAL_REVISION=4
APP='/usr/local/emhttp/plugins/unraid-rtl8127'
HOOK='/usr/local/emhttp/plugins/dynamix.plugin.manager/post-hooks/unraid-rtl8127'
URL='https://raw.githubusercontent.com/holloway25/unraid-rtl8127/main/unraid-rtl8127.plg'
def sha(b): return hashlib.sha256(b).hexdigest()
def b64(b): return base64.b64encode(b).decode()
def compact(x): return json.dumps(x,separators=(',',':'),sort_keys=True).encode()

def signed(meta,key):
    body=compact(meta)
    sig=subprocess.check_output(['openssl','dgst','-sha256','-sign',str(key)],input=body)
    return dict(body=b64(body),sig=b64(sig))

def module(pin,path,fmt):
    m=pin.copy()
    xz=path.read_bytes()
    decoder=lzma.LZMADecompressor(format=lzma.FORMAT_XZ,memlimit=64<<20)
    ko=decoder.decompress(xz,max_length=(2<<20)+1)
    if not decoder.eof or decoder.unused_data or len(ko)>2<<20 or sha(ko)!=m['sha256']:
        raise ValueError('Unapproved build for '+m['kernel'])
    def field(name):
        return subprocess.check_output(['modinfo','-F',name,str(path)],text=True).strip()
    full_version=field('version')
    if (full_version!=m['driver']+'-NAPI-DASH' or field('name')!='r8127' or field('depends')
        or field('vermagic')!=m['vermagic'] or not m['vermagic'].startswith(m['kernel']+' ')):
        raise ValueError('Unexpected module identity')
    m.update(format=fmt,driver=full_version,xz=b64(xz),xz_sha256=sha(xz))
    return m

def manifest_bytes(seed,pub,version):
    src=ROOT/'src'
    php=(src/'driver.php').read_text().replace('@@PUBKEY@@',pub).replace('@@VERSION@@',version).encode()
    xml=ET.Element('PLUGIN',name='unraid-rtl8127',author='holloway25',version=version,
                   icon='icon-network',launch='Settings/RTL8127',pluginURL=URL,min='7.4.0-beta.1',max='7.4.999',support='https://github.com/holloway25/unraid-rtl8127')
    changes=('A verified running kernel or build ID mismatch now preserves a pending Standard retry. '
             'Missing packages still spend a matching attempt. Incomplete release listings no longer '
             'block discovery of independent kernels. Driver files are unchanged.')
    ET.SubElement(xml,'CHANGES').text=changes
    def file(name,data,mode='0644'):
        f=ET.SubElement(xml,'FILE',Name=name,Type='base64',Mode=mode)
        ET.SubElement(f,'SHA256').text=sha(data)
        ET.SubElement(f,'INLINE').text=b64(data)
    file(APP+'/driver.php',php)
    file(APP+'/seed.json',seed)
    file(APP+'/README.md',(src/'README.md').read_bytes())
    file(APP+'/RTL8127.page',(src/'RTL8127.page').read_bytes())
    file(HOOK,(src/'hook.sh').read_bytes(),'0755')
    def script(method,script):
        f=ET.SubElement(xml,'FILE',Run='/bin/bash',Method=method)
        ET.SubElement(f,'INLINE').text=script+'\n'
    script('install',f'set -e\n/usr/bin/php {APP}/driver.php install')
    # Cleanup must work after an interrupted uninstall, even when both copies
    # of the PHP loader have already gone. Run the exact signed installer code.
    script('remove',f'''set -e -o pipefail
cleanup=$(mktemp /tmp/unraid-rtl8127-remove.XXXXXXXX)
trap 'rm -f -- "$cleanup"' EXIT
printf '%s' '{b64(php)}' | /usr/bin/base64 -d > "$cleanup"
/usr/bin/php "$cleanup" remove
rm -f {HOOK}
/bin/bash /usr/local/sbin/update_cron''')
    ET.indent(xml)
    return ET.tostring(xml,encoding='utf-8',xml_declaration=True)

def package(key,version,dest,experimental=False):
    pins=json.loads((ROOT/'trial/pins.json').read_text()) if experimental else {}
    trials={}

    if not re.fullmatch(r'\d{4}\.\d{2}\.\d{2}[a-z]?',version): raise ValueError('Bad version')
    pub=subprocess.check_output(['openssl','pkey','-in',str(key),'-pubout']).decode().strip()
    records=[]
    images=set()
    releases=set()
    for target in sorted((ROOT/'targets').glob('*/target.json')):
        m=json.loads(target.read_text())
        if m['image'] in images or releases.intersection(m['releases']) or target.parent.name not in m['releases']:
            raise ValueError('Overlapping or mislabelled target '+target.parent.name)
        images.add(m['image'])
        releases.update(m['releases'])
        name=target.parent.name
        standard=module(m,dest/(name+'.ko.xz'),1)
        records.append(signed(standard,key))
        if name in pins:
            trial=ROOT/'build/trial'/name
            meta=json.loads((trial/'target.json').read_text())
            expected=dict(m,sha256=pins[name],revision=EXPERIMENTAL_REVISION,
                          patch_sha256=sha((ROOT/'trial/r8127-11.017.02.patch').read_bytes()))
            if meta!=expected or pins[name]==m['sha256'] or m['driver']!='11.017.02':
                raise ValueError('Review the experimental build for '+name)
            # Format 2 cannot be accepted by any Standard catalog reader.
            candidate=module(meta,trial/'test1-r8127.ko.xz',2)
            candidate.update(standard_sha256=m['sha256'],standard_revision=m['revision'])
            trials[m['image']]=signed(candidate,key)
    if not records: raise ValueError('No packages')
    if experimental and (not trials or len(trials)!=len(pins)): raise ValueError('Missing experimental builds')
    seed=compact({'records':records,'experimental':trials})
    if len(seed)>16777216: raise ValueError('Catalog exceeds loader limit')
    out=dest/'unraid-rtl8127.plg'
    manifest=manifest_bytes(seed,pub,version)
    plugin=signed(dict(name='unraid-rtl8127',version=version,sha256=sha(manifest)),key)
    catalog=compact(dict(records=records,plugin=plugin))
    if len(catalog)>16777216 or len(manifest)>25165824: raise ValueError('Output exceeds update limits')
    for path,data in [(out,manifest),(dest/'catalog.json',catalog)]:
        tmp=path.with_suffix(path.suffix+'.part')
        tmp.write_bytes(data)
        tmp.replace(path)
    print(out,len(records),'images',out.stat().st_size,'bytes',sha(out.read_bytes()))

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--key',required=True,type=Path)
    parser.add_argument('--version',required=True)
    parser.add_argument('--dist',type=Path,default=ROOT/'dist')
    parser.add_argument('--experimental',action='store_true',help='Include pinned trial builds separately from Standard')
    args=parser.parse_args()
    if args.key.resolve().is_relative_to(ROOT): raise SystemExit('Keep signing keys outside the repository')
    package(args.key,args.version,args.dist,args.experimental)
