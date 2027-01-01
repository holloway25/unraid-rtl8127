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
    check(row.get('public') is True and row.get('published') is True and
          row.get('version')==version and row.get('sha256')==digest and
          row.get('basefile')==filename(version) and row.get('downloadable') is not False,
          'Unconfirmed or unpublished archive for '+version)
    location(version,row['url'])
    if not discovery or row.get('size') is not None:
        size_bytes(row)
    return row

def size_bytes(row):
    raw=str(row.get('size',''))
    check(re.fullmatch('[0-9]{1,10}',raw) and 0<int(raw)<3*1024**3,'Invalid archive size')
    return int(raw)

def usb_rows(entries):
    for e in entries:
        yield e
        yield from usb_rows(e.get('subitems',[]))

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
        version=entry.get('version','')
        if not OS.fullmatch(version): continue
        check(version not in rows, 'Duplicate release in public list')
        rows[version]=entry.copy()
    latest=channel(NEXT,{})
    v=latest.get('version','')
    if OS.fullmatch(v) and '-' in v and latest.get('isEligible') is True:
        digest=latest['sha256']
        previous=rows.get(v,{})
        check(previous.get('sha256') in (None,digest) and previous.get('public') is not False
              and previous.get('published') is not False,'Updater and feed disagree')
        try:
            r=lookup(v,digest,fetch,discovery=True)
        except (OSError,subprocess.CalledProcessError):
            # Keep the advertised digest for conflict checks, including pinned
            # versions. USB metadata cannot substitute for this confirmation.
            warnings.warn('Unavailable Next checksum lookup for '+v+' (retry on next scan)')
            rows[v]=dict(previous,version=v,sha256=digest,origin='Next',lookup_pending=True)
        else:
            if previous.get('url'):
                check(location(v,previous['url'])==location(v,r['url']),'Updater location differs from feed')
            if previous.get('size') is not None:
                earlier=size_bytes(previous)
                if r.get('size') is not None:
                    check(earlier==size_bytes(r),'Updater archive size differs from feed')
            # A digest lookup missing its official size cannot pass final
            # archive verification. Defer just this version, even if USB lists it.
            rows[v]=dict(r,origin='Next',lookup_pending=r.get('size') is None)
            if r.get('size') is None and previous.get('size') is not None:
                rows[v]['size']=previous['size']
    for item in usb_rows(channel(USB,{'os_list':[]})['os_list']):
        v=item.get('name','').removeprefix('Unraid ')
        if not OS.fullmatch(v): continue
        url=item['url']
        path=location(v,url)
        size=item.get('image_download_size')
        if size is not None:
            check(type(size) is int and 0<size<3*1024**3,'Invalid archive size')
        previous=rows.get(v,{})
        if previous.get('url'):
            check(location(v,previous['url'])==path,'Conflicting USB Creator metadata')
        if previous.get('size') is not None:
            earlier=size_bytes(previous)
            check(size is None or earlier==size,'Conflicting USB Creator archive size')
            size=earlier
        if previous.get('public') is False or previous.get('published') is False:
            continue
        if not previous.get('url') or not previous.get('sha256') or not previous.get('size'):
            rows[v]=dict(previous,version=v,url=url,size=size,origin='USB Creator',
                         downloadable=True,needs_lookup=True)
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
