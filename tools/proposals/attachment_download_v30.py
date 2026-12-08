"""Download authenticated HubSpot file bytes. No signed URL and no bearer on CDN."""
import http.client
import re
import time
import urllib.error
import urllib.request
from urllib.parse import urlsplit, urljoin

MAX_BYTES = 100 * 1024 * 1024

class DownloadError(ValueError):
    pass

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def download(token, fid, allowed_url, opener=None):
    fid = str(fid)
    if not re.fullmatch(r'[1-9]\d{0,29}', fid):
        raise DownloadError('ID inválido')
    path = f'/files/v3/files/{fid}/download'
    url = 'https://api.hubapi.com' + path
    opener = opener or urllib.request.build_opener(NoRedirect())
    for _ in range(6):
        if not allowed_url(url):
            raise DownloadError('Domínio de download não permitido')
        u = urlsplit(url)
        headers = {'Accept': 'application/octet-stream,*/*'}
        if u.hostname == 'api.hubapi.com' and u.path == path:
            headers['Authorization'] = 'Bearer ' + token
        redirect = None
        for attempt in range(5):
            time.sleep(.12)
            try:
                with opener.open(urllib.request.Request(url, headers=headers), timeout=60) as r:
                    size = r.headers.get('Content-Length')
                    if size and size.isdigit() and int(size) > MAX_BYTES:
                        raise DownloadError('Arquivo excede 100 MiB')
                    data = bytearray()
                    while True:
                        chunk = r.read(1024 * 1024)
                        if not chunk:
                            break
                        data.extend(chunk)
                        if len(data) > MAX_BYTES:
                            raise DownloadError('Arquivo excede 100 MiB')
                    content = bytes(data)
                    if not content:
                        raise DownloadError('Download vazio')
                    ct = r.headers.get('Content-Type', '').lower()
                    if 'application/json' in ct or 'text/html' in ct or content.lstrip().startswith((b'<!DOCTYPE html', b'<html', b'{"status"')):
                        raise DownloadError('Resposta não é arquivo binário')
                    return content
            except urllib.error.HTTPError as exc:
                exc.close()
                if exc.code in (301, 302, 303, 307, 308) and exc.headers.get('Location'):
                    redirect = urljoin(url, exc.headers['Location'])
                    break
                if exc.code not in (429, 500, 502, 503, 504) or attempt == 4:
                    raise DownloadError(f'HTTP {exc.code} no download autenticado') from None
                try:
                    delay = float(exc.headers.get('Retry-After', '0'))
                except ValueError:
                    delay = 0
                time.sleep(min(60, max(delay, 2 ** attempt)))
            except (OSError, http.client.HTTPException) as exc:
                if attempt == 4:
                    raise DownloadError('Falha de rede no download autenticado') from None
                time.sleep(2 ** attempt)
        if redirect is None:
            break
        url = redirect
    raise DownloadError('Redirecionamentos demais no download autenticado')


def format_of(data):
    if b'%PDF-' in data[:1024]:
        return 'pdf'
    if data.startswith(b'PK\x03\x04'):
        return 'zip'  # Includes DOCX, exact hash only.
    if data.startswith(bytes.fromhex('d0cf11e0a1b11ae1')):
        return 'ole'  # Includes DOC, exact hash only.
    return 'other'
