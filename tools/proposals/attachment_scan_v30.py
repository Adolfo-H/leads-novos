#!/usr/bin/env python3
"""Private commercial status scan. No remote writes; no PDF bytes, URLs or tokens in output."""
import collections
import hashlib
import json
import re
import sys
import unicodedata
from datetime import datetime, timezone
from pathlib import Path

import attachment_scan_v29 as legacy
from attachment_download_v30 import download, format_of, DownloadError, MAX_BYTES

STAGES = {'decisionmakerboughtin': 'apresentada', 'contractsent': 'aceita', '14249606': 'aceita', '14249607': 'aceita', 'closedwon': 'aceita', 'closedlost': 'recusada', '13185626': 'em_espera', '13185627': 'descartada', '13185628': 'fora_de_foco'}


def sha(data):
    return hashlib.sha256(data).hexdigest()


def pdf_fingerprint(data):
    """Only strict, complete page raster AND normalized extracted text equality qualify.
    Never compare using just filename, company, amounts, PDF text fragments or fuzzy similarity.
    For encrypted/oversized/image-only PDFs use exact file SHA only.
    """
    if format_of(data) != 'pdf':
        return None
    try:
        import pymupdf as fitz
    except ImportError:
        import fitz
    try:
        with fitz.open(stream=data, filetype='pdf') as doc:
            if doc.needs_pass or not 1 <= doc.page_count <= 100:
                return None
            texts, pixels = [], []
            for page in doc:
                if max(page.rect.width, page.rect.height) > 2000:
                    return None
                text = unicodedata.normalize('NFC', page.get_text(sort=True))
                texts.append(re.sub(r'\s+', ' ', text).strip())
                pix = page.get_pixmap(dpi=150, colorspace=fitz.csRGB, alpha=False, annots=True)
                pixels.append([round(page.rect.width, 3), round(page.rect.height, 3), page.rotation, pix.width, pix.height, sha(pix.samples)])
            if len(''.join(texts)) < 80:
                return None
            txt = sha(json.dumps(texts, ensure_ascii=False, separators=(',', ':')).encode())
            visual = sha(json.dumps([texts, pixels], ensure_ascii=False, separators=(',', ':')).encode())
            return {'text': txt, 'visual': visual}
    except Exception:
        return None


class Api(legacy.HubSpot):
    def deals(self):
        for d in self.pages('/crm/v3/objects/deals', {'limit': 100, 'properties': 'dealname,dealstage,pipeline', 'archived': 'false'}):
            p = d.get('properties', {})
            if p.get('pipeline') == 'default' and p.get('dealstage') in STAGES and not d.get('archived', False):
                yield {'id': legacy.numeric_id(d['id']), 'name': str(p.get('dealname') or ''), 'stage': p['dealstage']}

    def contents(self, fid):
        # The exact route was verified against five real attachments in this portal.
        return download(self.token, fid, legacy.allowed_url)

    def association_batch(self, ids, kind):
        """Batch first; any missing/paginated/unexpected result is checked via the proven individual endpoint."""
        result = {}
        try:
            data = self.request(f'/crm/v4/associations/deals/{kind}/batch/read', {'inputs': [{'id': x} for x in ids]})
            if data.get('status') not in (None, 'COMPLETE') or data.get('errors'):
                return result
            rows = data.get('results')
            if not isinstance(rows, list) or data.get('paging'):
                return result
            seen = set()
            for row in rows:
                did = legacy.numeric_id(row['from']['id'])
                if did not in ids or did in seen:
                    return {}
                seen.add(did)
                if row.get('paging') or row.get('errors'):
                    continue
                links = row.get('to')
                if not isinstance(links, list):
                    continue
                result[did] = [legacy.numeric_id(a['toObjectId']) for a in links]
        except (legacy.ApiError, ValueError, KeyError, TypeError):
            return {}
        return result


