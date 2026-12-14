#!/usr/bin/env python3
"""Send a code-only release using private CI settings and a restricted SSH key."""
import argparse
import hashlib
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import tarfile
import tempfile

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--component', choices=['backend', 'frontend'], required=True)
    parser.add_argument('--package', type=Path, required=True)
    args = parser.parse_args()
    if os.environ.get('GITHUB_REF') != 'refs/heads/main':
        raise RuntimeError('Deployment is restricted to main.')
    commit = os.environ.get('GITHUB_SHA', '')
    if not re.fullmatch(r'[0-9a-f]{40}', commit):
        raise RuntimeError('Full commit identity required.')
    host = str(ipaddress.ip_address(os.environ['VPS_HOST'].strip()))
    if not ipaddress.ip_address(host).is_global:
        raise RuntimeError('The deployment host must be a public address.')
    package = json.loads(args.package.read_text())
    archive = Path(package['archive'])
    manifest = Path(package['manifest'])
    if archive.is_symlink() or manifest.is_symlink() or not archive.is_file() or not manifest.is_file():
        raise RuntimeError('Regular release archive and manifest files are required.')
    data = json.loads(manifest.read_text())
    if data.get('component') != args.component or data.get('commit') != commit:
        raise RuntimeError('Release identity differs from main.')
    with archive.open('rb') as stream:
        if hashlib.file_digest(stream, 'sha256').hexdigest() != data.get('archive_sha256'):
            raise RuntimeError('Release archive checksum differs from its manifest.')
    with tempfile.TemporaryDirectory(prefix='mosh-ssh-') as temporary:
        work = Path(temporary)
        key, known = work / 'key', work / 'known_hosts'
        key.write_text(os.environ.pop('VPS_DEPLOY_KEY').rstrip() + '\n')
        known.write_text(os.environ.pop('VPS_KNOWN_HOSTS').rstrip() + '\n')
        key.chmod(0o600)
        known.chmod(0o600)
        bundle = work / 'upload.tar.gz'
        with tarfile.open(bundle, 'w:gz') as tar:
            for source, name in ((archive, 'release.tar.gz'), (manifest, 'manifest.json')):
                info = tar.gettarinfo(str(source), arcname=name)
                info.mode = 0o600
                info.uid = info.gid = 0
                info.uname = info.gname = ''
                with source.open('rb') as stream:
                    tar.addfile(info, stream)
        with bundle.open('rb') as stream:
            digest = hashlib.file_digest(stream, 'sha256').hexdigest()
        with bundle.open('rb') as stream:
            result = subprocess.run([
                'ssh', '-T', '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes',
                '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' + str(known),
                '-o', 'ConnectTimeout=15', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=4',
                '-i', str(key), 'deploy@' + host, 'deploy ' + commit + ' ' + digest],
                stdin=stream, capture_output=True, text=True, timeout=1000)
        # Do not publish SSH diagnostics, host addresses, private keys or raw app output.
        expected = ('READY: ' + args.component + ' ' + commit[:12]
                    + ' deployed; app/API/ERP, authentication, CORS and TLS healthy. Database, private settings, workers and Windows unchanged.')
        repeated = 'READY: requested release is already selected and healthy.'
        safe = any(line in (expected, repeated) for line in result.stdout.splitlines())
        if result.returncode or not safe:
            raise RuntimeError('Deployment did not complete. The previous release is retained on validation failure; ask the deployment maintainer to inspect the private result.')
        # Emit our own fixed result, never raw remote stdout (even a READY-prefixed line).
        print('READY: ' + args.component + ' main ' + commit[:12] + ' is deployed and healthy.')

if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        raise SystemExit(str(error) if type(error) is RuntimeError else 'Deployment stopped; private details suppressed.')
