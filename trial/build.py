"""Build an isolated, unsigned comparison driver from verified local inputs."""
import argparse
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tools'))
from package import EXPERIMENTAL_REVISION
from prepare import hashes,sha
from kernel import check
from releases import OS

parser=argparse.ArgumentParser()
parser.add_argument('release')
parser.add_argument('inputs',type=Path,help='Extracted inputs from prepare.py without --lean')
args=parser.parse_args()
os=args.release
check(OS.fullmatch(os),'Bad release')
pins=ROOT/'targets'/os
source=args.inputs.resolve()
meta=json.loads((pins/'target.json').read_text())
check(meta['driver']=='11.017.02','Recheck the patch against the new vendor source')
patch=ROOT/'trial/r8127-11.017.02.patch'
digest=sha(patch)
check(digest=='0edc7aff7196919068ca99a94692c1243407210a4e103b0e86cd082cc7af3a13','Review changed patch')
dest=ROOT/'build/trial'/os
dest.mkdir(parents=True,exist_ok=True)
with tempfile.TemporaryDirectory() as tmp:
    d=Path(tmp)
    for path in (pins/'inputs8127.sha256',ROOT/'tools/toolchain.sha256',ROOT/'tools/ubuntu.sha256'):
        if path.name=='ubuntu.sha256' and not (source/'ubuntu-build-inputs').exists():
            continue
        shutil.copyfile(path,d/path.name)
        for name in hashes(path):
            (d/name).parent.mkdir(exist_ok=True,parents=True)
            (d/name).symlink_to((source/name).resolve(strict=True))
    (d/'mirror-11.017.02').symlink_to((source/'mirror-11.017.02').resolve(strict=True))
    shutil.copyfile(pins/'target.json',d/'target.json')
    with (dest/'build.log').open('w') as log:
        subprocess.run(['bash',ROOT/'tools/build.sh',d,'--trial'],check=True,stdout=log,stderr=subprocess.STDOUT)
    check(sha(d/'test1-r8127.ko')!=meta['sha256'],'Trial did not change the driver')
    for name in ('test1-r8127.ko','test1-r8127.ko.xz','imports8127.tsv'):
        shutil.copyfile(d/name,dest/name)
    meta.update(sha256=sha(d/'test1-r8127.ko'),revision=EXPERIMENTAL_REVISION,patch_sha256=digest)
    (dest/'target.json').write_text(json.dumps(meta,indent=2)+'\n')
    print(os,meta['sha256'])
