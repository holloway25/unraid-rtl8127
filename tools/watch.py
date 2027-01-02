"""Report new kernel targets independently of the upstream driver review."""
import argparse
import json
import subprocess
import os
import re
from prepare import get
from discover import plan, targets
from releases import available, waiting_reason

UPSTREAM='https://api.github.com/repos/openwrt/rtl8127/releases/latest'

def kernel_report(rows,known):
    todo,waiting=plan(rows,known)
    statuses={v:'Pinned' for target in known for v in target['releases']}
    for row in rows:
        if row.get('version') in waiting: statuses[row['version']]=waiting_reason(row)
    for version,row in todo.items():
        statuses[version]=('Build pending USB archive verification' if row.get('needs_lookup')
                           else 'Build pending verified download')
    for v in sorted({row['version'] for row in rows if row.get('version') in statuses}):
        print(v,'-',statuses[v])
    return bool(todo)

def driver_report(upstream,known):
    driver=upstream['tag_name']
    if not re.fullmatch(r'\d+\.\d+\.\d+',driver): raise ValueError('Unexpected upstream version')
    assets=[a for a in upstream['assets'] if a['name']=='r8127-'+driver+'.tar.bz2']
    expected={'sha256:'+t['source_sha256'] for t in known if t['driver']==driver}
    pinned=len(assets)==1 and assets[0].get('digest') in expected
    print('r8127',driver,'-', 'Pinned' if pinned else 'Review driver version or archive digest')
    return pinned

if __name__=='__main__':
    parser=argparse.ArgumentParser()
    parser.add_argument('--component',choices=['all','kernel','driver'],default='all')
    args=parser.parse_args()
    known=targets()
    if args.component!='driver':
        build=kernel_report(available(),known)
        if os.getenv('GITHUB_OUTPUT'):
            with open(os.environ['GITHUB_OUTPUT'],'a') as f:
                print('build='+str(build).lower(),file=f)
    if args.component!='kernel':
        # Hosted runners share unauthenticated API quotas. Keep the read-only
        # workflow token scoped to the fixed GitHub endpoint via gh.
        upstream=(json.loads(subprocess.check_output(['gh','api','repos/openwrt/rtl8127/releases/latest'],timeout=60))
                  if os.getenv('GITHUB_ACTIONS') and os.getenv('GH_TOKEN') else get(UPSTREAM))
        if not driver_report(upstream,known): raise SystemExit(1)
