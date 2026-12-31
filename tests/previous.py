"""Make a two-image test fixture when an older plugin with the same test key is unavailable."""
import argparse
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

root=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser()
parser.add_argument('--key',required=True,type=Path)
args=parser.parse_args()
key=args.key.resolve()
if key.is_relative_to(root) or not key.is_file():
    raise SystemExit('Supply the same external test key used for the local build')
dest=root/'build/previous/unraid-rtl8127.plg'
dest.parent.mkdir(parents=True,exist_ok=True)
with tempfile.TemporaryDirectory() as temp:
    d=Path(temp)
    (d/'tools').mkdir()
    (d/'dist').mkdir()
    shutil.copyfile(root/'tools/package.py',d/'tools/package.py')
    shutil.copytree(root/'src',d/'src')
    for os in ['7.4.0','7.4.1']:
        shutil.copytree(root/'targets'/os,d/'targets'/os)
        name=os+'.ko.xz'
        shutil.copyfile(root/'dist'/name,d/'dist'/name)
    subprocess.run([sys.executable,d/'tools/package.py','--key',key,'--version','2026.12.01'],check=True)
    with dest.open('xb') as out:
        out.write((d/'dist'/dest.name).read_bytes())
print('Created local test fixture',dest)
