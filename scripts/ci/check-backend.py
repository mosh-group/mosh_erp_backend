#!/usr/bin/env python3
"""Validate tracked application source; no application boot or database access."""
import json
from pathlib import Path
import subprocess
import sys


def main():
    repo = Path(sys.argv[1]).resolve() if len(sys.argv) > 1 else Path.cwd()
    names = subprocess.check_output(['git', 'ls-files', '-z'], cwd=repo).decode().split('\0')
    names = [name for name in names if name]
    forbidden = []
    for name in names:
        path = Path(name)
        if path.parts[0] == 'vendor':
            continue
        if (path.name.startswith('.env') and path.name not in ('.env.example', '.env.testing.example')) or path.name.endswith(('.credential.xml', '.sql', '.sql.gz', '.sqlite', '.sqlite3', '.db', '.pem', '.key')):
            forbidden.append(name)
        if (name.startswith(('storage/', 'bootstrap/cache/')) and path.name != '.gitignore'):
            forbidden.append(name)
    if forbidden:
        raise RuntimeError('Private or generated files are tracked. Remove them from the commit before review; values were not read.')
    result = subprocess.run(['composer', 'validate', '--no-check-publish', '--no-interaction'], cwd=repo, capture_output=True)
    if result.returncode:
        raise RuntimeError('Composer validation failed. Run composer validate locally for details.')
    checked = 0
    for name in names:
        if not name.endswith('.php') or name.startswith(('vendor/', 'storage/', 'bootstrap/cache/')):
            continue
        if (repo / name).is_symlink():
            raise RuntimeError('Application source contains a symlink; review packaging first.')
        result = subprocess.run(['php', '-l', name], cwd=repo, capture_output=True)
        if result.returncode:
            raise RuntimeError('PHP syntax failed in ' + name)
        checked += 1
    if checked == 0:
        raise RuntimeError('No application PHP files found.')
    print(json.dumps({'composer_valid': True, 'php_files_checked': checked, 'tracked_private_files': 0, 'application_booted': False}))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('CHECK FAILED: ' + str(error), file=sys.stderr)
        raise SystemExit(1)
