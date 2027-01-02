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
from prepare import acquire,toolchain_urls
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

    def test_secondary_next_outage_preserves_pending_and_independent_usb(self):
        for error in (OSError('offline'),subprocess.CalledProcessError(28,'curl')):
            for feed in ([],[self.entry(self.version)]):
                with self.subTest(error=error,feed=feed):
                    self.data[FEED]=feed
                    def fetch(url):
                        if url==self.lookup: raise error
                        return self.data[url]
                    with self.assertWarnsRegex(UserWarning,'Next checksum lookup'):
                        rows=available(fetch)
                    todo,waiting=plan(rows,[])
                    self.assertEqual(set(todo),{self.older})
                    self.assertEqual(waiting,[self.version])
                    with self.assertRaises(ValueError):
                        plan(rows,[dict(releases={self.version:'0'*64})])
                    self.assertEqual(set(plan(self.rows(),[])[0]),{self.version,self.older})

    def test_usb_cannot_bypass_pending_next_lookup(self):
        self.data[USB]['os_list'].append(dict(name='Unraid '+self.version,url=self.url(self.version),
                                              image_download_size=len(self.content)))
        def fetch(url):
            if url==self.lookup: raise OSError('offline')
            return self.data[url]
        with self.assertWarns(UserWarning):
            todo,waiting=plan(available(fetch),[])
        self.assertEqual(set(todo),{self.older})
        self.assertEqual(waiting,[self.version])
        self.data[FEED][0]['sha256']='b'*64
        with self.assertRaises(ValueError): available(fetch)

    def test_bad_next_digest_is_not_an_outage(self):
        self.data[self.lookup]['sha256']='f'*64
        with self.assertRaises(ValueError): self.rows()
        self.data[NEXT]['sha256']='invalid'
        with self.assertRaises(ValueError): self.rows()

    def test_independent_driver_and_kernel_checks(self):
        self.assertFalse(driver_report(dict(tag_name='99.999.99',assets=[]),targets()))
        self.assertTrue(kernel_report(self.rows(),targets()))

    def test_refuse_conflicting_channels(self):
        self.data[FEED][0]['sha256']='b'*64
        with self.assertRaises(ValueError): self.rows()

    def test_consistent_archive_sizes(self):
        for source,v in [('Updater',self.version),('USB Creator',self.older)]:
            for with_url in (True,False):
                with self.subTest(source=source,with_url=with_url):
                    row=self.entry(v)
                    if not with_url: del row['url']
                    self.data[FEED]=[row]
                    row['size']=str(len(self.content)+1)
                    with self.assertRaisesRegex(ValueError,source): self.rows()
                    row['size']=str(len(self.content))
                    self.assertIn(v,[r['version'] for r in self.rows()])
                    row['size']=None
                    self.assertIn(v,[r['version'] for r in self.rows()])

    def test_missing_size_waits_without_blocking_independent_builds(self):
        other=self.entry('7.4.99-beta.1')
        for size in ('absent',None):
            row=self.entry(self.version)
            if size is None: row['size']=None
            else: del row['size']
            new,waiting=plan([self.entry(self.older),row,other],[])
            self.assertEqual(set(new),{self.older,other['version']})
            self.assertEqual(waiting,[self.version])
            with self.assertRaises(ValueError): plan([dict(row,sha256='invalid')],[])
            with self.assertRaises(ValueError): plan([dict(row,url='http://example.org')],[])
        for size in (0,'0','',False,1.0,'bad',-1,3*1024**3):
            with self.assertRaises(ValueError): plan([dict(row,size=size),other],[])

    def test_missing_channel_sizes_and_final_check(self):
        del self.data[self.lookup]['size']
        new,waiting=plan(self.rows(),[])
        self.assertEqual((set(new),waiting),({self.older},[self.version]))
        with tempfile.TemporaryDirectory() as tmp:
            p=Path(tmp)/'archive'
            p.write_bytes(self.content)
            with self.assertRaises(ValueError): confirm(self.entry(self.version),p,self.data.__getitem__)
        self.data[self.lookup]=self.entry(self.version)
        item=self.data[USB]['os_list'][0]['subitems'][0]
        item['image_download_size']=None
        new,waiting=plan(self.rows(),[])
        self.assertEqual((set(new),waiting),({self.version},[self.older]))
        self.data[FEED].append(self.entry(self.older))
        self.assertEqual(set(plan(self.rows(),[])[0]),{self.older,self.version})
        item['image_download_size']=0
        with self.assertRaises(ValueError): self.rows()

    def test_missing_metadata_is_local_and_reported(self):
        for source,fields in [('feed',('url','sha256')),('USB',('url',)),('Next',('sha256',)),
                              ('lookup',('url','sha256','size','public','published','version','basefile'))]:
            for field in fields:
                for null in (False,True):
                    with self.subTest(source=source,field=field,null=null):
                        self.setUp()
                        extra=self.entry('7.4.99-beta.3')
                        self.data[FEED].append(extra)
                        row={'feed':extra,'USB':self.data[USB]['os_list'][0]['subitems'][0],
                             'Next':self.data[NEXT],'lookup':self.data[self.lookup]}[source]
                        if null: row[field]=None
                        else: del row[field]
                        if source=='Next': del self.data[self.lookup]
                        affected={'feed':extra['version'],'USB':self.older}.get(source,self.version)
                        rows=self.rows()
                        new,waiting=plan(rows,[])
                        self.assertEqual(set(new),{self.version,self.older,extra['version']}-{affected})
                        self.assertEqual(waiting,[affected])
                        with patch('builtins.print') as report:
                            self.assertTrue(kernel_report(rows,[]))
                        reason,=[call.args[-1] for call in report.call_args_list if call.args[0]==affected]
                        self.assertIn(field,reason)
                        if source=='lookup':
                            with tempfile.TemporaryDirectory() as tmp:
                                p=Path(tmp)/'download'
                                p.write_bytes(self.content)
                                with self.assertRaises(ValueError):
                                    confirm(self.entry(self.version),p,self.data.__getitem__)

    def test_unidentified_entries_do_not_block_independent_versions(self):
        self.data[FEED].extend([{},dict(version=None)])
        self.data[NEXT]['version']=None
        self.data[USB]['os_list'].append(dict(name=None,subitems=None))
        with self.assertWarns(UserWarning):
            new,waiting=plan(self.rows(),[])
        self.assertEqual((set(new),waiting),({self.older},[self.version]))
        self.data[NEXT]['version']=self.version
        self.data[USB]['os_list']=None
        with self.assertWarns(UserWarning):
            self.assertEqual(set(plan(self.rows(),[])[0]),{self.version})

    def test_optional_metadata_uses_official_confirmation(self):
        # USB normally omits the checksum and Next normally omits the URL.
        for null in (False,True):
            if null:
                self.data[USB]['os_list'][0]['subitems'][0]['sha256']=None
                self.data[NEXT]['url']=None
            new,waiting=plan(self.rows(),[])
            self.assertFalse(waiting)
            self.assertTrue(new[self.older]['needs_lookup'])
            self.assertEqual(new[self.version]['url'],self.url(self.version))
        self.data[USB]['os_list'][0]['subitems'][0]['sha256']='b'*64
        self.data[self.lookup]=self.entry(self.older)
        with tempfile.TemporaryDirectory() as tmp:
            p=Path(tmp)/'download'
            p.write_bytes(self.content)
            self.data[NEXT]={}
            with self.assertRaisesRegex(ValueError,'checksum mismatch'):
                confirm(plan(self.rows(),[])[0][self.older],p,self.data.__getitem__)

    def test_incomplete_next_cannot_be_bypassed_or_hide_conflicts(self):
        self.data[USB]['os_list'].append(dict(name='Unraid '+self.version,url=self.url(self.version),
                                              image_download_size=len(self.content)))
        for source,field in [(NEXT,'sha256'),(self.lookup,'url'),(self.lookup,'sha256')]:
            with self.subTest(source=source,field=field),patch.dict(self.data[source],{field:None}):
                self.data[FEED]=[self.entry(self.version)]
                rows=self.rows()
                self.assertEqual(plan(rows,[])[1],[self.version])
                with self.assertRaises(ValueError): plan(rows,[dict(releases={self.version:'f'*64})])
                with patch.dict(self.data[USB]['os_list'][-1],sha256='f'*64):
                    with self.assertRaises(ValueError): self.rows()
        self.data[self.lookup]['url']=None
        self.data[self.lookup]['sha256']='b'*64
        with self.assertRaises(ValueError): self.rows()

    def test_missing_fields_do_not_excuse_invalid_metadata(self):
        for row in (self.data[FEED][0],self.data[NEXT],self.data[self.lookup],
                    self.data[USB]['os_list'][0]['subitems'][0]):
            for invalid in ('',False,42,'invalid','https://example.org'):
                for key,other in [('url','sha256'),('sha256','url')]:
                    with self.subTest(key=key,invalid=invalid),patch.dict(row,{key:invalid,other:None}):
                        with self.assertRaises(ValueError): self.rows()
        with self.assertRaises(ValueError): plan([dict(version=self.older,url=None,size=0)],[])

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


