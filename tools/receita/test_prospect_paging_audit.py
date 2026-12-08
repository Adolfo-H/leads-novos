"""Regression tests for stable Receita pagination and bounded fiscal lookups."""
import sqlite3
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

import duckdb
import prospect_query


class ProspectPagingAuditTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory(prefix="receita-audit05-")
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        (self.root / "companies").mkdir()
        (self.root / "establishments").mkdir()
        self.roots = [f"{10000000 + i:08d}" for i in range(1, 1001)]
        # Identical names, capital and score deliberately stress the tie-breaker.
        db = duckdb.connect()
        try:
            db.execute("CREATE TABLE companies (cnpj_root VARCHAR, corporate_name VARCHAR, share_capital DOUBLE, size_code VARCHAR, legal_nature_code VARCHAR)")
            db.execute("CREATE TABLE establishments (cnpj_root VARCHAR, cnpj VARCHAR, order_number VARCHAR, type VARCHAR, state VARCHAR, primary_cnae VARCHAR, secondary_cnaes VARCHAR, registration_status_code VARCHAR)")
            db.execute("CREATE TABLE stats (cnpj_root VARCHAR, active_establishments INTEGER, active_states INTEGER)")
            db.executemany("INSERT INTO companies VALUES (?, 'MESMO NOME', 2000000, '05', '2143')", [(r,) for r in reversed(self.roots)])
            db.executemany("INSERT INTO establishments VALUES (?, ?, '0001', 'matrix', 'MT', '4622200', '', '02')", [(r, r + '000100') for r in reversed(self.roots)])
            db.executemany("INSERT INTO stats VALUES (?, 1, 1)", [(r,) for r in reversed(self.roots)])
            for table, path in [("companies", self.root / "companies" / "fixture.parquet"), ("establishments", self.root / "establishments" / "fixture.parquet"), ("stats", self.root / "active_group_stats.parquet")]:
                escaped = str(path).replace("'", "''")
                db.execute(f"COPY {table} TO '{escaped}' (FORMAT PARQUET)")
        finally:
            db.close()
        self.blocked = {self.roots[i] for i in (0, 399, 400, 799, 999)}
        self.tax_path = self.root / "tax.sqlite3"
        tax = sqlite3.connect(self.tax_path)
        try:
            tax.execute("CREATE TABLE blocked_roots (root TEXT PRIMARY KEY, simples TEXT, mei TEXT)")
            tax.executemany("INSERT INTO blocked_roots VALUES (?, 'S', 'N')", [(r,) for r in self.blocked])
            tax.commit()
        finally:
            tax.close()
        manifest = patch.object(prospect_query, "validate_release", return_value={"mode": "real", "period": "2026-10", "dataset_version": "fixture-audit05"})
        registry = patch.object(prospect_query, "connect_tax", side_effect=lambda period: sqlite3.connect(self.tax_path))
        manifest.start()
        registry.start()
        self.addCleanup(manifest.stop)
        self.addCleanup(registry.stop)

    def query(self, limit, offset=0):
        return prospect_query.query_prospects(self.root, states=["MT"], cnaes=["4622200"], limit=limit, offset=offset, expected_dataset_version="fixture-audit05")

    def test_public_page_of_1000_uses_bounded_fiscal_batches(self):
        with patch.object(prospect_query, "tax_statuses", wraps=prospect_query.tax_statuses) as statuses:
            result = self.query(1000)
        self.assertEqual([len(call.args[1]) for call in statuses.call_args_list], [400, 400, 200])
        self.assertEqual(result["source_row_count"], 1000)
        self.assertEqual(result["count"], 995)
        self.assertEqual([item["cnpj_root"] for item in result["items"]], [r for r in self.roots if r not in self.blocked])
        self.assertTrue(result["filters"]["exclude_simples_mei"])

    def test_tied_scores_keep_same_order_across_raw_pages(self):
        pages = [self.query(400, offset) for offset in (0, 400, 800)]
        self.assertEqual([p["source_row_count"] for p in pages], [400, 400, 200])
        roots = [item["cnpj_root"] for page in pages for item in page["items"]]
        self.assertEqual(roots, [r for r in self.roots if r not in self.blocked])
        self.assertEqual(len(roots), len(set(roots)))

    def test_fiscal_lookup_failure_does_not_return_partial_candidates(self):
        real = prospect_query.tax_statuses
        calls = 0

        def fail_second(db, roots):
            nonlocal calls
            calls += 1
            if calls == 2:
                raise sqlite3.DatabaseError("fixture failure")
            return real(db, roots)

        with patch.object(prospect_query, "tax_statuses", side_effect=fail_second):
            with self.assertRaises(sqlite3.DatabaseError):
                self.query(1000)
        self.assertEqual(calls, 2)


if __name__ == "__main__":
    unittest.main()
