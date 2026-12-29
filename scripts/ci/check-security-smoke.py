#!/usr/bin/env python3
"""Run selected synthetic session/access/bridge tests; never use a real database."""
import base64
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET

EXPECTED = {
    'AccountAccessTest': 7,
    'SalesBoardTest': 10,
    'SalesStationeryTest': 6,
    'PersistentAccountSessionTest': 3,
    'BackgroundNotificationSessionTest': 3,
    'BootstrapScopeTest': 1,
    'TaskConversationAttachmentsTest': 4,
    'WebPushSubscriptionTest': 6,
    'WebPushWorkerTest': 2,
    'ZktecoIntegrationTest': 6,
}


def main():
    repo = Path.cwd()
    if any(path.name not in ('.env.example', '.env.testing.example') for path in repo.glob('.env*')):
        raise RuntimeError('Run this check only in a clean CI checkout without environment files.')
    if (repo / 'bootstrap/cache/config.php').exists():
        raise RuntimeError('Cached application settings must not be present in the CI checkout.')
    for name in EXPECTED:
        if not (repo / 'tests/Feature' / (name + '.php')).is_file():
            raise RuntimeError('A required smoke test file is missing: ' + name)
    env = os.environ.copy()
    env.update({
        'APP_ENV': 'testing',
        'APP_KEY': 'base64:' + base64.b64encode(os.urandom(32)).decode(),
        'APP_URL': 'http://localhost',
        'DB_CONNECTION': 'sqlite',
        'DB_DATABASE': ':memory:',
        'DB_URL': '',
        'CACHE_STORE': 'array',
        'SESSION_DRIVER': 'array',
        'MAIL_MAILER': 'array',
        'MOSH_DEMO_DATA': 'false',
        'BCRYPT_ROUNDS': '4',
    })
    with tempfile.TemporaryDirectory(prefix='mosh-ci-tests-') as temporary:
        report = Path(temporary) / 'junit.xml'
        run = subprocess.run([
            'php', 'vendor/bin/phpunit', '--no-progress',
            '--filter', '(' + '|'.join(EXPECTED) + ')', '--log-junit', str(report),
        ], env=env, capture_output=True, timeout=240)
        if not report.is_file():
            raise RuntimeError('PHPUnit did not produce its report. Run the selected test classes locally for details.')
        root = ET.parse(report).getroot()
        counts = {name: 0 for name in EXPECTED}
        failed = 0
        skipped = 0
        for test in root.iter('testcase'):
            name = test.attrib.get('class', test.attrib.get('classname', '')).split('\\')[-1]
            if name in counts:
                counts[name] += 1
            failed += test.find('failure') is not None or test.find('error') is not None
            skipped += test.find('skipped') is not None
        if any(counts[name] < expected for name, expected in EXPECTED.items()):
            raise RuntimeError('Required smoke test coverage decreased. Review removed or renamed tests.')
        print(json.dumps({'selected_tests': sum(counts.values()), 'failures_or_errors': failed, 'skipped': skipped, 'database': 'synthetic SQLite memory'}))
        if run.returncode or failed or skipped:
            raise RuntimeError('Selected smoke tests failed; full output was kept out of public CI logs. Run these classes locally for details.')


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        print('CHECK FAILED: ' + str(error), file=sys.stderr)
        raise SystemExit(1)
