"""Operational shell orchestration with fake Docker; never uses a real service."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]


class OperationsTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)
        self.root = self.home / 'repo'
        self.root.mkdir()
        for name in ['start.sh', 'tools/ops/update-safe.sh', 'tools/ops/inventory.py']:
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(ROOT / name, target)
        sail = self.root / 'vendor/bin/sail'
        sail.parent.mkdir(parents=True)
        sail.write_text('#!/bin/sh\nexit 0\n')
        sail.chmod(0o755)
        self.log = self.home / 'calls.jsonl'
        self.backup = self.home / 'backup.dump'
        self.backup.write_text('synthetic nonempty backup')
        fake = self.home / 'docker'
        fake.write_text('''#!/bin/sh
{ printf '%s\\0' "$@"; printf '\\0'; } >> "$OPS_TEST_LOG"
case "$1 $2" in
  'inspect '*) echo healthy ;;
  'compose ps') case " $* " in *' -q '*) echo fixture-container ;; esac ;;
esac
case "${OPS_TEST_MODE:-}:$*" in
  running_worker:*'--services'*) echo hubspot-bulk-worker ;;
  view_failure:*'tools/ops/check-view-runtime.php'*) exit 1 ;;
  composer_failure:*'composer install'*) exit 42 ;;
  preexisting_maintenance:*'isDownForMaintenance'*) exit 1 ;;
esac
exit 0
''')
        fake.chmod(0o755)
        self.env = dict(os.environ, PATH=str(self.home) + os.pathsep + os.environ['PATH'], OPS_TEST_LOG=str(self.log))
        self.git('init', '-q')
        self.git('add', '.')
        self.git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '-qm', 'fixture')

    def git(self, *args):
        return subprocess.check_output(['git', '-C', str(self.root), *args], text=True)

    def run_script(self, name, *args, mode=''):
        return subprocess.run(['bash', str(self.root / name), *args], cwd=self.root,
                              env=dict(self.env, OPS_TEST_MODE=mode), capture_output=True, text=True, timeout=30)

    def calls(self):
        return [[arg.decode() for arg in row.split(b'\0')] for row in self.log.read_bytes().split(b'\0\0') if row]

    def apply(self, mode=''):
        return self.run_script('tools/ops/update-safe.sh', '--apply', '--backup', str(self.backup), '--allow-production', mode=mode)

    def test_start_does_not_clear_live_caches(self):
        result = self.run_script('start.sh')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        calls = self.calls()
        self.assertTrue(any('tools/ops/check-view-runtime.php' in c for c in calls))
        self.assertFalse(any(a.endswith(':clear') for c in calls for a in c))
        self.assertFalse(any('restart' in c for c in calls))

    def test_start_stops_before_worker_start_on_runtime_failure(self):
        result = self.run_script('start.sh', mode='view_failure')
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(any('up' in c and ('queue-worker' in c or 'scheduler' in c) for c in self.calls()))

    def test_failed_install_keeps_maintenance_and_uses_sail(self):
        result = self.apply(mode='composer_failure')
        self.assertEqual(result.returncode, 42, result.stdout + result.stderr)
        self.assertIn('manutencao preservada', result.stderr)
        calls = self.calls()
        self.assertTrue(any('artisan' in c and 'down' in c for c in calls))
        self.assertFalse(any('artisan' in c and 'up' in c for c in calls))
        self.assertFalse(any('restart' in c for c in calls))
        for c in calls:
            if c[:2] == ['compose', 'exec'] and 'laravel.test' in c:
                self.assertEqual(c[2:8], ['-T', '-u', 'sail', '-w', '/var/www/html', 'laravel.test'])

    def test_preexisting_maintenance_never_taken_over(self):
        result = self.apply(mode='preexisting_maintenance')
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(any('artisan' in c and ('down' in c or 'up' in c) for c in self.calls()))
        self.assertFalse(any('composer' in c for c in self.calls()))

    def test_dry_run_never_installs_or_restarts(self):
        result = self.run_script('tools/ops/update-safe.sh', '--dry-run')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertFalse(any(a in c for c in self.calls() for a in ('exec', 'up', 'restart', 'composer', 'artisan')))

    def test_successful_update_checks_cache_before_clearing(self):
        result = self.apply()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        calls = self.calls()
        check = [i for i, c in enumerate(calls) if 'tools/ops/check-view-runtime.php' in c]
        clear = next(i for i, c in enumerate(calls) if 'view:clear' in c)
        up = next(i for i, c in enumerate(calls) if 'artisan' in c and 'up' in c)
        self.assertEqual(len(check), 2)
        self.assertLess(check[0], clear)
        self.assertLess(clear, check[1])
        self.assertLess(check[1], up)
        self.assertFalse(any('cache:clear' in c or 'optimize:clear' in c for c in calls))

    def test_running_worker_blocks_update(self):
        result = self.apply(mode='running_worker')
        self.assertNotEqual(result.returncode, 0)
        self.assertFalse(any('composer' in c or 'down' in c for c in self.calls()))

    def test_inventory_only_reads_committed_metadata(self):
        (self.root / 'OldV3030.php').write_text('same')
        (self.root / 'Copy.php').write_text('same')
        self.git('add', 'OldV3030.php', 'Copy.php')
        self.git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '-qm', 'duplicates')
        (self.root / 'not-tracked.php').write_text('same')
        before = self.git('status', '--porcelain')
        result = json.loads(subprocess.check_output(['python3', str(self.root / 'tools/ops/inventory.py'), '--project', str(self.root)], text=True))
        self.assertIn('OldV3030.php', result['versioned_name_candidates'])
        self.assertIn(['Copy.php', 'OldV3030.php'], result['identical_blob_candidates'])
        self.assertNotIn('not-tracked.php', json.dumps(result))
        self.assertEqual(before, self.git('status', '--porcelain'))


if __name__ == '__main__':
    unittest.main()
