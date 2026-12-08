#!/usr/bin/env python3
"""Lê apenas cabeçalhos de NOVAS mensagens IMAP; credenciais chegam via STDIN.

Não escreve mensagens em disco, não imprime senhas e não modifica a caixa.
Saída JSON: metadados de UID e cabeçalhos para correlação via Message-ID.
"""
import email
import imaplib
import json
import re
from datetime import datetime, timedelta, timezone
import ssl
import sys
from email.header import decode_header, make_header
from email.utils import parseaddr, parsedate_to_datetime
from campaign_dsn import extract_dsn, MAX_DSN_BYTES  # EC_CAMPAIGNS_V7_DSN


def decode(value):
    try:
        return str(make_header(decode_header(value or ""))).replace("\r", " ").replace("\n", " ")[:255]
    except (LookupError, ValueError, TypeError, UnicodeError):
        return str(value or "").replace("\r", " ").replace("\n", " ")[:255]


def metadata(imap, folder):
    kind, rows = imap.status(folder, "(UIDNEXT UIDVALIDITY)")
    if kind != "OK" or not rows:
        raise RuntimeError("Nao foi possivel ler UIDNEXT/UIDVALIDITY da caixa IMAP")
    line = rows[0].decode("ascii", "ignore") if isinstance(rows[0], bytes) else str(rows[0])
    uidnext_match = re.search(r"UIDNEXT\s+(\d+)", line)
    uidvalidity_match = re.search(r"UIDVALIDITY\s+(\d+)", line)
    if not uidnext_match or not uidvalidity_match:
        raise RuntimeError("UIDNEXT/UIDVALIDITY ausentes do servidor IMAP")
    return int(uidnext_match.group(1)), uidvalidity_match.group(1)


class DsnFetchError(RuntimeError):
    """Temporary/incomplete DSN retrieval must never advance the cursor."""


def read_delivery_report(imap, uid):
    # Size first, no attachments or bodies from ordinary messages. Treat an
    # incomplete server response as a retryable batch failure, not a non-DSN.
    size_status, size_parts = imap.uid("FETCH", str(uid), "(RFC822.SIZE)")
    raw_size = b" ".join(p for p in size_parts if isinstance(p, bytes)) if size_parts else b""
    size_match = re.search(rb"RFC822.SIZE\s+(\d+)", raw_size)
    if size_status != "OK" or size_match is None:
        raise DsnFetchError("Falha ao obter tamanho do DSN")
    size = int(size_match.group(1))
    if size < 1:
        raise DsnFetchError("Tamanho do DSN inconsistente")
    if size > MAX_DSN_BYTES:
        return None  # Keep the original size limit; never fetch oversized reports.
    status, parts = imap.uid("FETCH", str(uid), "(BODY.PEEK[])")
    if status != "OK" or not parts:
        raise DsnFetchError("Falha ao ler DSN")
    raw = next((p[1] for p in parts if isinstance(p, tuple) and isinstance(p[1], bytes)), None)
    if raw is None or len(raw) != size:
        raise DsnFetchError("DSN incompleto")
    return extract_dsn(raw)


