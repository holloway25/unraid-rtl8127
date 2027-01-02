"""Resolve public 7.4 releases through the Unraid OS updater and USB Creator."""
import re
import subprocess
import warnings
from urllib.parse import urlsplit
from prepare import FEED, curl, get, sha
from kernel import check

BASE_URL = 'https://releases.unraid.net'
NEXT = BASE_URL+'/os?branch=next'
USB = BASE_URL+'/usb-creator'
OS = re.compile(r'7\.4\.\d{1,4}(?:-(?:rc|beta)\.?\d{1,4})?')
SHA = re.compile('[0-9a-f]{64}')

def filename(version):
    check(OS.fullmatch(version), 'Invalid release name')
    return f'unRAIDServer-{version}-x86_64.zip'

def location(version,url):
    check(isinstance(url,str) and not re.search(r'[\x00-\x20\x7f]',url),'Invalid download location for '+version)
    parsed=urlsplit(url)
    channel='next' if '-' in version else 'stable'
    parts=parsed.path.split('/')
    check(parsed.scheme=='https' and parsed.netloc=='releases.unraid.net' and not parsed.fragment and
          len(parts)==6 and parts[:4]==['','dl',channel,version] and SHA.fullmatch(parts[4])
          and parts[5]==filename(version),'Unexpected download location for '+version)
    # The hex component of the URL is an identifier, not the ZIP checksum.
    return parsed.path

def lookup(version,digest,fetch=get,*,discovery=False):
    check(isinstance(digest,str) and SHA.fullmatch(digest),'Missing release digest')
    row=fetch(BASE_URL+'/sha256/'+digest)
    expected=dict(public=True,published=True,version=version,sha256=digest,basefile=filename(version))
    missing=[k for k in (*expected,'url','size') if row.get(k) is None]
    for k,value in expected.items():
        if row.get(k) is not None:
            check(type(row[k]) is type(value) and row[k]==value,'Unconfirmed or unpublished archive for '+version)
    check(row.get('downloadable') is not False,'Unpublished archive for '+version)
    validate_metadata(version,row)
    if missing:
        check(discovery,'Incomplete archive confirmation for '+version)
        return dict(row,lookup_pending='checksum lookup missing '+', '.join(missing))
    return row

def size_bytes(row):
    raw=str(row.get('size',''))
    check(re.fullmatch('[0-9]{1,10}',raw) and 0<int(raw)<3*1024**3,'Invalid archive size')
    return int(raw)

def validate_metadata(version,row):
    # Validate supplied fields even if another field is missing or the release is pinned.
    if row.get('url') is not None:
        location(version,row['url'])
    if row.get('sha256') is not None:
        check(isinstance(row['sha256'],str) and SHA.fullmatch(row['sha256']),'Invalid release digest')
    if row.get('size') is not None:
        size_bytes(row)

def merge_archive(version,previous,row,source):
    validate_metadata(version,row)
    if previous.get('url') is not None and row.get('url') is not None:
        check(location(version,previous['url'])==location(version,row['url']),source+' location differs from feed')
    if previous.get('size') is not None and row.get('size') is not None:
        check(size_bytes(previous)==size_bytes(row),source+' archive size differs from feed')
    if previous.get('sha256') is not None and row.get('sha256') is not None:
        check(previous['sha256']==row['sha256'],source+' and feed disagree')
    result=previous.copy()
    for k in ('url','sha256','size'):
        if row.get(k) is not None: result[k]=row[k]
    return result

def waiting_reason(row):
    if row.get('lookup_pending'):
        return 'Waiting for Next confirmation - '+str(row['lookup_pending'])
    missing=[k for k in ('url','size','sha256') if row.get(k) is None and
             not (k=='sha256' and row.get('needs_lookup'))]
    if missing: return 'Waiting for missing '+', '.join(missing)
    if any(row.get(k) is False for k in ('downloadable','public','published')):
        return 'Waiting for public archive'
    return ''

def usb_rows(entries):
    for e in entries:
        yield e
        if e.get('subitems') is not None: yield from usb_rows(e['subitems'])

