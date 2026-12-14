#!/usr/bin/env python3
"""Build a public-code-only MOSH release; never load local environment settings."""
import argparse, gzip, hashlib, io, json, re, subprocess, tarfile
from pathlib import Path, PurePosixPath
from html.parser import HTMLParser
from urllib.parse import unquote, urlsplit

FRONT_ROOTS = {'index.html', 'config.js', 'api-map.json', 'mosh-push-sw.js'}
FRONT_DIRS = {'css', 'js', 'pages', 'vendor'}
BACK_ROOTS = {'artisan', 'composer.json', 'composer.lock'}
BACK_DIRS = {'app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'vendor'}
PRIVATE_SUFFIXES = ('.sql', '.sql.gz', '.sqlite', '.sqlite3', '.db', '.credential.xml', '.bak', '.log')

def require(value, message):
    if not value: raise ValueError(message)

def safe_name(name, component):
    p = PurePosixPath(name)
    if not p.parts or p.is_absolute() or '\\' in name or '..' in p.parts or str(p) != name: return False
    if any(part.startswith('.') for part in p.parts): return False
    if name.lower().endswith(PRIVATE_SUFFIXES): return False
    if component == 'frontend':
        return name in FRONT_ROOTS or (len(p.parts) > 1 and p.parts[0] in FRONT_DIRS and p.suffix in {'.js', '.css', '.html', '.txt'})
    return (name in BACK_ROOTS or (len(p.parts) > 1 and p.parts[0] in BACK_DIRS)) and not name.startswith('bootstrap/cache/')

def frontend_checks(files):
    require(FRONT_ROOTS <= files.keys(), 'Required frontend files missing.')
    config = files['config.js'].decode()
    old = "window.API_BASE_URL = 'http://localhost:8000/api';"
    production = "window.API_BASE_URL = 'https://api.moshgroup.net/api';"
    require(config.count(old) == 1 and production not in config, 'Review changed config.js before packaging.')
    files['config.js'] = config.replace(old, production).encode()
    missing = set()
    def reference(value, base):
        if not value or value.startswith(('#', 'data:', 'blob:', 'mailto:', 'javascript:')): return
        parsed = urlsplit(value)
        if parsed.scheme or parsed.netloc or not parsed.path: return
        path = unquote(parsed.path)
        parts = []
        for part in PurePosixPath(path.lstrip('/') if path.startswith('/') else str(PurePosixPath(base).parent / path)).parts:
            if part == '..':
                require(parts, 'Asset reference escapes root.'); parts.pop()
            elif part != '.': parts.append(part)
        if parts and '/'.join(parts) not in files: missing.add('/'.join(parts))
    class Assets(HTMLParser):
        def __init__(self, base): super().__init__(); self.base = base
        def handle_starttag(self, tag, attrs):
            attrs = dict(attrs)
            for attr in ('src', 'poster'):
                if attrs.get(attr): reference(attrs[attr], self.base)
            if tag == 'link' and attrs.get('href'): reference(attrs['href'], self.base)
    for name, data in files.items():
        if name.endswith('.html'): Assets(name).feed(data.decode())
        elif name.endswith('.css'):
            for value in re.findall(r"url\(\s*['\"]?([^)'\"]+)", data.decode()): reference(value.strip(), name)
        elif name.endswith('.js'):
            result = subprocess.run(['node', '--check', '--input-type=commonjs'], input=data, capture_output=True)
            require(result.returncode == 0, 'JavaScript syntax failed: ' + name)
    def walk(value):
        if isinstance(value, dict):
            for item in value.values(): walk(item)
        elif isinstance(value, list):
            for item in value: walk(item)
        elif isinstance(value, str) and re.match(r'^(?:\./)?(?:js|css|pages|vendor)/', value): reference(value, 'index.html')
    walk(json.loads(files['api-map.json']))
    require(not missing, 'Frontend has missing referenced files.')

def build(component, source, commit, output):
    require(re.fullmatch(r'[0-9a-f]{40}', commit), 'Expected a complete Git commit.')
    actual = subprocess.check_output(['git', '-C', str(source), 'rev-parse', 'HEAD']).decode().strip()
    require(actual == commit, 'Checkout differs from expected commit.')
    # Sources are selected from Git's tree, never arbitrary local application files.
    entries = subprocess.check_output(['git', '-C', str(source), 'ls-tree', '-rz', commit]).split(b'\0')
    files = {}
    for entry in entries:
        if not entry: continue
        metadata, raw = entry.split(b'\t', 1); name = raw.decode()
        mode, kind, oid = metadata.split()
        p = PurePosixPath(name)
        selected = name in (FRONT_ROOTS if component == 'frontend' else BACK_ROOTS) or p.parts[0] in (FRONT_DIRS if component == 'frontend' else BACK_DIRS)
        if component == 'backend' and p.parts[0] == 'vendor': continue
        if not selected or name.startswith('bootstrap/cache/') or name == 'public/.htaccess' or any(part in {'.gitignore', '.DS_Store'} for part in p.parts): continue
        require(safe_name(name, component), 'Unsafe release source path: ' + name)
        require(mode in {b'100644', b'100755'} and kind == b'blob', 'Release contains a link or nonregular file.')
        files[name] = subprocess.check_output(['git', '-C', str(source), 'cat-file', 'blob', oid.decode()])
    if component == 'backend':
        require(BACK_ROOTS <= files.keys(), 'Required backend files missing.')
        vendor = source / 'vendor'
        require(vendor.is_dir() and not vendor.is_symlink(), 'Fresh production Composer vendor required.')
        for path in sorted(vendor.rglob('*')):
            require(not path.is_symlink(), 'Composer dependency links are unsupported.')
            if not path.is_file(): continue
            name = path.relative_to(source).as_posix()
            if any(part.startswith('.') for part in path.relative_to(source).parts): continue
            require(safe_name(name, component), 'Private or unsupported dependency file.')
            files[name] = path.read_bytes()
        installed = json.loads(files['vendor/composer/installed.json'])
        require(installed.get('dev') is False and not any(p['name'] == 'phpunit/phpunit' for p in installed['packages']), 'Production dependencies required.')
    else: frontend_checks(files)
    hashes = {name: hashlib.sha256(data).hexdigest() for name, data in sorted(files.items())}
    digest = hashlib.sha256(json.dumps(hashes, sort_keys=True).encode()).hexdigest()
    release = commit[:12] + '-' + component + '-' + digest[:12]
    output.mkdir(parents=True, exist_ok=True)
    archive = output / (release + '.tar.gz')
    with archive.open('wb') as raw:
        with gzip.GzipFile(fileobj=raw, mode='wb', mtime=0, filename='') as gz:
            with tarfile.open(fileobj=gz, mode='w') as tar:
                for name, data in sorted(files.items()):
                    info = tarfile.TarInfo(name); info.size = len(data); info.mode = 0o644 if component == 'frontend' else 0o640
                    info.mtime = 0; tar.addfile(info, io.BytesIO(data))
    archive.chmod(0o600)
    manifest = {'format': 1, 'component': component, 'commit': commit, 'release': release,
                'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest(), 'files': hashes}
    path = output / (release + '.json'); path.write_text(json.dumps(manifest, indent=2) + '\n'); path.chmod(0o600)
    print(json.dumps({'archive': str(archive), 'manifest': str(path), 'release': release, 'files': len(files)}))

if __name__ == '__main__':
    p = argparse.ArgumentParser(); p.add_argument('--component', choices=['backend', 'frontend'], required=True)
    p.add_argument('--source', type=Path, required=True); p.add_argument('--commit', required=True); p.add_argument('--output', type=Path, required=True)
    a = p.parse_args(); build(a.component, a.source.resolve(), a.commit, a.output.resolve())
