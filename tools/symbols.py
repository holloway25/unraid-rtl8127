"""Derive only vmlinux exports from the shipped x86-64 kernel. Require every import to be built in."""
import csv,lzma,struct,sys,subprocess
from pathlib import Path

from kernel import check,sections,z,vmlinux,build_id
bz=Path('bzimage').read_bytes()
elf=vmlinux(bz)
Path('stock-vmlinux').write_bytes(elf)
sec=sections(elf)
strings_addr,strings=sec['__ksymtab_strings']
exports={}
for kind in ('__ksymtab','__ksymtab_gpl'):
    base,data=sec[kind]
    for off in range(0,len(data),12):
        _,name,ns=struct.unpack_from('<iii',data,off)
        key=z(strings,base+off+4+name-strings_addr)
        check(key and key not in exports,'duplicate or empty name')
        exports[key]=(kind,z(strings, base+off+8+ns-strings_addr))
with open("stock-builtin-exports.tsv","w") as f:
    f.write("name\texport_section\tnamespace\n")
    for name,(kind,ns) in sorted(exports.items()):
        f.write(f"{name}\t{kind}\t{ns}\n")
import json, re
meta=json.loads(Path('target.json').read_text())
release=meta['kernel']
check(len(exports)>10000,'incomplete export table')
smap=Path('release-source/src')/('linux-'+release)/'System.map'
positions={r.split()[2][10:]:int(r.split()[0],16) for r in smap.read_text().splitlines() if ' __ksymtab_' in r}
check(positions.keys()==exports.keys(),'System.map mismatch')
for name,pos in positions.items():
    base,raw=sec[exports[name][0]]
    check(base<=pos<base+len(raw),'GPL export range mismatch')
notes=sec['.notes'][1]
Path('kernel.notes').write_bytes(notes)
check(build_id(sec)==meta["build_id"],"kernel identity mismatch")
print(f'{len(exports)} built-in exports verified from bzimage')
def sym(key):
    kind,ns=exports[key]
    return ('EXPORT_SYMBOL_GPL' if kind=='__ksymtab_gpl' else 'EXPORT_SYMBOL',ns)
if sys.argv[1]!='--verify':
    target=Path(sys.argv[1])
    config=target.with_name('.config').read_text().splitlines()
    check('# CONFIG_MODVERSIONS is not set' in config and '__kcrctab' not in sec,'unexpected versioning')
    with target.open('x') as f:
        for name in sorted(exports):
            mode,ns=sym(name)
            f.write(f'0x00000000\t{name}\tvmlinux\t{mode}\t{ns}\n')
    sys.exit(0)

def out(*args):
    return subprocess.check_output(args,text=True).strip()
ko=sys.argv[2]
def field(k,m=ko):
    return out('modinfo','-F',k,m)
module=sections(Path(ko).read_bytes())
stock=sections(Path('r8169.ko').read_bytes())
check(len(module['.gnu.linkonce.this_module'][1])==len(stock['.gnu.linkonce.this_module'][1]),'module struct size differs')
check('__versions' not in module,'unexpected version section')
check(field('name')=='r8127' and field('version')==meta['driver']+'-NAPI-DASH','wrong driver')
check(field('vermagic')==field('vermagic','r8169.ko')==release+' SMP preempt mod_unload','vermagic mismatch')
check(any(a.startswith('pci:v000010ECd00008127sv') for a in field('alias').splitlines()),'missing PCI ID')
check(not field('depends'),'unexpected dependencies')
names=sorted(row.split()[-1] for row in out('nm','-u',ko).splitlines())
missing=set(names)-exports.keys()
check(names and not missing,f'missing built-in symbols {missing}')
with open('imports8127.tsv','w') as f:
    f.write('symbol\tprovider\texport\tnamespace\n')
    for name in names:
        mode,ns=sym(name)
        f.write(f'{name}\tvmlinux\t{mode}\t{ns}\n')
print(f'PASS: {len(names)} imports verified, {sum(sym(n)[0].endswith("_GPL") for n in names)} GPL-only, no external module providers')
print('PASS: module structure size',len(module['.gnu.linkonce.this_module'][1]),'bytes, vermagic matches stock r8169')

import shutil,tempfile,hashlib
def run(*args):
    p=subprocess.run(args,text=True,check=True,capture_output=True)
    check(not p.stderr,p.stderr)
    return p.stdout.strip()
print('System.map matches all',len(positions),'built-in kernel exports and both export classes.',flush=True)
with tempfile.TemporaryDirectory(prefix='offline-8127-') as root:
    folder=Path(root)/'lib/modules'/release
    folder.mkdir(parents=True)
    for fname in ['modules.order','modules.builtin','modules.builtin.modinfo']:
        (folder/fname).touch()
    shutil.copyfile('test1-r8127.ko',folder/'r8127.ko')
    run('/usr/sbin/depmod','-b',root,'-e','-F',smap,release)
    check((folder/'modules.dep').read_text().strip()=='r8127.ko:','dependency mismatch')
    print('depmod -e against stock System.map passed, no external dependencies.')
    b=Path('test1-r8127.ko').read_bytes()
    x=lzma.compress(b,format=lzma.FORMAT_XZ,check=lzma.CHECK_CRC32,preset=6)
    check(lzma.decompress(x)==b,'failed xz roundtrip')
    (folder/'r8127.ko').unlink()
    (folder/'r8127.ko.xz').write_bytes(x)
    run('/usr/sbin/depmod','-b',root,'-e','-F',smap,release)
    check((folder/'modules.dep').read_text().strip()=='r8127.ko.xz:','xz dependency mismatch')
    print('XZ CRC32 round trip and depmod on compressed file passed.')
    for fname,data in [('r8127.ko',b),('r8127.ko.xz',x)]:
        print(fname,len(data),hashlib.sha256(data).hexdigest())
    Path('test1-r8127.ko.xz').write_bytes(x)
