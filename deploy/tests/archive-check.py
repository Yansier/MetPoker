"""Check the actual package boundary and that both integrity checks fail closed."""

import hashlib
import json
from pathlib import Path
import runpy
import sys
import tempfile


root = Path(__file__).resolve().parents[1]
installer = runpy.run_path(str(root / 'metpoker'))
package = Path(sys.argv[1])
expected = package.with_suffix('.gz.sha256').read_text().split()[0]

with tempfile.TemporaryDirectory(prefix='metpoker-package-check-') as temporary:
    scratch = Path(temporary)
    extracted = scratch / 'production'
    extracted.mkdir()
    revision = installer['unpack'](package, expected, extracted)
    assert package.name == f'metpoker-{revision}.tar.gz'
    assert installer['manifest'](extracted) == revision
    paths = [entry.relative_to(extracted) for entry in extracted.rglob('*') if entry.is_file()]
    assert {'deploy/templates/gateway.conf', 'deploy/templates/metpoker-gateway.service'} <= {path.as_posix() for path in paths}
    forbidden = {'node_modules', 'tests', 'phpunit', 'var', '.env', '.git'}
    assert not any(forbidden.intersection(path.parts) or path.suffix in {'.sqlite', '.key', '.mpbk', '.log'} for path in paths)
    installed = json.loads((extracted / 'backend/vendor/composer/installed.json').read_text())
    assert installed['dev'] is False
    assert {package['name'] for package in installed['packages']} == {'workerman/coroutine', 'workerman/workerman'}
    try:
        installer['unpack'](package, '0' * 64, scratch / 'wrong-checksum')
    except RuntimeError:
        assert not (scratch / 'wrong-checksum').exists()
    else:
        raise AssertionError('Incorrect archive digest accepted')
    asset = extracted / 'frontend/dist/index.html'
    asset.write_bytes(asset.read_bytes() + b'\n<!-- archive fixture -->\n')
    try:
        installer['manifest'](extracted)
    except RuntimeError:
        pass
    else:
        raise AssertionError('Incorrect file digest accepted')
    print(json.dumps({'revision': revision, 'bytes': package.stat().st_size, 'files': len(paths),
                      'sha256': hashlib.sha256(package.read_bytes()).hexdigest(), 'production_dependencies': 2}))
