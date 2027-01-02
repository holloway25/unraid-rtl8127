"""Build test-only mixed and Standard-only installers using the combined build's disposable key."""
import argparse
import base64
import json
from pathlib import Path
import subprocess
import sys
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'tools'))
import package

parser = argparse.ArgumentParser()
parser.add_argument('--key', type=Path, required=True)
parser.add_argument('--dist', type=Path, default=ROOT/'dist')
parser.add_argument('--out', type=Path, default=ROOT/'build/variants')
args = parser.parse_args()
pub = subprocess.check_output(['openssl','pkey','-in',args.key,'-pubout']).decode().strip()
if pub == (ROOT/'tools/release.pub').read_text().strip():
    raise SystemExit('A disposable test key is required')
manifest = (args.dist/'unraid-rtl8127.plg').read_bytes()
xml = ET.fromstring(manifest)
version = xml.get('version')
seed, = [base64.b64decode(f.findtext('INLINE'),validate=True) for f in xml.findall('FILE')
         if f.get('Name','').endswith('/seed.json')]
if manifest != package.manifest_bytes(seed,pub,version):
    raise SystemExit('Rebuild the combined test installer with this test key first')
data = json.loads(seed)
omit = json.loads((ROOT/'targets/7.4.1/target.json').read_bytes())['image']
mixed = {image:entry for image,entry in data['experimental'].items() if image != omit}
if not mixed:
    raise SystemExit('Need Experimental coverage on another image to test mixed coverage')
for name, trials in [('mixed',mixed),('standard',{})]:
    dest = args.out/name
    dest.mkdir(parents=True,exist_ok=True)
    if dest.resolve() in (ROOT,args.dist.resolve()):
        raise SystemExit('Use a separate fixture directory')
    records = data['records']
    blob = package.manifest_bytes(package.compact(dict(records=records,experimental=trials)),pub,version)
    meta = package.signed(dict(name='unraid-rtl8127',version=version,sha256=package.sha(blob)),args.key)
    (dest/'unraid-rtl8127.plg').write_bytes(blob)
    (dest/'catalog.json').write_bytes(package.compact(dict(records=records,plugin=meta)))
    print(name,len(records),'Standard',len(trials),'Experimental')