def scan(api, documents, preflight_ids=()):
    # Prove actual file download before repeating expensive associations.
    cache = {}
    errors, unmatched, conflicts, candidates = [], [], [], []
    def issue(scope, ident, exc):
        message = str(exc) if isinstance(exc, (legacy.ApiError, DownloadError, ValueError)) else type(exc).__name__
        errors.append({'scope': scope, 'id': str(ident), 'error': message[:300]})
    def read_file(fid):
        data = api.contents(fid)
        fmt = format_of(data)
        if fmt == 'other':
            return {'sha256': sha(data), 'format': fmt, 'fingerprint': None}
        return {'sha256': sha(data), 'format': fmt, 'fingerprint': pdf_fingerprint(data)}
    if preflight_ids:
        print('Teste de download direto antes de varrer negócios...', file=sys.stderr, flush=True)
        for fid in preflight_ids:
            try:
                cache[fid] = read_file(fid)
                print(f'Anexo {fid}: download válido ({cache[fid]["format"]})', file=sys.stderr, flush=True)
            except (legacy.ApiError, DownloadError, ValueError) as exc:
                print(f'Anexo {fid}: {exc}', file=sys.stderr, flush=True)
        if not cache:
            raise DownloadError('Nenhum download direto válido na amostra; varredura não iniciada')
    exact, visual, texts = (collections.defaultdict(list) for _ in range(3))
    public = []
    for d in documents:
        row = {k: v for k, v in d.items() if k != 'local_path'}
        exact[row['sha256']].append(row)
        public.append(row)
        try:
            path = Path(d['local_path'])
            if path.stat().st_size > MAX_BYTES:
                continue
            data = path.read_bytes()
            if sha(data) != row['sha256']:
                raise ValueError('Documento local alterado')
            fp = pdf_fingerprint(data)
            if fp:
                visual[fp['visual']].append(row)
                texts[fp['text']].append(row)
        except (OSError, ValueError) as exc:
            issue('local', row['document_id'], exc)
    print(f'Inventário: {len(public)} documentos; {sum(map(len, visual.values()))} com impressão digital visual/textual', file=sys.stderr, flush=True)
    deals = list(api.deals())
    activity_to_deals = {k: collections.defaultdict(set) for k in legacy.KINDS}
    deal_ids = [d['id'] for d in deals]
    for kind in legacy.KINDS:
        for i in range(0, len(deal_ids), 100):
            batch = deal_ids[i:i+100]
            known = api.association_batch(batch, kind)
            for did in batch:
                try:
                    refs = known[did] if did in known else api.activities(did, kind)
                    for aid in refs:
                        activity_to_deals[kind][aid].add(did)
                except (legacy.ApiError, ValueError) as exc:
                    issue('associations:'+kind, did, exc)
            print(f'Associações {kind}: {min(i+100,len(deal_ids))}/{len(deal_ids)}', file=sys.stderr, flush=True)
    links = collections.defaultdict(dict)
    for kind, lookup in activity_to_deals.items():
        ids = list(lookup)
        for i in range(0, len(ids), 100):
            group = ids[i:i+100]
            try:
                for aid, fids in api.batch_activities(kind, group):
                    for did in lookup[aid]:
                        for fid in fids:
                            links[did].setdefault(fid, {'activity_type': kind, 'activity_id': aid})
            except (legacy.ApiError, ValueError) as exc:
                issue('activities:'+kind, ','.join(group[:3]), exc)
    all_files = sorted({fid for refs in links.values() for fid in refs})
    print(f'{len(all_files)} anexos distintos identificados; download direto, sem URL assinada', file=sys.stderr, flush=True)
    for i, fid in enumerate(all_files, 1):
        if fid not in cache:
            try:
                cache[fid] = read_file(fid)
            except (legacy.ApiError, DownloadError, ValueError) as exc:
                cache[fid] = None
                issue('file', fid, exc)
        if i % 25 == 0 or i == len(all_files):
            print(f'Downloads processados: {i}/{len(all_files)}', file=sys.stderr, flush=True)
    matches = []
    for d in deals:
        did = d['id']
        if not links[did]:
            unmatched.append({'deal_id':did, 'name':d['name'], 'reason':'Nenhum anexo encontrado nas atividades acessíveis'})
        for fid, activity in links[did].items():
            f = cache.get(fid)
            if not f:
                continue
            docs = exact.get(f['sha256'], [])
            fp = f['fingerprint'] or {}
            method = 'sha256'
            if not docs and fp.get('visual'):
                docs = visual.get(fp['visual'], [])
                method = 'pdf_visual_text_exact'
            if not docs:
                if fp.get('text') and texts.get(fp['text']):
                    candidates.append({'deal_id':did,'file_id':fid,'stage':d['stage'],'proposal_ids':sorted({x['proposal_id'] for x in texts[fp['text']]}),'reason':'Texto integral igual, imagem diferente; revisão necessária'})
                elif f['format'] != 'other':
                    unmatched.append({'deal_id':did,'file_id':fid,'name':d['name'],'reason':'Sem documento idêntico no Prospector'})
                continue
            if len({x['proposal_id'] for x in docs}) != 1:
                conflicts.append({'deal_id':did,'file_id':fid,'proposal_ids':sorted({x['proposal_id'] for x in docs}),'reason':'Correspondência em mais de uma proposta local'})
                continue
            for doc in docs:
                matches.append({**doc,**activity,'deal_id':did,'deal_name':d['name'],'stage':d['stage'],'file_id':fid,'remote_sha256':f['sha256'],'match_method':method,'fingerprint':fp.get('visual') if method!='sha256' else None})
    current = {}
    valid = []
    for m in matches:
        did = m['deal_id']
        if did not in current:
            try:
                current[did] = api.current_stage(did)
            except (legacy.ApiError, ValueError) as exc:
                issue('stage', did, exc)
                current[did] = None
        if current[did] == m['stage']:
            valid.append(m)
        else:
            conflicts.append({'proposal_ids':[m['proposal_id']],'deal_id':did,'reason':'Etapa mudou ou indisponível na conferência final'})
    checked = sum(cache.get(fid) is not None for fid in all_files)
    return {'version':30,'checked_at':datetime.now(timezone.utc).isoformat(),'eligible_deals':len(deals),'stage_counts':dict(collections.Counter(d['stage'] for d in deals)),'deals':deals,'attachments_found':len(all_files),'attachments_checked':checked,'matches':valid,'unmatched':unmatched,'conflicts':conflicts,'candidates':candidates,'errors':errors,'complete':not errors}

if __name__ == '__main__':
    try:
        data = json.load(sys.stdin)
        report = scan(Api(data['token']), data['documents'], data.get('preflight_ids', []))
        print(json.dumps(report, ensure_ascii=False))
    except Exception as exc:
        print('ERRO V30.2: '+(str(exc) if isinstance(exc,(legacy.ApiError,DownloadError,ValueError)) else type(exc).__name__),file=sys.stderr)
        sys.exit(1)
