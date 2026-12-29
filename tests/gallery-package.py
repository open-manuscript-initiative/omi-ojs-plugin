"""Validate the exact archive pair used in CI and for publication."""
from pathlib import Path, PurePosixPath
import hashlib
import os
import re
import subprocess
import sys
import tarfile
import tempfile
import xml.etree.ElementTree as ET
import zipfile

root = Path(__file__).resolve().parents[1]
dist = Path(sys.argv[1]).resolve()
version = ET.parse(root / 'version.xml').findtext('release')
product = 'studioIntegration'
package = f'{product}-ojs-3.5-v{version[:-2]}'
blocked = {'tests', 'test', 'scripts', 'node_modules', 'demo', 'demos', 'examples', 'vendor', 'dist'}


def check(condition, message):
    if not condition:
        raise ValueError(message)


def verify_name(name):
    parts = PurePosixPath(name).parts
    check(parts and parts[0] == product and not any(
        p.startswith('.') or p.lower() in blocked for p in parts
    ), f'Unexpected archive path: {name}')


for bad in ['tests/check.php', 'tests/data.json', 'node_modules/x', '.git/config', 'scripts/release.cjs', 'demos/a']:
    try:
        verify_name(f'{product}/{bad}')
    except ValueError:
        continue
    raise ValueError('Unsafe fixture was accepted')

tar = dist / (package + '.tar.gz')
zip_path = dist / (package + '.zip')
with tarfile.open(tar, 'r:gz') as archive:
    names = set()
    payload = {}
    for member in archive:
        verify_name(member.name)
        check(member.name not in names and (member.isfile() or member.isdir()), member.name)
        names.add(member.name)
        if member.isfile():
            payload[member.name] = archive.extractfile(member).read()
with zipfile.ZipFile(zip_path) as archive:
    check(len(archive.namelist()) == len(payload) and set(archive.namelist()) == set(payload), 'ZIP inventory differs')
    for member in archive.infolist():
        check((member.external_attr >> 16) == 0o100644 and archive.read(member) == payload[member.filename], member.filename)

for filename, digest in [('SHA256SUMS.txt', hashlib.sha256),
                         ('MD5SUMS.txt', lambda data: hashlib.md5(data, usedforsecurity=False))]:
    expected = ''.join(digest(p.read_bytes()).hexdigest() + '  ' + p.name + '\n' for p in [zip_path, tar])
    check((dist / filename).read_text() == expected, filename)
xml = ET.fromstring(payload[product + '/version.xml'])
check(xml.findtext('application') == product and xml.findtext('type') == 'plugins.generic'
      and xml.findtext('class') == 'StudioIntegrationPlugin'
      and re.fullmatch(r'\d+\.\d+\.\d+\.0', version) and xml.findtext('release') == version, 'PKP metadata')
for path in ['LICENSE', 'README.md', 'SECURITY.md', 'AI-DECLARATION.md', 'install.xml', 'upgrade.xml']:
    check(payload.get(product + '/' + path), 'Missing ' + path)
manifest = payload.pop(product + '/PACKAGE-CONTENTS.sha256').decode()
check(manifest == ''.join(hashlib.sha256(data).hexdigest() + '  ' + path.split('/', 1)[1] + '\n'
                          for path, data in sorted(payload.items())), 'Manifest mismatch')
for name, data in payload.items():
    check(data == (root / name.split('/', 1)[1]).read_bytes(), 'Changed file ' + name)
for php in [*root.glob('*.php'), *root.glob('classes/**/*.php')]:
    check(product + '/' + php.relative_to(root).as_posix() in payload, 'Missing PHP source ' + str(php))
for controller in root.glob('StudioIntegration*Controller.php'):
    check("'version' => '" + version[:-2] + "'" in controller.read_text(), 'API version mismatch')
with tempfile.TemporaryDirectory() as tmp:
    with zipfile.ZipFile(zip_path) as archive:
        archive.extractall(tmp)
    env = dict(os.environ, OMI_PACKAGE_ROOT=str(Path(tmp) / product))
    for test in ['package-integrity.php', 'plugin-class-loading.php']:
        subprocess.run(['php', str(root / 'tests' / test)], env=env, check=True)
print(f'Validated {package}, {len(payload)} files plus manifest, identical ZIP and TAR payloads')