class ToolchainDownloads(unittest.TestCase):
    def setUp(self):
        tmp=tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.path=Path(tmp.name)/'toolchain-inputs'/'compiler.txz'
        self.part=self.path.with_name('compiler.txz.part')
        self.urls=toolchain_urls(self.path)
        self.payload=b'pinned compiler fixture'
        self.digest=hashlib.sha256(self.payload).hexdigest()
        self.attempts=[]

    def simulate(self,*responses):
        def download(args,check):
            self.assertTrue(check)
            self.assertEqual(args[-2:],['-o',self.part])
            self.assertFalse(self.part.exists())
            for flag in ('--proto','--proto-redir'):
                self.assertEqual(args[args.index(flag)+1],'=https')
            self.assertEqual(args[args.index('--retry')+1],'0')
            self.attempts.append(args[-3])
            response=responses[len(self.attempts)-1]
            if isinstance(response,int):
                self.part.write_bytes(b'interrupted')
                raise subprocess.CalledProcessError(response,args)
            self.part.write_bytes(response)
        with patch('prepare.subprocess.run',side_effect=download):
            acquire(self.path,self.urls,self.digest)

    def test_primary_success_and_verified_cache(self):
        self.simulate(self.payload)
        self.simulate()
        self.assertEqual(self.attempts,list(self.urls[:1]))
        self.path.write_bytes(b'untrusted')
        with self.assertRaisesRegex(ValueError,'Untrusted local input'):
            self.simulate()

    def test_timeout_and_reset_use_independent_mirrors(self):
        self.assertEqual(len(self.urls),3)
        self.assertTrue(all(u.startswith('https://') and u.endswith('/d/compiler.txz') for u in self.urls))
        self.simulate(28,56,self.payload)
        self.assertEqual(self.attempts,list(self.urls))
        self.assertEqual(self.path.read_bytes(),self.payload)
        self.assertFalse(self.part.exists())

    def test_wrong_digest_stops_even_on_fallback(self):
        with self.assertRaisesRegex(ValueError,'Checksum mismatch'):
            self.simulate(22,b'changed compiler',self.payload)
        self.assertEqual(self.attempts,list(self.urls[:2]))
        self.assertFalse(self.path.exists() or self.part.exists())

    def test_all_transfers_fail(self):
        with self.assertRaises(subprocess.CalledProcessError):
            self.simulate(28,35,7)
        self.assertEqual(self.attempts,list(self.urls))
        self.assertFalse(self.path.exists() or self.part.exists())

    def test_local_write_error_does_not_try_more_mirrors(self):
        with self.assertRaises(subprocess.CalledProcessError):
            self.simulate(23)
        self.assertEqual(self.attempts,list(self.urls[:1]))
        self.assertFalse(self.path.exists() or self.part.exists())

if __name__=='__main__':
    unittest.main(verbosity=2)
