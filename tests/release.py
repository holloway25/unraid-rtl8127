"""Negative tests on copies of public files. No release signing material needed."""
import base64
import copy
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT/'tools'))
import verify_release as release


class Release(unittest.TestCase):
    def setUp(self):
        self.catalog = json.loads((ROOT/'catalog.json').read_bytes())
        self.manifest = (ROOT/'unraid-rtl8127.plg').read_bytes()
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.work = Path(self.tmp.name)

    def verify(self):
        return release.verify_pair(self.manifest, release.compact(self.catalog), self.work)

    def test_changed_installer(self):
        self.manifest += b'\n'
        with self.assertRaisesRegex(ValueError, 'signed catalog'):
            self.verify()

    def test_wrong_signature(self):
        self.catalog['plugin']['sig'] = self.catalog['records'][0]['sig']
        with self.assertRaisesRegex(ValueError, 'signature'):
            self.verify()

    def test_seed_mismatch(self):
        self.catalog['records'].pop()
        with self.assertRaisesRegex(ValueError, 'seed mismatch'):
            self.verify()

    def test_source_drift(self):
        with patch.object(release, 'manifest_bytes', return_value=b'changed'):
            with self.assertRaisesRegex(ValueError, 'differs from the source'):
                self.verify()

    def test_wrong_metadata_and_module_pin(self):
        record = self.catalog['records'][0]
        target = sorted((ROOT/'targets').glob('*/target.json'))[0]
        pin = json.loads(target.read_text())
        for key in ('sha256', 'build_id', 'image'):
            with self.subTest(key=key), self.assertRaises(ValueError):
                release.verify_module(record, dict(pin, **{key:'0'*len(pin[key])}), 1, self.work)

    def test_modified_module_body(self):
        record = copy.copy(self.catalog['records'][0])
        record['body'] = base64.b64encode(b'{}').decode()
        with self.assertRaisesRegex(ValueError, 'signature'):
            release.verify_signature(record, self.work)


if __name__ == '__main__':
    unittest.main()
