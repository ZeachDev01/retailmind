"""Exercise the shipped checkout rules without using the installed Apache configuration."""
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.request import urlopen


repo = Path(__file__).resolve().parents[3]
httpd = Path(os.environ.get('HTTPD_BINARY', 'C:/xampp/apache/bin/httpd.exe')).resolve()
with tempfile.TemporaryDirectory(prefix='rm-apache-') as directory:
    root = Path(directory)
    checkout = root / 'checkout'
    checkout.mkdir()
    shutil.copyfile(repo / '.htaccess', checkout / '.htaccess')
    private = ['.scratch/capture.png', '.worktrees/branch/marker.txt', 'output/debug.json',
               'outputs/report.pdf', 'tmp/report.pdf', 'node_modules/package/README.md', 'docs/setup.md']
    public = ['src/frontend/assets/css/style.css', 'src/frontend/sw.js']
    for name in private + public:
        target = checkout / name
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text('fixture', encoding='utf-8')

    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    config = root / 'httpd.conf'
    config.write_text(f'''ServerRoot "{httpd.parent.parent.as_posix()}"
Listen 127.0.0.1:{port}
ServerName localhost
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule rewrite_module modules/mod_rewrite.so
PidFile "{(root / 'apache.pid').as_posix()}"
ErrorLog "{(root / 'apache.log').as_posix()}"
DocumentRoot "{checkout.as_posix()}"
<Directory "{checkout.as_posix()}">
    Options FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
''', encoding='utf-8')

    def status(name):
        try:
            with urlopen(f'http://127.0.0.1:{port}/{name}', timeout=1) as response:
                return response.status
        except HTTPError as error:
            return error.code

    process = subprocess.Popen([str(httpd), '-f', str(config), '-X'], stdout=subprocess.DEVNULL,
                               stderr=subprocess.DEVNULL)
    try:
        for attempt in range(50):
            try:
                assert status(public[0]) == 200, 'Public assets must remain accessible'
                break
            except URLError:
                if process.poll() is not None or attempt == 49:
                    raise RuntimeError((root / 'apache.log').read_text(errors='replace'))
                time.sleep(.1)
        assert status('sw.js') == 200, 'Public Service Worker rewrite must remain accessible'
        for name in private + ['TMP/report.pdf']:
            assert status(name) == 403, f'Development artifact must be denied: {name}'
    finally:
        process.terminate()
        process.wait(timeout=5)
print('Apache public root: passed')
