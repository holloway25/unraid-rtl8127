"""Exercise future releases offline, without any production release numbers as triggers."""
import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
import subprocess

sys.path.insert(0,str(Path(__file__).resolve().parents[1]/'tools'))
from discover import plan,record,targets
from watch import driver_report,kernel_report
from releases import BASE_URL,FEED,NEXT,USB,available,confirm,filename,location,obtain

class Discovery(unittest.TestCase):
    def setUp(self):
        self.version='7.4.98-rc.27'
        self.older='7.4.98-beta.13'
        self.content=b'archive fixture'
        self.digest=hashlib.sha256(self.content).hexdigest()
        self.lookup=BASE_URL+'/sha256/'+self.digest
        self.data={
            FEED:[dict(version=self.version,downloadable=False),dict(version='7.5.0')],
            NEXT:dict(version=self.version,isEligible=True,sha256=self.digest),
            self.lookup:self.entry(self.version),
            USB:dict(os_list=[dict(subitems=[dict(name='Unraid '+self.older,url=self.url(self.older),
                                             image_download_size=len(self.content))])])}

    def url(self,v):
        return BASE_URL+'/dl/next/'+v+'/'+'a'*64+'/'+filename(v)

    def entry(self,v):
        return dict(version=v,public=True,published=True,basefile=filename(v),url=self.url(v),
                    sha256=self.digest,size=len(self.content))

    def rows(self):
        return available(self.data.__getitem__)

    def test_future_and_superseded(self):
        new,waiting=plan(self.rows(),targets())
        self.assertEqual(set(new),{self.version,self.older})
        self.assertFalse(waiting)
        self.assertEqual(new[self.version]['origin'],'Next')
        self.assertTrue(new[self.older]['needs_lookup'])

    def test_beta_from_next_and_repeat_scan(self):
        v='7.4.98-beta.14'
        self.data[FEED]=[dict(version=v,downloadable=False)]
        self.data[NEXT]['version']=v
        self.data[self.lookup]=self.entry(v)
        new,waiting=plan(self.rows(),targets())
        self.assertFalse(waiting)
        self.assertEqual(set(new),{v,self.older})
        self.assertEqual(new[v]['origin'],'Next')
        self.assertEqual(new[self.older]['origin'],'USB Creator')
        self.assertEqual(new[v]['sha256'],self.digest)
        with tempfile.TemporaryDirectory() as root:
            p=Path(root)/filename(v)
            p.write_bytes(self.content)
            self.assertEqual(obtain(new[v],p,self.data.__getitem__),self.digest)
        known=targets()+[dict(releases={v:self.digest})]
        self.assertEqual(set(plan(self.rows(),known)[0]),{self.older})

    def test_usb_digest_and_confirmation(self):
        older=plan(self.rows(),[])[0][self.older]
        with tempfile.TemporaryDirectory() as root:
            p=Path(root)/'archive.zip'
            p.write_bytes(self.content)
            with self.assertRaises(ValueError):
                confirm(older,p,self.data.__getitem__)
            self.data[self.lookup]=self.entry(self.older)
            self.assertEqual(obtain(older,p,self.data.__getitem__),self.digest)
            p.write_bytes(self.content[:-1])
            with self.assertRaises(ValueError):
                confirm(older,p,self.data.__getitem__)

    def test_refuse_unpublished(self):
        self.data[self.lookup]['published']=False
        with self.assertRaises(ValueError): self.rows()

    def test_unavailable_next_still_detects_usb(self):
        def fetch(url):
            if url==NEXT: raise OSError('Unavailable')
            return self.data[url]
        with self.assertWarns(UserWarning):
            todo,waiting=plan(available(fetch),[])
        self.assertEqual(set(todo),{self.older})
        self.assertEqual(waiting,[self.version])

    def test_independent_driver_and_kernel_checks(self):
        self.assertFalse(driver_report(dict(tag_name='99.999.99',assets=[]),targets()))
        self.assertTrue(kernel_report(self.rows(),targets()))

    def test_refuse_conflicting_channels(self):
        self.data[FEED][0]['sha256']='b'*64
        with self.assertRaises(ValueError): self.rows()

    def test_size_limit_precedes_download(self):
        row=self.entry(self.version)
        with tempfile.TemporaryDirectory() as root, patch('releases.subprocess.run') as run:
            for size in [0,-1,'abc',3*1024**3]:
                with self.assertRaises(ValueError): obtain(dict(row,size=size),Path(root)/'x.zip')
            run.assert_not_called()

    def test_failed_download_removed(self):
        def interrupted(args,check):
            Path(args[-1]).write_bytes(b'incomplete')
            raise subprocess.CalledProcessError(18,args)
        with tempfile.TemporaryDirectory() as root, patch('releases.subprocess.run',interrupted):
            with self.assertRaises(subprocess.CalledProcessError):
                obtain(self.entry(self.version),Path(root)/'archive.zip')
            self.assertFalse(list(Path(root).iterdir()))

    def test_refuse_wrong_origin(self):
        for url in ('http://releases.unraid.net','https://example.org'):
            with self.assertRaises(ValueError):
                location(self.version,self.url(self.version).replace(BASE_URL,url))

    def test_pending_and_pinned(self):
        self.data[NEXT]={}
        self.data[USB]={'os_list':[]}
        self.assertEqual(plan(self.rows(),[]),({},[self.version]))
        self.data[FEED]=[self.entry(self.version)]
        known=[dict(releases={self.version:self.digest})]
        self.assertEqual(plan(self.rows(),known),({},[]))
        self.data[FEED][0]['sha256']='f'*64
        with self.assertRaises(ValueError): plan(self.rows(),known)

    def test_alias_preserves_signed_revision(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            meta=targets()[0]
            folder=root/'targets'/next(iter(meta['releases']))
            folder.mkdir(parents=True)
            file=folder/'target.json'
            original=json.dumps(meta)
            file.write_text(original)
            image=meta['image']
            alias={self.version:self.digest}
            change=dict(format=1,changes={image:dict(reuse=image,releases=alias)})
            record(change,root)
            self.assertEqual(file.read_text(),original)
            self.assertEqual(json.loads((folder/'aliases.json').read_text()),alias)
            with self.assertRaises(ValueError): record(change,root)

if __name__=='__main__':
    unittest.main(verbosity=2)
