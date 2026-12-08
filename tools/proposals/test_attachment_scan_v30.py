import contextlib
import hashlib
import io
import json
import tempfile
import unittest
import urllib.error
from pathlib import Path
from unittest.mock import patch

import attachment_scan_v30 as scan
from attachment_download_v30 import download, DownloadError
from attachment_scan_v29 import allowed_url
try:
    import pymupdf as fitz
except ImportError:
    import fitz

TEXT = 'PROPOSTA COMERCIAL EXPORTCONTROL - Licenciamento - Empresa Exemplo - R$ 1.234,56 - 30 dias - condições e escopo do serviço.'

def pdf(text=TEXT, meta='A', page_order=False):
    with fitz.open() as d:
        page = d.new_page()
        page.insert_textbox(fitz.Rect(40,40,550,700), text, fontsize=12)
        p = d.new_page()
        p.insert_textbox(fitz.Rect(40,40,550,700), 'Página de condições comerciais. Pagamento conforme contrato. Data e número da proposta preservados.', fontsize=12)
        if page_order:
            d.select([1,0])
        d.set_metadata({'title':meta, 'producer':meta})
        return d.tobytes(garbage=4, deflate=True)

class FakeApi:
    def __init__(self, files, stages=None, change=False, fail=False):
        self.files = files
        self.ds = stages or [{'id':'10','name':'Empresa sem nome coincidente','stage':'closedwon'}]
        self.change = change
        self.fail = fail
        self.calls = []
    def contents(self,fid):
        self.calls.append(fid)
        if self.fail:
            raise DownloadError('HTTP 403 no download autenticado')
        return self.files[fid]
    def deals(self): return self.ds
    def association_batch(self,ids,kind):
        return {did: ['100'] if kind=='notes' else [] for did in ids}
    def activities(self,did,kind): raise AssertionError('Batch was complete')
    def batch_activities(self,kind,ids):
        for aid in ids: yield aid, list(self.files)
    def current_stage(self,did):
        return 'closedlost' if self.change else next(x['stage'] for x in self.ds if x['id']==did)

class ScanTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.original=pdf()
    def doc(self,raw=None,doc_id=1,proposal=1):
        data=self.original if raw is None else raw
        path=Path(self.tmp.name)/f'{doc_id}.pdf';path.write_bytes(data)
        return {'document_id':doc_id,'proposal_id':proposal,'sha256':hashlib.sha256(data).hexdigest(),'kind':'historical_pdf','service':'NFSE','original_name':'original.pdf','local_path':str(path)}
    def run_scan(self,api,docs,ids=()):
        with contextlib.redirect_stderr(io.StringIO()):
            return scan.scan(api,docs,ids)
    def test_exact(self):
        f=FakeApi({'1000':self.original});r=self.run_scan(f,[self.doc()],['1000'])
        self.assertEqual(r['matches'][0]['match_method'],'sha256');self.assertTrue(r['complete']);self.assertEqual(f.calls,['1000']);self.assertNotIn('local_path',r['matches'][0])
    def test_metadata_only(self):
        changed=pdf(meta='B');self.assertNotEqual(self.original,changed)
        r=self.run_scan(FakeApi({'1000':changed}),[self.doc()]);self.assertEqual(r['matches'][0]['match_method'],'pdf_visual_text_exact')
    def test_changed_amount(self):
        r=self.run_scan(FakeApi({'1000':pdf(TEXT.replace('1.234,56','1.234,57'))}),[self.doc()]);self.assertFalse(r['matches'])
    def test_changed_page_order(self):
        r=self.run_scan(FakeApi({'1000':pdf(page_order=True)}),[self.doc()]);self.assertFalse(r['matches'])
    def test_duplicate_local(self):
        r=self.run_scan(FakeApi({'1000':self.original}),[self.doc(),self.doc(doc_id=2,proposal=2)]);self.assertFalse(r['matches']);self.assertEqual(len(r['conflicts']),1)
    def test_stage_changed(self):
        r=self.run_scan(FakeApi({'1000':self.original},change=True),[self.doc()]);self.assertFalse(r['matches']);self.assertTrue(r['conflicts'])
    def test_both_stages(self):
        ds=[{'id':'10','name':'a','stage':'closedwon'},{'id':'11','name':'b','stage':'closedlost'}]
        r=self.run_scan(FakeApi({'1000':self.original},stages=ds),[self.doc()]);self.assertEqual({m['stage'] for m in r['matches']},{'closedwon','closedlost'})
    def test_access_error(self):
        r=self.run_scan(FakeApi({'1000':self.original},fail=True),[self.doc()]);self.assertFalse(r['complete']);self.assertFalse(r['matches']);self.assertEqual(r['errors'][0]['scope'],'file')
    def test_preflight_abort(self):
        with self.assertRaises(DownloadError): self.run_scan(FakeApi({'1000':self.original},fail=True),[self.doc()],['1000'])
    def test_non_document(self):
        r=self.run_scan(FakeApi({'1000':b'\xff\xd8\xff\xe0abc'}),[self.doc()]);self.assertEqual(r['attachments_checked'],1);self.assertFalse(r['matches'])
    def test_batch_paging_falls_back(self):
        api=scan.Api('fake')
        api.request=lambda *args,**kw: {'status':'COMPLETE','results':[{'from':{'id':'10'},'to':[{'toObjectId':123}]},{'from':{'id':'11'},'to':[{'toObjectId':456}],'paging':{'next':{'after':'x'}}}]}
        self.assertEqual(api.association_batch(['10','11'],'notes'),{'10':['123']})

class Response(io.BytesIO):
    def __init__(self,data,headers=None):super().__init__(data);self.headers=headers or {}

class DownloadTests(unittest.TestCase):
    @patch('attachment_download_v30.time.sleep',lambda x:None)
    def test_proven_route_and_header(self):
        class Opener:
            def open(self,req,timeout):
                assert req.full_url=='https://api.hubapi.com/files/v3/files/123/download'
                assert req.get_header('Authorization')=='Bearer fake'
                return Response(b'%PDF-test',{'Content-Type':'application/pdf'})
        self.assertEqual(download('fake','123',allowed_url,Opener()),b'%PDF-test')
    @patch('attachment_download_v30.time.sleep',lambda x:None)
    def test_no_bearer_on_redirect(self):
        redirect_error = urllib.error.HTTPError(
            'https://api.hubapi.com/files/v3/files/123/download',
            302,
            'redirect',
            {'Location': 'https://cdn2.hubspot.net/document'},
            Response(b'redirect response'),
        )
        class Opener:
            def open(self,req,timeout):
                if req.host=='api.hubapi.com': raise redirect_error
                assert req.get_header('Authorization') is None
                return Response(b'%PDF-test')
        self.assertEqual(download('fake','123',allowed_url,Opener()),b'%PDF-test')
        self.assertTrue(redirect_error.fp.closed)
    @patch('attachment_download_v30.time.sleep',lambda x:None)
    def test_html_is_not_pdf(self):
        class Opener:
            def open(self,req,timeout):return Response(b'<html>forbidden</html>',{'Content-Type':'text/html'})
        with self.assertRaises(DownloadError):download('fake','123',allowed_url,Opener())
    @patch('attachment_download_v30.time.sleep',lambda x:None)
    def test_no_external_redirect(self):
        class Opener:
            def open(self,req,timeout):raise urllib.error.HTTPError(req.full_url,302,'redirect',{'Location':'https://evil.example/document'},None)
        with self.assertRaises(DownloadError):download('fake','123',allowed_url,Opener())

if __name__=='__main__':unittest.main(verbosity=2)
