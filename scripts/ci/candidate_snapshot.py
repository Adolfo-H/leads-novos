#!/usr/bin/env python3
"""Prepare a disposable Prospector source tree without operational secrets/data.

Index mode uses the Git index. Worktree mode adds only explicitly approved new
files. Neither mode modifies the project's index, source, .env or Git history.
"""
import argparse
import hashlib
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import subprocess


def git(root, *args, data=None):
    return subprocess.run(['git', '-C', str(root), *args], input=data,
                          stdout=subprocess.PIPE, check=True).stdout


def safe_name(name):
    path = PurePosixPath(name)
    if path.is_absolute() or '..' in path.parts or not path.parts or '\\' in name or '\n' in name or '\r' in name:
        raise ValueError('Caminho inseguro no inventario.')
    return path


def excluded(name):
    path = safe_name(name)
    low = path.name.lower()
    if any(part in {'.git', 'node_modules', 'vendor', '__pycache__', '.venv', '.hubspot'} for part in path.parts):
        return True
    if any('backup' in part.lower() for part in path.parts):
        return True
    if low.startswith('.env') and name != '.env.example':
        return True
    if low in {'auth.json', 'credentials.json', 'creds.json', 'secrets.json', 'id_rsa', 'id_ed25519', 'local.json'}:
        return True
    if path.suffix.lower() in {'.key', '.pem', '.p12', '.pfx', '.sqlite', '.sqlite3', '.db', '.dump', '.log', '.parquet', '.duckdb'}:
        return True
    if name.startswith(('tools/receita/data/', 'public/build/', 'public/storage/', 'public/uploads/', 'docs/auditoria-completa/')) or name == 'public/hot':
        return True
    if name.startswith(('storage/', 'bootstrap/cache/')) and path.name != '.gitignore':
        return True
    if name == 'tools/proposals/corrigir_sonora_v3018.php':
        return True  # local operational helper, not part of this release
    if name.startswith('hubspot-app/') and (low.startswith('hsprofile.') or low.endswith('.backup')):
        return True
    return False


def file_at(root, name):
    path = root / safe_name(name)
    if not path.resolve().is_relative_to(root) or any(p.is_symlink() for p in [path, *path.parents] if p != root and p.is_relative_to(root)):
        raise ValueError(f'Link simbolico nao permitido no candidato: {name}')
    if not path.is_file():
        raise ValueError(f'Arquivo obrigatorio ausente: {name}')
    return path


def digest(paths):
    h = hashlib.sha256()
    for name, p in sorted(paths.items()):
        h.update(name.encode('utf-8') + b'\0')
        h.update(hashlib.sha256(p.read_bytes()).digest())
        h.update(b'\0')
    return h.hexdigest()


def read_allowlist(path):
    if path is None:
        return set()
    names = {line.strip() for line in path.read_text(encoding='utf-8').splitlines() if line.strip() and not line.startswith('#')}
    for name in names:
        if excluded(name):
            raise ValueError(f'Inclusao proibida no candidato: {name}')
    return names


def worktree_files(root, include):
    tracked = {os.fsdecode(raw) for raw in git(root, 'ls-files', '--cached', '-z').split(b'\0') if raw}
    result = {}
    for name in sorted(tracked | read_allowlist(include)):
        if excluded(name):
            continue
        p = root / safe_name(name)
        if not p.exists() and name in tracked and not p.is_symlink():
            continue  # intentional deletion in the current working tree
        result[name] = file_at(root, name)
    return result


def inspect_npmrc(path):
    if not path.is_file():
        return
    # Only innocuous installation options. Never forward a private npm registry,
    # token, credential, certificate or custom proxy to an Internet-enabled build.
    for number, line in enumerate(path.read_text(encoding='utf-8').splitlines(), 1):
        line = line.strip()
        if not line or line.startswith(('#', ';')):
            continue
        # The project's tracked .npmrc disables dependency lifecycle scripts.
        # Explicitly accept the restrictive value, never arbitrary script options.
        if re.fullmatch(r'ignore-scripts\s*=\s*true', line, re.I):
            continue
        if re.fullmatch(r'(?:engine-strict|legacy-peer-deps|strict-peer-deps|fund|audit|package-lock|prefer-offline|save-exact)\s*=\s*(?:true|false)', line, re.I) is None:
            raise ValueError(f'.npmrc: opcao nao autorizada na linha {number}; revise localmente sem revelar credenciais.')


def prepare(root, dest, mode, include, overlay):
    root = root.resolve()
    if dest.exists() or dest.resolve().is_relative_to(root):
        raise ValueError('Destino precisa ser novo e fora do projeto.')
    if git(root, 'ls-files', '-u', '-z'):
        raise ValueError('Resolva os conflitos Git antes de validar.')
    dest.mkdir(mode=0o700, parents=True)
    if mode == 'worktree':
        files = worktree_files(root, include)
        for name, path in files.items():
            target = dest / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(path, target)
        fingerprint = digest({name: dest / name for name in files})
    else:
        if include is not None or overlay is not None:
            raise ValueError('Modo index nao permite arquivos extras.')
        names = []
        for entry in git(root, 'ls-files', '--stage', '-z').split(b'\0'):
            if not entry:
                continue
            metadata, path_bytes = entry.split(b'\t', 1)
            name = os.fsdecode(path_bytes)
            if excluded(name):
                raise ValueError(f'Arquivo excluido ainda rastreado no index: {name}. Revise o staging.')
            if metadata.split(b' ')[0] not in {b'100644', b'100755'}:
                raise ValueError(f'Entrada nao regular no index: {name}')
            names.append(name)
        git(root, 'checkout-index', '--stdin', '-z', '--prefix='+str(dest)+'/', data=b''.join(os.fsencode(n)+b'\0' for n in names))
        files = {name: file_at(dest, name) for name in names}
        fingerprint = digest(files)
    if overlay is not None:
        overlay = overlay.resolve()
        for p in sorted(overlay.rglob('*')):
            if p.is_dir() and not p.is_symlink():
                continue
            name = p.relative_to(overlay).as_posix()
            if excluded(name):
                raise ValueError(f'Overlay proibido: {name}')
            p = file_at(overlay, name)
            target = dest / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(p, target)
    inspect_npmrc(dest / '.npmrc')
    for required in ('artisan', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json', '.env.example', 'phpunit.xml'):
        file_at(dest, required)
    print(fingerprint)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--project', type=Path, required=True)
    parser.add_argument('--dest', type=Path)
    parser.add_argument('--mode', choices=['worktree', 'index'], default='index')
    parser.add_argument('--include', type=Path)
    parser.add_argument('--overlay', type=Path)
    parser.add_argument('--fingerprint', action='store_true')
    args = parser.parse_args()
    root = args.project.resolve()
    if args.fingerprint:
        if args.mode != 'worktree' or args.dest is not None or args.overlay is not None:
            parser.error('fingerprint exige somente worktree e include opcional')
        print(digest(worktree_files(root, args.include)))
        return
    if args.dest is None:
        parser.error('informe --dest')
    prepare(root, args.dest, args.mode, args.include, args.overlay)


if __name__ == '__main__':
    main()
