"""Verify the checked-in release using only the pinned public key and local pins."""
import base64
import json
from pathlib import Path
import re
import subprocess
import tempfile
import xml.etree.ElementTree as ET

from package import EXPERIMENTAL_REVISION, ROOT, compact, manifest_bytes, module, sha

PUBLIC = ROOT/'tools/release.pub'
FINGERPRINT = 'eaf6fc1ae05fc985a686a37a699a1b8c754499205821289fd72eed6e4f5e1c0b'


def check(ok, message):
    if not ok:
        raise ValueError(message)


def verify_signature(envelope, work):
    check(set(envelope) == {'body', 'sig'}, 'Unexpected signed fields')
    body = base64.b64decode(envelope['body'], validate=True)
    signature = work/'record.sig'
    signature.write_bytes(base64.b64decode(envelope['sig'], validate=True))
    result = subprocess.run(['openssl', 'dgst', '-sha256', '-verify', str(PUBLIC),
                             '-signature', str(signature)], input=body, capture_output=True)
    check(result.returncode == 0, 'Invalid release signature')
    record = json.loads(body)
    check(compact(record) == body, 'Ambiguous signed body')
    return record


def verify_module(envelope, pin, fmt, work):
    record = verify_signature(envelope, work)
    path = work/'r8127.ko.xz'
    path.write_bytes(base64.b64decode(record['xz'], validate=True))
    # The same bounded XZ, raw SHA-256, modinfo and vermagic checks as packaging.
    expected = module(pin, path, fmt)
    check(compact(expected) == compact(record), 'Module metadata or compressed hash mismatch')
    aliases = subprocess.check_output(['modinfo', '-F', 'alias', path], text=True)
    check(re.search('^pci:v000010ECd00008127sv', aliases, re.M), 'Missing RTL8127 PCI alias')


def verify_pair(manifest, catalog, work):
    pub = PUBLIC.read_bytes()
    check(sha(pub) == FINGERPRINT, 'Unexpected release public key')
    check(len(manifest) <= 25165824 and len(catalog) <= 16777216, 'Update size limit exceeded')
    data = json.loads(catalog)
    check(compact(data) == catalog and set(data) == {'plugin', 'records'}, 'Unexpected catalog')
    plugin = verify_signature(data['plugin'], work)
    version = plugin['version']
    check(re.fullmatch(r'\d{4}\.\d{2}\.\d{2}[a-z]?', version), 'Bad release version')
    check(plugin == dict(name='unraid-rtl8127', version=version, sha256=sha(manifest)),
          'Manifest does not match the signed catalog')
    xml = ET.fromstring(manifest)
    files = {}
    for f in xml.findall('FILE'):
        name = f.get('Name')
        if name is None:
            continue
        content = base64.b64decode(f.findtext('INLINE'), validate=True)
        check(name not in files and sha(content) == f.findtext('SHA256'), 'Invalid embedded file')
        files[name] = content
    seed = files['/usr/local/emhttp/plugins/unraid-rtl8127/seed.json']
    # Recreate the full XML, including the inline install/remove scripts, from source.
    check(manifest == manifest_bytes(seed, pub.decode().strip(), version),
          'Published plugin differs from the source or release key')
    payload = json.loads(seed)
    check(len(seed) <= 16777216 and compact(payload) == seed and set(payload) == {'records', 'experimental'},
          'Unexpected seed')
    check(compact(data['records']) == compact(payload['records']), 'Catalog/seed mismatch')
    targets = sorted((ROOT/'targets').glob('*/target.json'))
    check(targets and len(targets) == len(data['records']), 'Incomplete target set')
    trials = json.loads((ROOT/'trial/pins.json').read_text())
    patch = sha((ROOT/'trial/r8127-11.017.02.patch').read_bytes())
    images, releases, patched = set(), set(), set()
    for target, envelope in zip(targets, data['records'], strict=True):
        pin = json.loads(target.read_text())
        name, image = target.parent.name, pin['image']
        check(name in pin['releases'] and image not in images and releases.isdisjoint(pin['releases']),
              'Overlapping or mislabelled target')
        images.add(image)
        releases.update(pin['releases'])
        verify_module(envelope, pin, 1, work)
        if name in trials:
            check(trials[name] != pin['sha256'], 'Experimental matches Standard')
            meta = dict(pin, sha256=trials[name], revision=EXPERIMENTAL_REVISION, patch_sha256=patch,
                        standard_sha256=pin['sha256'], standard_revision=pin['revision'])
            verify_module(payload['experimental'][image], meta, 2, work)
            patched.add(image)
    check(patched == set(payload['experimental']) and len(patched) == len(trials),
          'Unexpected Experimental target set')
    return version, len(images), len(patched)


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        result = verify_pair((ROOT/'unraid-rtl8127.plg').read_bytes(),
                             (ROOT/'catalog.json').read_bytes(), Path(temp))
    print('Verified release %s with %d Standard and %d Experimental records' % result)
