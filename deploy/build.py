#!/usr/bin/env python3
"""Build a production archive from an immutable Git commit in a disposable directory."""

import argparse
import gzip
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile


ROOT = Path(__file__).resolve().parents[1]
PACKAGE_PATHS = ('backend/bin', 'backend/public', 'backend/src', 'backend/vendor',
                 'backend/composer.json', 'backend/composer.lock', 'database/migrations',
                 'frontend/dist', 'deploy/metpoker', 'deploy/templates',
                 'docs/DEPLOYMENT_QUICKSTART.md', 'docs/OPERATIONS.md')


def run(*args, cwd=ROOT, capture=False):
    executable = shutil.which(args[0])
    if executable is None:
        raise RuntimeError(f'找不到构建命令 {args[0]}')
    return subprocess.run([executable, *args[1:]], cwd=cwd, check=True,
                          capture_output=capture).stdout


def archive(source, output, revision, epoch):
    files = sorted(path for path in source.rglob('*') if path.is_file())
    manifest = {path.relative_to(source).as_posix(): hashlib.sha256(path.read_bytes()).hexdigest()
                for path in files}
    (source / 'manifest.json').write_text(json.dumps(manifest, sort_keys=True) + '\n', encoding='utf-8')
    with output.open('xb') as stream, gzip.GzipFile(filename='', mode='wb', fileobj=stream, mtime=0) as zipped:
        with tarfile.open(fileobj=zipped, mode='w', format=tarfile.USTAR_FORMAT) as package:
            for path in sorted(source.rglob('*')):
                name = path.relative_to(source).as_posix()
                info = package.gettarinfo(str(path), f'metpoker-{revision}/{name}')
                info.uid = info.gid = 0
                info.uname = info.gname = 'root'
                info.mtime = epoch
                info.mode = 0o755 if path.is_dir() or name == 'deploy/metpoker' else 0o644
                if path.is_file():
                    with path.open('rb') as contents:
                        package.addfile(info, contents)
                else:
                    package.addfile(info)


def main():
    if sys.version_info < (3, 12):
        raise RuntimeError('构建环境需要 Python 3.12 或更新版本。')
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--out', type=Path, default=ROOT / 'var' / 'releases')
    args = parser.parse_args()
    revision = run('git', 'rev-parse', '--verify', '--end-of-options', args.ref + '^{commit}', capture=True).decode().strip()
    epoch = int(run('git', 'show', '-s', '--format=%ct', revision, capture=True))
    args.out.mkdir(parents=True, exist_ok=True)
    output = args.out / f'metpoker-{revision}.tar.gz'
    checksum = output.with_suffix(output.suffix + '.sha256')
    if output.exists() or checksum.exists():
        raise RuntimeError('同名产物已存在，请选择另一输出目录。')
    with tempfile.TemporaryDirectory(prefix='metpoker-build-') as temporary:
        source = Path(temporary) / 'source'
        source.mkdir()
        git_archive = Path(temporary) / 'source.tar'
        git_archive.write_bytes(run('git', 'archive', '--format=tar', revision, capture=True))
        with tarfile.open(git_archive) as contents:
            contents.extractall(source, filter='data')
        run('npm', 'ci', cwd=source / 'frontend')
        run('npm', 'run', 'build', cwd=source / 'frontend')
        run('composer', 'validate', '--strict', '--check-lock', cwd=source / 'backend')
        run('composer', 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--classmap-authoritative', cwd=source / 'backend')
        run('composer', 'check-platform-reqs', '--no-dev', cwd=source / 'backend')
        staged = Path(temporary) / 'package'
        for entry in PACKAGE_PATHS:
            target = staged / entry
            target.parent.mkdir(parents=True, exist_ok=True)
            if (source / entry).is_dir():
                shutil.copytree(source / entry, target, ignore=shutil.ignore_patterns('.git', '.github', 'tests', 'Tests', 'test'))
            else:
                shutil.copyfile(source / entry, target)
        (staged / 'version.json').write_text(json.dumps({'format': 1, 'git': revision}, sort_keys=True) + '\n', encoding='utf-8')
        with tempfile.TemporaryDirectory(prefix='.metpoker-', dir=args.out) as pending:
            packed = Path(pending) / output.name
            archive(staged, packed, revision, epoch)
            digest = hashlib.sha256(packed.read_bytes()).hexdigest()
            os.link(packed, output)
        with checksum.open('x', encoding='ascii', newline='\n') as stream:
            stream.write(f'{digest}  {output.name}\n')
    print(f'{digest}  {output}')


if __name__ == '__main__':
    main()
