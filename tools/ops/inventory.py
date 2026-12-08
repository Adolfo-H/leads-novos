#!/usr/bin/env python3
"""Read-only inventory of tracked HEAD; no secret file contents or cleanup."""
import argparse
from collections import Counter, defaultdict
import json
from pathlib import Path, PurePosixPath
import re
import subprocess


def inventory(root):
    raw = subprocess.check_output(['git', '-C', str(root), 'ls-tree', '-r', '-z', 'HEAD'])
    groups = defaultdict(list)
    areas = Counter()
    versioned = []
    count = 0
    for row in raw.split(b'\0'):
        if not row:
            continue
        meta, name = row.split(b'\t', 1)
        mode, kind, oid = meta.decode('ascii').split()
        path = name.decode('utf-8', 'surrogateescape')
        count += 1
        areas[path.split('/', 1)[0] if '/' in path else '(raiz)'] += 1
        if kind != 'blob' or mode not in ('100644', '100755'):
            continue
        groups[oid].append(path)
        if re.search(r'v[0-9]+(?:[._-][0-9]+)*[a-z]?(?:[._-]|$)', PurePosixPath(path).stem, re.I):
            versioned.append(path)
    duplicates = sorted(sorted(paths) for paths in groups.values() if len(paths) > 1)
    return {
        'scope': 'HEAD (arquivos rastreados; nao inclui worktree local)',
        'tracked_entries': count,
        'areas': dict(sorted(areas.items())),
        'versioned_name_candidates': sorted(versioned),
        'identical_blob_candidates': duplicates,
        'warning': 'Candidatos para revisao humana; nao provam codigo morto. Nenhuma exclusao autorizada.',
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--project', type=Path, default=Path(__file__).resolve().parents[2])
    args = parser.parse_args()
    print(json.dumps(inventory(args.project.resolve()), ensure_ascii=True, indent=2))


if __name__ == '__main__':
    main()
