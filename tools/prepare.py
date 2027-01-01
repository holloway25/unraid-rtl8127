"""Prepare a pinned Unraid 7.4 target and run the offline build."""
import argparse, hashlib, json, lzma, shutil, subprocess, tempfile, zipfile
from pathlib import Path
from urllib.parse import urlsplit

ROOT=Path(__file__).resolve().parents[1]
FEED='https://releases.unraid.net/json?includePublic=1'
MIRROR='https://github.com/openwrt/rtl8127'
TOOLCHAIN_MIRRORS=(
    'https://mirrors.kernel.org/slackware/slackware64-current/slackware64/d/',
    'https://slackware.osuosl.org/slackware64-current/slackware64/d/',
    'https://slackware.uk/slackware/slackware64-current/slackware64/d/',
)

def toolchain_urls(name):
    return tuple(base+Path(name).name for base in TOOLCHAIN_MIRRORS)

def curl(url,retries=2):
    return ['curl','-q','-fsSL','--proto','=https','--proto-redir','=https','--retry',str(retries),'--connect-timeout','15','--max-time','900',url]
def get(url):
    return json.loads(subprocess.check_output(curl(url)+['--max-time','60','--max-filesize','16777216']))
def sha(path):
    with path.open('rb') as f: return hashlib.file_digest(f,'sha256').hexdigest()
def acquire(path,url,expected):
    path.parent.mkdir(parents=True,exist_ok=True)
    if path.exists():
        if sha(path)!=expected: raise ValueError('Untrusted local input '+path.name)
        return
    urls=url if isinstance(url,tuple) else (url,)
    if not urls: raise ValueError('No sources for '+path.name)
    tmp=path.with_name(path.name+'.part')
    try:
        for i,source in enumerate(urls):
            # For toolchain packages spend the three attempts on separate mirrors.
            try:
                subprocess.run(curl(source,retries=0 if len(urls)>1 else 2)+['-o',tmp],check=True)
            except subprocess.CalledProcessError as error:
                if i+1==len(urls) or error.returncode not in (5,6,7,16,18,22,28,35,52,55,56,92):
                    raise
                tmp.unlink(missing_ok=True)
                print(f'{path.name}: {urlsplit(source).hostname} unavailable, trying {urlsplit(urls[i+1]).hostname}',flush=True)
                continue
            # A completed response must match its pin. Never retry a bad digest.
            if sha(tmp)!=expected: raise ValueError('Checksum mismatch '+path.name)
            tmp.replace(path)
            return
    finally:
        tmp.unlink(missing_ok=True)

def hashes(p):
    return {s.split()[1]:s.split()[0] for s in p.read_text().splitlines() if s.strip()}
def extract(dest,archive,release):
    with zipfile.ZipFile(dest/archive) as z:
        for name in ('bzimage','bzmodules','bzroot'):
            entry=z.getinfo(name)
            if z.namelist().count(name)!=1 or entry.file_size>1500*1024*1024:
                raise ValueError('Invalid OS archive layout')
            with z.open(name) as source,(dest/name).open('wb') as out: shutil.copyfileobj(source,out)
    target='src/linux-'+release
    linux=release.removesuffix('-Unraid')
    subprocess.run(['unsquashfs','-processors','4','-no-progress','-force','-d',dest/'release-source',dest/'bzmodules',target],check=True)
    root=(dest/'bzroot').read_bytes()
    offsets=[i for i in range(0,len(root),512) if root[i:i+4]==bytes.fromhex('28b52ffd')]
    if len(offsets)!=1: raise ValueError('Unexpected bzroot layout')
    with (dest/'bzroot').open('rb') as f:
        f.seek(offsets[0])
        with subprocess.Popen(['zstd','-dc'],stdin=f,stdout=subprocess.PIPE) as z:
            data=subprocess.check_output(['cpio','--quiet','-i','--to-stdout','*r8169.ko.xz'],stdin=z.stdout)
            if z.wait(): raise ValueError('Cannot read stock module')
    (dest/'r8169.ko').write_bytes(lzma.decompress(data))
    shutil.copyfile(ROOT/'tools/unraid-context.patch',dest/f'unraid-{linux}-context-audit.patch')

