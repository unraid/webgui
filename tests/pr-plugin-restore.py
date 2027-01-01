#!/usr/bin/env python3
"""Run generated PR test plugins through install, reboot, update and removal.

The plugin scripts use absolute paths, so the checks run as root in a
disposable container. Only Docker is needed on the host.
"""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import xml.etree.ElementTree as ET

REPO = Path(__file__).resolve().parents[1]
BOOT = Path('/boot/config/plugins')
STATE = Path('/var/local/webgui-pr')
GUI = 'usr/local/emhttp/plugins/demo'
LINES = [f'line {n}' for n in range(1, 41)]
# The tag has the plain file. The release has one more block, as a real release can.
TAG = '\n'.join(LINES) + '\n'
RELEASE = '\n'.join(LINES[:5] + ['release only 1', 'release only 2'] + LINES[5:]) + '\n'


def edit(text, line, new):
    assert f'{line}\n' in text
    return text.replace(f'{line}\n', f'{new}\n')


def ship(files):
    """Boot: RAM holds only the files that the release ships."""
    shutil.rmtree('/' + GUI, ignore_errors=True)
    shutil.rmtree(STATE, ignore_errors=True)
    for name, (content, mode) in files.items():
        path = Path('/', GUI, name)
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content if isinstance(content, bytes) else content.encode())
        path.chmod(mode)


def live():
    return {str(p.relative_to('/' + GUI)): (p.read_bytes(), p.stat().st_mode & 0o777)
            for p in Path('/', GUI).rglob('*') if p.is_file()}


def expected(files):
    return {n: (c if isinstance(c, bytes) else c.encode(), m) for n, (c, m) in files.items()}


def build(pr, text=None, binary=None, modes=None):
    """Create the payload as pr-plugin-build.yml does, then the real .plg."""
    work = Path(f'/work/{pr}')
    shutil.rmtree(work, ignore_errors=True)
    (work / 'build').mkdir(parents=True)
    for side, index in (('old', 0), ('new', 1)):
        (work / side).mkdir()
        for name, versions in (text or {}).items():
            if versions[index] is not None:
                path = work / side / GUI / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_text(versions[index])
    diff = subprocess.run(['diff', '-ruN', 'old', 'new'], cwd=work, capture_output=True, text=True)
    if text:
        (work / 'build/pr.patch').write_text(diff.stdout)
    (work / 'build/text_files.txt').write_text(''.join(f'{GUI}/{n}\n' for n in text or {}))
    (work / 'build/binary_files.txt').write_text(''.join(f'{GUI}/{n}\n' for n in binary or {}))
    (work / 'build/modes.txt').write_text(''.join(f'{m:o} {GUI}/{n}\n' for n, m in (modes or {}).items()))
    for name, content in (binary or {}).items():
        path = work / 'build/binary' / GUI / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_bytes(content)
    with tarfile.open(work / 'pr.tar.gz', 'w:gz') as archive:
        archive.add(work / 'build', '.')
    subprocess.run(['bash', REPO / '.github/scripts/generate-pr-plugin.sh', '2027.01.01.0000', str(pr), 'abc1234',
                    'pr.tar.gz', 'pr.tar.gz', 'https://example.test/pr.tar.gz', 'https://example.test/pr.plg'],
                   cwd=work, check=True, capture_output=True)


def run(pr, method, refused=False):
    """Do what Unraid's plugin manager does with the .plg, and return its output."""
    output = ''
    for element in ET.parse(f'/work/{pr}/webgui-pr-{pr}.plg').getroot().iter('FILE'):
        if element.get('Method', 'install') != method:
            continue
        if element.get('Name') and element.find('URL') is not None:
            Path(element.get('Name')).parent.mkdir(parents=True, exist_ok=True)
            shutil.copy(f'/work/{pr}/pr.tar.gz', element.get('Name'))
        elif element.get('Run'):
            result = subprocess.run(['/bin/bash'], input=element.find('INLINE').text, text=True, capture_output=True)
            output += result.stdout + result.stderr
            if result.returncode:
                if not refused:
                    sys.exit(f'FAIL {method} of plugin {pr}\n{output}')
                return output
    if refused:
        sys.exit(f'FAIL {method} of plugin {pr} was not refused\n{output}')
    return output


def check(name, actual, wanted):
    if actual != wanted:
        sys.exit(f'FAIL {name}\n got: {actual}\nwant: {wanted}')
    print(f'ok   {name}')


def reset():
    shutil.rmtree(BOOT, ignore_errors=True)
    BOOT.mkdir(parents=True)


