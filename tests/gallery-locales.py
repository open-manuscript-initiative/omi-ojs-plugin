"""Check the plugins' single-line gettext keys against PHP and Smarty references."""
from pathlib import Path
import re

root = Path(__file__).resolve().parents[1]
used = set()
for path in [*root.glob('*.php'), *root.glob('classes/**/*.php'), *root.glob('templates/*.tpl')]:
    used.update(re.findall(r"""['"](plugins\.generic\.studioIntegration\.[\w.]+)['"]""", path.read_text()))
if not used:
    raise ValueError('No localized strings found')
for lang in ['en', 'hu', 'de']:
    po = (root / 'locale' / lang / 'locale.po').read_text()
    keys = re.findall(r'^msgid "([^"]+)"', po, re.M)
    translated = set(re.findall(r'^msgid "([^"]+)"\nmsgstr ".+"', po, re.M))
    if len(keys) != len(set(keys)) or used - translated:
        raise ValueError(f'{lang}: duplicate keys or missing translations {used - translated}')
print(f'{len(used)} translated keys checked in en, hu and de')