def run():
    cfg = json.load(sys.stdin)
    host = str(cfg["host"])
    port = int(cfg.get("port", 993))
    username = str(cfg["username"])
    password = str(cfg["password"])
    folder = str(cfg.get("folder", "INBOX"))
    since_uid = max(0, int(cfg.get("since_uid", 0)))
    known_validity = str(cfg.get("known_validity") or "")
    # EC77_IMAP_BACKFILL: ativado só manualmente no Artisan, jamais pelo scheduler.
    backfill_days = max(0, min(14, int(cfg.get("backfill_days", 0))))
    maximum = min(300 if backfill_days else 80, max(1, int(cfg.get("limit", 60))))

    if port != 993 or not host or not username or not password or folder != "INBOX":
        raise RuntimeError("Configuracao IMAP invalida ou nao suportada")

    ctx = ssl.create_default_context()
    with imaplib.IMAP4_SSL(host, port, ssl_context=ctx, timeout=25) as imap:
        status, _ = imap.login(username, password)
        if status != "OK":
            raise RuntimeError("Falha na autenticacao IMAP")
        status, _ = imap.select(folder, readonly=True)
        if status != "OK":
            raise RuntimeError("Falha ao abrir INBOX em modo somente leitura")
        uidnext, uidvalidity = metadata(imap, folder)

        # Primeira execução e UIDVALIDITY alterado: apenas inicializa.
        # NUNCA varre as mensagens pessoais antigas da caixa.
        if not backfill_days and (not known_validity or known_validity != uidvalidity):
            return {
                "uidvalidity": uidvalidity,
                "last_uid": max(0, uidnext - 1),
                "initialized": True,
                "messages": [],
                "message_errors": [],
                "has_more": False,
                "backfill": False,
            }

        if backfill_days:
            if known_validity and known_validity != uidvalidity:
                raise RuntimeError("UIDVALIDITY mudou. Inicialize a caixa antes de recuperar mensagens")
            since = (datetime.now(timezone.utc) - timedelta(days=backfill_days)).strftime("%d-%b-%Y")
            status, searched = imap.uid("SEARCH", None, "SINCE", since)
        else:
            status, searched = imap.uid("SEARCH", None, "UID", f"{since_uid + 1}:*")
        if status != "OK":
            raise RuntimeError("Falha na busca de UIDs IMAP")
        raw = searched[0] or b""
        ids = [int(x) for x in raw.split() if x.isdigit() and (backfill_days or int(x) > since_uid)]
        ids = sorted(set(ids))
        has_more = not backfill_days and len(ids) > maximum
        ids = ids[-maximum:] if backfill_days else ids[:maximum]
        items = []
        message_errors = []
        last_uid = since_uid
        for uid in ids:
            status, fetched = imap.uid("FETCH", str(uid), "(BODY.PEEK[HEADER])")
            if status != "OK":
                raise RuntimeError("Falha de leitura de cabecalho IMAP")
            raw_header = next((part[1] for part in fetched if isinstance(part, tuple) and isinstance(part[1], bytes)), None)
            if raw_header is None:
                raise RuntimeError("Cabecalho IMAP incompleto")
            try:
                message = email.message_from_bytes(raw_header)
                date = message.get("Date") or ""
                iso_date = None
                if date:
                    try:
                        iso_date = parsedate_to_datetime(date).isoformat()
                    except (ValueError, TypeError, OverflowError):
                        pass
                item = {
                    "uid": uid,
                    "from_email": parseaddr(message.get("From", ""))[1].lower()[:255],
                    "subject": decode(message.get("Subject", "")),
                    "message_id": str(message.get("Message-ID", ""))[:255],
                    "in_reply_to": str(message.get("In-Reply-To", ""))[:500],
                    "references": str(message.get("References", ""))[:2000],
                    "auto_submitted": str(message.get("Auto-Submitted", ""))[:80],
                    "x_autoreply": str(message.get("X-Autoreply", ""))[:80],
                    "x_autorespond": str(message.get("X-Autorespond", ""))[:80],
                    "x_ms_exchange_inbox_rules_loop": str(message.get("X-MS-Exchange-Inbox-Rules-Loop", ""))[:80],
                    "received_at": iso_date,
                }
                # DSN estruturado: somente multipart/report, ate 128 KiB.
                # Nao ler corpo de mensagem pessoal, nem marcar como lida.
                if (message.get_content_type().lower() == "multipart/report"
                        and str(message.get_param("report-type", header="content-type") or "").lower() == "delivery-status"):
                    item["delivery_report"] = True
                    structured = read_delivery_report(imap, uid)
                    if structured is not None:
                        item["bounce"] = structured
                items.append(item)
            except (DsnFetchError, imaplib.IMAP4.error, OSError):
                # An unavailable DSN/connection is not a permanent parser error.
                # Return no batch, so Laravel does not advance past this UID.
                raise
            except Exception as exc:
                # Parsing is isolated per UID; the error type is returned without message data.
                message_errors.append({"uid": uid, "error_type": type(exc).__name__})
            last_uid = uid
        return {
            "uidvalidity": uidvalidity,
            # Recuperação não avança um cursor já inicializado e não perde futuros e-mails.
            # Sem cursor prévio, parte-se do UIDNEXT atual após ler os cabeçalhos recentes.
            "last_uid": (max(0, uidnext - 1) if backfill_days and not known_validity else (since_uid if backfill_days else last_uid)),
            "initialized": False,
            "messages": items,
            "message_errors": message_errors,
            "has_more": has_more,
            "backfill": bool(backfill_days),
        }


if __name__ == "__main__":
    try:
        print(json.dumps(run(), ensure_ascii=False, separators=(",", ":")))
    except Exception as exc:
        # Evitar imprimir mensagens de exceção do servidor, que podem conter dados privados.
        print("IMAP_ERROR:" + type(exc).__name__, file=sys.stderr)
        sys.exit(1)