def inside():
    stock = {'a.js': (RELEASE, 0o644), 'run': ('#!/bin/sh\n' + TAG, 0o755), 'gone.php': ('old\n', 0o644), 'logo.png': (b'\0one', 0o644)}
    text = {'a.js': (TAG, edit(TAG, 'line 20', 'PR one')), 'run': ('#!/bin/sh\n' + TAG, '#!/bin/sh\n' + edit(TAG, 'line 9', 'PR run')),
            'new/added.php': (None, 'added\n'), 'gone.php': ('old\n', None)}
    patched = {'a.js': (edit(RELEASE, 'line 20', 'PR one'), 0o644), 'run': ('#!/bin/sh\n' + edit(TAG, 'line 9', 'PR run'), 0o755),
               'new/added.php': ('added\n', 0o644), 'logo.png': (b'\0two', 0o644)}
    build(1, text, {'logo.png': b'\0two'}, {'a.js': 0o644, 'run': 0o755, 'new/added.php': 0o644, 'logo.png': 0o644})

    reset(); ship(stock); run(1, 'install')
    check('install keeps release-only code', live(), expected(patched))
    run(1, 'remove')
    check('removal restores the release files', live(), expected(stock))
    check('removal leaves no saved copies', [p for p in STATE.rglob('*') if p.is_file()], [])

    run(1, 'install'); ship(stock); run(1, 'install')
    check('reboot keeps release-only code', live(), expected(patched))
    run(1, 'install')
    check('reinstall changes nothing', live(), expected(patched))
    run(1, 'remove')
    check('removal after a reboot restores the release files', live(), expected(stock))

    upgraded = {**stock, 'a.js': (edit(RELEASE, 'line 35', 'next release'), 0o644), 'logo.png': (b'\0three', 0o644)}
    run(1, 'install'); ship(upgraded); run(1, 'install'); run(1, 'remove')
    check('removal after an upgrade restores the new release', live(), expected(upgraded))

    ship(stock); run(1, 'install')
    build(1, {'a.js': (TAG, edit(TAG, 'line 21', 'PR one v2'))}, modes={'a.js': 0o644}); run(1, 'install')
    check('update restores files it no longer changes', live(), expected({**stock, 'a.js': (edit(RELEASE, 'line 21', 'PR one v2'), 0o644)}))

    build(2, {'a.js': (TAG, edit(TAG, 'line 33', 'PR two')), 'two.php': (None, 'two\n'), 'run': text['run']}, modes={'run': 0o755, 'two.php': 0o600})
    only_two = {**stock, 'a.js': (edit(RELEASE, 'line 33', 'PR two'), 0o644), 'two.php': ('two\n', 0o600), 'run': patched['run']}
    only_one = {**stock, 'a.js': (edit(RELEASE, 'line 21', 'PR one v2'), 0o644)}
    run(2, 'install')
    both = {**only_two, 'a.js': (edit(edit(RELEASE, 'line 21', 'PR one v2'), 'line 33', 'PR two'), 0o644)}
    check('two plugins share a file', live(), expected(both))
    output = run(1, 'remove')
    check('removing the first keeps the second', live(), expected(only_two))
    check('removing the first gives no warning', 'Warning' in output, False)
    run(1, 'install'); run(2, 'remove')
    check('removing the second keeps the first', live(), expected(only_one))
    run(2, 'install'); ship(stock); run(1, 'install')
    check('boot does not apply a plugin before its turn', live(), expected(only_one))
    run(2, 'install'); run(2, 'remove'); run(1, 'remove')
    check('removing both restores the release files', live(), expected(stock))

    build(3, {'a.js': (edit(TAG, 'line 20', 'other base'), edit(TAG, 'line 20', 'conflict'))})
    check('a conflicting plugin is refused', 'do not apply cleanly' in run(3, 'install', refused=True), True)
    check('a refused plugin changes nothing', live(), expected(stock))
    run(3, 'remove')
    check('removing a refused plugin changes nothing', live(), expected(stock))

    # A directory in the way makes the copy fail, as a full RAM disk would.
    (STATE / 'copying' / 'run').mkdir(parents=True)
    Path(STATE, 'copying', 'a.js').mkdir()
    check('a failed save stops the install', 'could not save' in run(1, 'install', refused=True), True)
    check('a failed save changes nothing', live(), expected(stock))

    # A plugin from before this change: originals from the tag, binary backup on the flash drive.
    reset(); ship(stock); build(1, text, {'logo.png': b'\0two'}, {'run': 0o755})
    old = BOOT / 'webgui-pr-1'
    (old / 'backups').mkdir(parents=True)
    shutil.copytree('/work/1/old', old / 'orig')
    shutil.copy('/work/1/build/text_files.txt', old)
    shutil.copy('/work/1/build/pr.patch', old / 'applied.patch')
    (old / 'backups/logo').write_bytes(b'\0one')
    (old / 'installed_files.txt').write_text(f'/{GUI}/logo.png|{old}/backups/logo\n')
    subprocess.run(['patch', '-p1', '-d', '/', '--no-backup-if-mismatch', '-i', '/work/1/build/pr.patch'], check=True, capture_output=True)
    Path('/', GUI, 'logo.png').write_bytes(b'\0two')
    run(1, 'install')
    check('updating an older build keeps release-only code', live()['a.js'], expected(patched)['a.js'])
    run(1, 'remove')
    check('removal after that update restores the release files', live(), expected(stock))
    print('PR plugin restore regressions passed.')


if __name__ == '__main__':
    if os.environ.get('PR_PLUGIN_TEST_CONTAINER'):
        inside()
    else:
        sys.exit(subprocess.run(['docker', 'run', '--rm', '-e', 'PR_PLUGIN_TEST_CONTAINER=1', '-v', f'{REPO}:/repo:ro', 'alpine:3.20', 'sh', '-c',
                                 'apk add -q --no-cache bash coreutils diffutils patch python3 && python3 /repo/tests/pr-plugin-restore.py']).returncode)