def main(os,cache,dest):
    td=ROOT/'targets'/os
    if td not in (ROOT/'targets').glob('*'): raise ValueError('Unknown target')
    meta=json.loads((td/'target.json').read_text())
    dest.mkdir(parents=True,exist_ok=True)
    h=hashes(td/'inputs8127.sha256')
    linux=meta['kernel'].removesuffix('-Unraid')
    from releases import lookup, OS
    if not OS.fullmatch(os) or not td.is_dir() or td.is_symlink(): raise ValueError('Invalid target')
    url=lookup(os,meta['releases'][os])['url'] if not cache else None
    archive='unRAIDServer-'+os+'-x86_64.zip'
    if not cache and (not url or urlsplit(url).hostname!='releases.unraid.net'): raise ValueError('Release unavailable or changed')
    def input_file(rel,url,expected):
        path=dest/rel
        if cache and not path.exists():
            source=cache/rel
            if not source.is_file(): raise ValueError('Missing cached file '+rel)
            path.parent.mkdir(parents=True,exist_ok=True)
            path.symlink_to(source.resolve())
        acquire(path,url,expected)
    input_file(archive,url,meta['releases'][os])
    src=f'linux-{linux}.tar.xz'
    vendor=f"r8127-{meta['driver']}.tar.bz2"
    input_file(src,'https://cdn.kernel.org/pub/linux/kernel/v6.x/'+src,h[src])
    input_file(vendor,MIRROR+'/releases/download/'+meta['driver']+'/'+vendor,h[vendor])
    for name,digest in hashes(ROOT/'tools/toolchain.sha256').items():
        input_file(name,toolchain_urls(name),digest)
    if cache and (cache/'ubuntu-build-inputs').exists():
        packages=(cache/'ubuntu-build-inputs').resolve()
        if not (dest/'ubuntu-build-inputs').exists(): (dest/'ubuntu-build-inputs').symlink_to(packages)
        shutil.copyfile(ROOT/'tools/ubuntu.sha256',dest/'ubuntu.sha256')
    mirror=dest/('mirror-'+meta['driver'])
    if not mirror.exists():
        if cache: mirror.symlink_to((cache/mirror.name).resolve())
        else: subprocess.run(['git','clone','--depth','1','--branch',meta['driver'],MIRROR+'.git',mirror],check=True)
    from kernel import identify
    extract(dest,archive,meta["kernel"])
    if identify(dest/'bzimage')!=(meta['kernel'],meta['build_id']) or sha(dest/'bzimage')!=meta['image']:
        raise ValueError('Target does not match the shipped boot image')
    for p in [td/'inputs8127.sha256',td/'target.json',ROOT/'tools/toolchain.sha256']: shutil.copyfile(p,dest/p.name)
    with (dest/'build.log').open('w') as log:
        subprocess.run(['bash',ROOT/'tools/build.sh',dest],stdout=log,stderr=subprocess.STDOUT,check=True)
    if sha(dest/'test1-r8127.ko')!=meta['sha256']: raise ValueError('Output changed. Review build before approving')
    (ROOT/'dist').mkdir(exist_ok=True)
    for ext in ('.ko','.ko.xz'): shutil.copyfile(dest/('test1-r8127'+ext),ROOT/'dist'/(os+ext))
    print(os,meta['kernel'],meta['sha256'])
if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('version')
    parser.add_argument('--cache',type=Path)
    parser.add_argument('--lean',action='store_true',help='Keep only evidence and boot test inputs')
    parser.add_argument('--with-trials',action='store_true',help='Also reproduce a pinned Experimental build when available')
    args=parser.parse_args()
    def prepare(dest):
        main(args.version,args.cache,dest)
        if args.with_trials and args.version in json.loads((ROOT/'trial/pins.json').read_text()):
            subprocess.run(['python3',ROOT/'trial/build.py',args.version,dest],check=True)
            if args.version=='7.4.1':
                subprocess.run(['python3',ROOT/'trial/faults.py',dest/'r8127-11.017.02.tar.bz2'],check=True)
    out=ROOT/'build'/args.version
    if not args.lean:
        prepare(out)
    else:
        with tempfile.TemporaryDirectory() as tmp:
            d=Path(tmp)
            try:
                prepare(d)
            finally:
                if (d/'build.log').exists():
                    out.mkdir(parents=True,exist_ok=True)
                    for name in ('build.log','imports8127.tsv','bzimage','kernel.notes'):
                        if (d/name).exists():
                            shutil.copyfile(d/name,out/name)
