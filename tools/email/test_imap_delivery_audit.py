"""Regression tests: no real IMAP connection, only synthetic MIME fixtures."""
import io
import json
import unittest
from unittest.mock import patch

import imap_fetch
from test_imap_fetch import FakeImap, config

HEADER = (b'From: client@example.test\r\nSubject: Re: Mensagem\r\n'
          b'Content-Type: multipart/report; report-type=delivery-status; boundary="dsn"\r\n\r\n')
DSN = HEADER + b'''--dsn\r
Content-Type: text/plain\r
\r
Delivery failed\r
--dsn\r
Content-Type: message/delivery-status\r
\r
Reporting-MTA: dns; mx.example.test\r
\r
Final-Recipient: rfc822; client@example.test\r
Action: failed\r
Status: 5.1.1\r
\r
--dsn\r
Content-Type: text/rfc822-headers\r
\r
Message-ID: <original@example.test>\r
\r
--dsn--\r
'''


class ReportImap(FakeImap):
    def __init__(self, size_status='OK', size=None, body_status='OK', body=DSN):
        super().__init__({1: HEADER, 2: b'From: other@example.test\r\n\r\n'})
        self.size_status = size_status
        self.size = len(DSN) if size is None else size
        self.body_status = body_status
        self.body = body
        self.body_reads = 0

    def uid(self, command, *args):
        if command == 'FETCH' and args[1] == '(RFC822.SIZE)':
            return self.size_status, [f'1 (RFC822.SIZE {self.size})'.encode()]
        if command == 'FETCH' and args[1] == '(BODY.PEEK[])':
            self.body_reads += 1
            return self.body_status, [] if self.body is None else [(b'body', self.body)]
        return super().uid(command, *args)


class ImapDeliveryAuditTest(unittest.TestCase):
    def read(self, fake, **options):
        cfg = config()
        cfg.update(options)
        with patch('imap_fetch.imaplib.IMAP4_SSL', return_value=fake):
            with patch('sys.stdin', io.StringIO(json.dumps(cfg))):
                return imap_fetch.run()

    def test_retries_size_failure_without_returning_a_cursor(self):
        with self.assertRaises(imap_fetch.DsnFetchError):
            self.read(ReportImap(size_status='NO'))

    def test_retries_body_failure_without_returning_a_cursor(self):
        with self.assertRaises(imap_fetch.DsnFetchError):
            self.read(ReportImap(body_status='NO'))

    def test_retries_missing_or_short_body(self):
        for body in (None, DSN[:-10]):
            with self.subTest(body_missing=body is None):
                with self.assertRaises(imap_fetch.DsnFetchError):
                    self.read(ReportImap(body=body))

    def test_oversized_report_is_never_downloaded_or_counted_as_human(self):
        fake = ReportImap(size=imap_fetch.MAX_DSN_BYTES + 1)
        batch = self.read(fake)
        self.assertEqual(fake.body_reads, 0)
        self.assertTrue(batch['messages'][0]['delivery_report'])
        self.assertNotIn('bounce', batch['messages'][0])

    def test_structured_failure_is_preserved(self):
        batch = self.read(ReportImap())
        self.assertTrue(batch['messages'][0]['delivery_report'])
        self.assertEqual(batch['messages'][0]['bounce']['classification'], 'invalid')
        self.assertEqual(batch['messages'][0]['bounce']['original_message_id'], 'original@example.test')
        self.assertEqual(batch['last_uid'], 2)

    def test_partial_incremental_batch_reports_pending_uids(self):
        batch = self.read(ReportImap(), limit=1)
        self.assertEqual(batch['last_uid'], 1)
        self.assertTrue(batch['has_more'])
        self.assertFalse(batch['backfill'])
        self.assertFalse(self.read(ReportImap())['has_more'])

    def test_historical_backfill_is_distinct_from_incremental_sync(self):
        batch = self.read(ReportImap(), backfill_days=2)
        self.assertTrue(batch['backfill'])
        self.assertFalse(batch['has_more'])


if __name__ == '__main__':
    unittest.main()
