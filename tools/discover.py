"""Find untracked Unraid 7.4 images and build unsigned, reproducible candidate records."""
import argparse
import base64
import json
import lzma
import re
import shutil
import subprocess
import tempfile
import zipfile
from pathlib import Path

from kernel import check, identify
from package import b64, compact
from prepare import MIRROR, ROOT, acquire, curl, extract, hashes, sha, toolchain_urls
from releases import OS, SHA, available, location, obtain, size_bytes

TOOLS = ROOT/'tools'
BASE = json.loads((ROOT/'targets/7.4.1/target.json').read_text())
SIGNER = '647F28654894E3BD457199BE38DBBDC86092693E'
PUBLIC_KEY_SHA = '61b758f0d4a386fc83565b92cfd6c05879573df0e96d44b71a5a3e19e1a8581a'

def targets():
    known=[]
    seen=set()
    images=set()
    for p in sorted((ROOT/'targets').glob('*/target.json')):
        meta=json.loads(p.read_text())
        aliases=p.with_name('aliases.json')
        if aliases.exists():
            extra=json.loads(aliases.read_text())
            check(not meta['releases'].keys() & extra.keys(),'Duplicate alias')
            meta['releases'].update(extra)
        check(p.parent.name in meta['releases'] and meta['image'] not in images and
              not seen.intersection(meta['releases']),'Conflicting target '+p.parent.name)
        check(all(OS.fullmatch(v) and SHA.fullmatch(h) for v,h in meta['releases'].items()),'Invalid pinned release')
        seen.update(meta['releases'])
        images.add(meta['image'])
        known.append(meta)
    return known

def plan(rows, known):
    pinned = {v:h for t in known for v,h in t['releases'].items()}
    new, waiting, seen = {}, [], {}
    for row in rows:
        v = row.get('version','')
        if not OS.fullmatch(v):
            continue
        digest = row.get('sha256')
        check(v not in seen or seen[v]==digest, 'Conflicting feed entries for '+v)
        seen[v] = digest
        if v in pinned:
            check(not digest or digest==pinned[v], 'Previously verified archive changed: '+v)
            continue
        if (row.get('lookup_pending') or not row.get('url') or (not digest and not row.get('needs_lookup')) or
            any(row.get(k) is False for k in ('downloadable','public','published'))):
            waiting.append(v)
            continue
        location(v,row['url'])
        check((not digest and row.get('needs_lookup')) or
              (isinstance(digest,str) and SHA.fullmatch(digest)),'Invalid release digest')
        if row.get('size') is None:
            waiting.append(v)
            continue
        size_bytes(row)
        new[v] = row
    check(seen,'No 7.4 feed rows')
    return new, sorted(set(waiting))

def verify_source(archive,signature):
    key = TOOLS/'linux-stable.gpg'
    check(sha(key)==PUBLIC_KEY_SHA,'Unexpected Linux signer keyring')
    with subprocess.Popen(['xz','-dc',archive],stdout=subprocess.PIPE) as xz:
        result = subprocess.run(['gpgv','--keyring',key,'--status-fd','1',signature,'-'],
                                stdin=xz.stdout,capture_output=True,text=True)
        xz.stdout.close()
        check(xz.wait()==0 and result.returncode==0 and
              '[GNUPG:] VALIDSIG '+SIGNER+' ' in result.stdout,'Linux source signature failed')

def layout(folder,release):
    expected = hashes(TOOLS/'unraid-layout.sha256')
    found = {str(p.relative_to(folder)) for p in folder.rglob('*') if not p.is_dir()}
    check(found == set(expected)|{'config','System.map','COPYING'}, 'Unraid source layout changed')
    check(not any(p.is_symlink() for p in folder.rglob('*')), 'Unexpected source link')
    for name,digest in expected.items():
        allowed={digest}
        if name=='drivers/md/unraid.c':
            # Reviewed three-disk parity-buffer change. No NIC interfaces changed.
            allowed.add('e2cd9910396e1adc093fe8a893214670ff8f1a002c0028b68a09ad171ec5677a')
        check(sha(folder/name) in allowed,'Review changed Unraid input '+name)
    config = (folder/'config').read_text().splitlines()
    required = {'CONFIG_CC_VERSION_TEXT="gcc (GCC) 16.2.0"','CONFIG_LD_VERSION=24700',
                'CONFIG_LOCALVERSION="-Unraid"','CONFIG_X86_64=y','# CONFIG_MODVERSIONS is not set',
                '# CONFIG_MODULE_SIG is not set','CONFIG_MODULE_COMPRESS_XZ=y',
                '# Linux/x86 '+release.removesuffix('-Unraid')+' Kernel Configuration'}
    check(required.issubset(config) and 'CONFIG_RUST=y' not in config, 'Kernel build requirements changed')