def available(fetch=get):
    def channel(url,default):
        try:
            return fetch(url)
        except (OSError,subprocess.CalledProcessError):
            # Only tolerate transport failures. Conflicting metadata still stops the build.
            warnings.warn('Unavailable release channel '+url+' (retry on next scan)')
            return default
    rows={}
    for entry in channel(FEED,[]):
        if entry.get('version') is None:
            warnings.warn('Skipping public entry missing version')
            continue
        version=entry['version']
        if not OS.fullmatch(version): continue
        check(version not in rows, 'Duplicate release in public list')
        validate_metadata(version,entry)
        rows[version]=entry.copy()
    latest=channel(NEXT,{})
    v=latest.get('version')
    if v is None:
        if latest: warnings.warn('Skipping Next entry missing version')
        v=''
    if OS.fullmatch(v) and '-' in v and latest.get('isEligible') is True:
        digest=latest.get('sha256')
        previous=merge_archive(v,rows.get(v,{}),latest,'Updater')
        check(previous.get('public') is not False and previous.get('published') is not False,
              'Updater and feed disagree')
        if digest is None:
            r=dict(lookup_pending='updater missing sha256')
        else:
            try:
                r=lookup(v,digest,fetch,discovery=True)
            except (OSError,subprocess.CalledProcessError):
                warnings.warn('Unavailable Next checksum lookup for '+v+' (retry on next scan)')
                r=dict(lookup_pending='checksum lookup unavailable')
        # Keep supplied archive fields for conflict checks. Another channel
        # cannot complete an outstanding Next confirmation.
        merged=merge_archive(v,previous,r,'Updater')
        if r.get('lookup_pending'):
            rows[v]=dict(merged,version=v,origin='Next',lookup_pending=r['lookup_pending'])
        else:
            rows[v]=dict(r,origin='Next')
    entries=channel(USB,{'os_list':[]}).get('os_list')
    if entries is None:
        warnings.warn('USB Creator missing os_list')
        entries=[]
    for item in usb_rows(entries):
        if item.get('name') is None:
            if not item.get('subitems'): warnings.warn('Skipping USB Creator entry missing name')
            continue
        v=item['name'].removeprefix('Unraid ')
        if not OS.fullmatch(v): continue
        size=item.get('image_download_size')
        if size is not None:
            check(type(size) is int and 0<size<3*1024**3,'Invalid archive size')
        previous=rows.get(v,{})
        archive=dict(url=item.get('url'),size=size,sha256=item.get('sha256'))
        merged=merge_archive(v,previous,archive,'USB Creator')
        if previous.get('public') is False or previous.get('published') is False:
            continue
        if any(previous.get(k) is None for k in ('url','sha256','size')):
            # USB Creator normally omits sha256. Only its actual download
            # link permits the post-download checksum lookup path.
            if archive['url'] is not None:
                merged.update(origin='USB Creator',downloadable=True,needs_lookup=True)
            rows[v]=dict(merged,version=v)
    check(rows,'No 7.4 releases returned')
    return list(rows.values())

def confirm(row,path,fetch=get):
    v=row['version']
    check(path.stat().st_size==size_bytes(row),'Incomplete download for '+v)
    actual=sha(path)
    check(row.get('sha256') in (None,actual),'Archive checksum mismatch for '+v)
    official=lookup(v,actual,fetch)
    check(location(v,row['url'])==location(v,official['url']) and
          int(official['size'])==path.stat().st_size,'Archive does not match published download')
    return actual

def obtain(row,path,fetch=get):
    location(row['version'],row['url'])
    limit=size_bytes(row)
    if not path.exists():
        tmp=path.with_suffix('.zip.part')
        try:
            subprocess.run(curl(row['url'])+['--max-filesize',str(limit),'-o',tmp],check=True)
            digest=confirm(row,tmp,fetch)
            tmp.replace(path)
            return digest
        finally:
            tmp.unlink(missing_ok=True)
    return confirm(row,path,fetch)