def inputs(d,version,cache):
    def load(name,url,digest=None):
        path = d/name
        path.parent.mkdir(parents=True,exist_ok=True)
        if cache:
            check((cache/name).is_file(),'Missing offline input '+name)
            path.symlink_to((cache/name).resolve())
        if digest:
            acquire(path,url,digest)
        elif not cache:
            subprocess.run(curl(url)+['--max-filesize','314572800','-o',path],check=True)
        return path

    kernel = 'linux-'+version+'.tar.'
    url = 'https://cdn.kernel.org/pub/linux/kernel/v6.x/'+kernel
    source = load(kernel+'xz',url+'xz')
    sig = load(kernel+'sign',url+'sign')
    verify_source(source,sig)
    driver = BASE['driver']
    vendor = 'r8127-'+driver+'.tar.bz2'
    load(vendor,MIRROR+'/releases/download/'+driver+'/'+vendor,BASE['source_sha256'])
    mirror = d/('mirror-'+driver)
    if cache:
        mirror.symlink_to((cache/mirror.name).resolve())
    else:
        subprocess.run(['git','clone','--depth','1','--branch',driver,MIRROR+'.git',mirror],check=True)
    shutil.copyfile(TOOLS/'toolchain.sha256',d/'toolchain.sha256')
    for name,h in hashes(TOOLS/'toolchain.sha256').items():
        load(name,toolchain_urls(name),h)
    if cache and (cache/'ubuntu-build-inputs').exists():
        (d/'ubuntu-build-inputs').symlink_to((cache/'ubuntu-build-inputs').resolve())
        shutil.copyfile(TOOLS/'ubuntu.sha256',d/'ubuntu.sha256')

def input_names(release):
    linux = release.removesuffix('-Unraid')
    rel = 'release-source/src/linux-'+release
    return ['linux-'+linux+'.tar.xz','r8127-'+BASE['driver']+'.tar.bz2',
             'unraid-'+linux+'-context-audit.patch',rel+'/config',rel+'/System.map',
             rel+'/drivers/md/md_unraid.c',rel+'/drivers/md/md_unraid.h',rel+'/drivers/md/unraid.c',
             'bzimage','r8169.ko']

def compile_target(d,release,meta,cache):
    inputs(d,release.removesuffix('-Unraid'),cache)
    pins = {name:sha(d/name) for name in input_names(release)}
    (d/'inputs8127.sha256').write_text(''.join(h+'  '+n+'\n' for n,h in pins.items()))
    (d/'target.json').write_bytes(compact(meta))
    with (d/'build.log').open('w') as log:
        rc=subprocess.run(['bash',TOOLS/'build.sh',d],stdout=log,stderr=subprocess.STDOUT).returncode
    if rc:
        print((d/'build.log').read_text()[-2500:])
        raise ValueError('Kbuild or static validation failed')
    ko=d/'test1-r8127.ko'
    check(sha(ko)==sha(d/'test2-r8127.ko'),'Builds differ')
    check(subprocess.check_output(['modinfo','-F','version',ko],text=True).strip()==BASE['driver']+'-NAPI-DASH',
          'Driver changed')
    meta['sha256']=sha(ko)
    xz=d/'test1-r8127.ko.xz'
    print('Verified',release,meta['sha256'],flush=True)
    return dict(target=meta,inputs=pins,xz=b64(xz.read_bytes()),xz_sha256=sha(xz))

def build(rows,known,cache_by_version=None,evidence=None):
    todo,waiting = plan(rows,known)
    by_image={m['image']:m for m in known}
    changes={}
    for v in waiting: print(v,'waiting for a public archive, size and checksum')
    for v,row in sorted(todo.items()):
        cache=cache_by_version[v] if cache_by_version is not None else None
        print('Inspecting',v,flush=True)
        with tempfile.TemporaryDirectory(prefix='unraid-kernel-') as tmp:
            d=Path(tmp)
            archive='unRAIDServer-'+v+'-x86_64.zip'
            if cache:
                check((cache/archive).is_file(),'Missing archived release')
                (d/archive).symlink_to((cache/archive).resolve())
            digest=obtain(row,d/archive)
            with zipfile.ZipFile(d/archive) as z:
                check(z.namelist().count('bzimage')==1 and z.getinfo('bzimage').file_size<64<<20,
                      'Invalid kernel image entry')
                z.extract('bzimage',d)
            image=sha(d/'bzimage')
            release,bid=identify(d/'bzimage')
            extract(d,archive,release)
            check(sha(d/'bzimage')==image,'Boot image changed during inspection')
            layout(d/'release-source/src'/('linux-'+release),release)
            magic=subprocess.check_output(['modinfo','-F','vermagic',d/'r8169.ko'],text=True).strip()
            check(magic==release+' SMP preempt mod_unload','Stock module mismatch')
            if image in by_image:
                prior=by_image[image]
                check((prior['kernel'],prior['build_id'],prior['vermagic'])==(release,bid,magic),
                      'Inconsistent metadata for existing kernel')
                change=changes.setdefault(image,dict(reuse=image,releases={}))
                change.setdefault('releases',{})[v]=digest
                print('Reusing verified module for',release)
                continue
            meta=dict(kernel=release,build_id=bid,arch='x86_64',image=image,driver=BASE['driver'],
                      source_sha256=BASE['source_sha256'],revision=1,vermagic=magic,releases={v:digest})
            try:
                changes[image]=compile_target(d,release,meta,cache)
            finally:
                if evidence:
                    folder=evidence/v
                    folder.mkdir(parents=True,exist_ok=True)
                    for name in ['build.log','imports8127.tsv','inputs8127.sha256','kernel.notes','bzimage']:
                        if (d/name).is_file(): shutil.copyfile(d/name,folder/name)
            by_image[image]=meta
    return {'format':1,'changes':changes}

def record(result,root=ROOT):
    """Stage this local build's pins and modules. Never sign or publish here."""
    def pretty(obj):
        return (json.dumps(obj,indent=2,sort_keys=True)+'\n').encode()
    check(result['format']==1,'Unsupported build record')
    existing={}
    seen=set()
    for file in (root/'targets').glob('*/target.json'):
        m=json.loads(file.read_bytes())
        existing[m['image']]=file.parent
        seen.update(m['releases'])
        if file.with_name('aliases.json').exists():
            seen.update(json.loads(file.with_name('aliases.json').read_bytes()))
    files={}
    for image,item in result['changes'].items():
        check(SHA.fullmatch(image),'Invalid image')
        meta=item.get('target',{})
        extra=item.get('releases',{})
        versions={**meta.get('releases',{}),**extra}
        check(versions and not seen.intersection(versions),'Duplicate release')
        for v,digest in versions.items():
            check(OS.fullmatch(v) and SHA.fullmatch(digest),'Bad release metadata')
        seen.update(versions)
        if image in existing:
            # Aliases must not change the already signed record at the same revision.
            check(item.get('reuse')==image and not meta,'Conflicting module')
            folder=existing[image]
        else:
            check(set(meta)==set(BASE) and meta['image']==image and meta['revision']==1
                  and all(meta[k]==BASE[k] for k in ('arch','driver','source_sha256'))
                  and re.fullmatch('[a-f0-9]{40}',meta['build_id'])
                  and re.fullmatch(r'6\.18\.\d{1,4}-Unraid',meta['kernel'])
                  and meta['vermagic']==meta['kernel']+' SMP preempt mod_unload','Bad target')
            version,=meta['releases']
            folder=root/'targets'/version
            check(not folder.exists(),'Existing target')
            pins=item['inputs']
            names=input_names(meta['kernel'])
            check(set(pins)==set(names) and all(SHA.fullmatch(h) for h in pins.values())
                  and pins['bzimage']==image and pins[names[1]]==BASE['source_sha256']
                  and pins[names[2]]==sha(TOOLS/'unraid-context.patch'),'Invalid inputs')
            xz=base64.b64decode(item['xz'],validate=True)
            decoder=lzma.LZMADecompressor(format=lzma.FORMAT_XZ,memlimit=128<<20)
            ko=decoder.decompress(xz,max_length=8<<20)
            from package import sha as digest_bytes
            check(decoder.eof and not decoder.unused_data and digest_bytes(xz)==item['xz_sha256']
                  and digest_bytes(ko)==meta['sha256'],'Module digest mismatch')
            files[root/'dist'/(version+'.ko')]=ko
            files[root/'dist'/(version+'.ko.xz')]=xz
            files[folder/'inputs8127.sha256']=''.join(pins[n]+'  '+n+'\n' for n in names).encode()
            files[folder/'target.json']=pretty(meta)
        if extra:
            aliases=folder/'aliases.json'
            previous=json.loads(aliases.read_bytes()) if aliases.exists() else {}
            files[aliases]=pretty({**previous,**extra})
    for path,data in files.items():
        path.parent.mkdir(parents=True,exist_ok=True)
        tmp=path.with_suffix(path.suffix+'.part')
        tmp.write_bytes(data)
        tmp.replace(path)

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--out',type=Path,default=Path('candidate.json'))
    parser.add_argument('--stage',action='store_true',help='Add verified local builds to targets and dist')
    args=parser.parse_args()
    result=build(available(),targets(),evidence=Path('build'))
    args.out.write_bytes(compact(result))
    if args.stage: record(result)
    print('Distinct images to add or extend:',len(result['changes']))
