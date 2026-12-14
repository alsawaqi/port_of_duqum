"""Exercise the real Apache camera policy, including internal URL rewriting.

Uses a disposable static document root and an unused loopback port. No PHP,
application database, production URL or external messaging provider is used.
Run with the same local Apache installation as ApacheUploadAccessTest.py.
"""

from pathlib import Path
import json
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.request
import uuid


root = Path(__file__).resolve().parents[1]
apache = Path("C:/xampp/apache/bin/httpd.exe")
if not apache.is_file():
    raise SystemExit("This HTTP integration check requires C:/xampp/apache/bin/httpd.exe")

out = Path(tempfile.gettempdir()) / ("pod-camera-policy-" + uuid.uuid4().hex)
site = out / "site"
site.mkdir(parents=True)
source = (root / ".htaccess").read_text(encoding="utf-8")

# A normal-table response header emulates one returned by PHP or an upstream
# handler. The deployed rule must replace it instead of returning a duplicate.
injected_header = 'Header set Permissions-Policy "camera=(*), microphone=(*)"\n'
front_controller = """
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^index\\.php(?:/|$) - [L]
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^(.*)$ index.php/$1 [L]
</IfModule>
"""
for app in [site, site / "subapp"]:
    app.mkdir(exist_ok=True)
    (app / "index.php").write_text("ISOLATED STATIC FRONT CONTROLLER", encoding="utf-8")
    (app / ".htaccess").write_text(injected_header + source + front_controller, encoding="utf-8")

with socket.socket() as probe:
    probe.bind(("127.0.0.1", 0))
    port = probe.getsockname()[1]

conf = out / "httpd.conf"
lines = [
    'ServerRoot "C:/xampp/apache"',
    f"Listen 127.0.0.1:{port}",
    f"ServerName localhost:{port}",
    f'PidFile "{(out / "httpd.pid").as_posix()}"',
    f'ErrorLog "{(out / "error.log").as_posix()}"',
    "LogLevel warn",
    "ThreadsPerChild 8",
]
for module in ["authz_core", "authz_host", "access_compat", "mime", "headers", "rewrite", "dir"]:
    lines.append(f"LoadModule {module}_module modules/mod_{module}.so")
lines += [
    'TypesConfig "C:/xampp/apache/conf/mime.types"',
    f'DocumentRoot "{site.as_posix()}"',
    f'<Directory "{site.as_posix()}">',
    "AllowOverride All",
    "Require all granted",
    "Options FollowSymLinks",
    "AcceptPathInfo On",
    "</Directory>",
]
conf.write_text("\n".join(lines) + "\n", encoding="utf-8")
cmd = [str(apache), "-f", str(conf)]
subprocess.run(cmd + ["-t"], check=True, capture_output=True)
proc = subprocess.Popen(
    cmd + ["-X"],
    creationflags=subprocess.CREATE_NO_WINDOW,
    stdout=subprocess.DEVNULL,
    stderr=subprocess.DEVNULL,
)


def request(path, method="GET"):
    req = urllib.request.Request(f"http://127.0.0.1:{port}{path}", method=method)
    try:
        return urllib.request.urlopen(req, timeout=5)
    except urllib.error.HTTPError as error:
        return error


try:
    for attempt in range(50):
        try:
            with request("/index.php") as response:
                assert response.status == 200
                break
        except (OSError, urllib.error.URLError):
            time.sleep(0.1)
    else:
        raise RuntimeError("Isolated Apache did not start")

    cases = {
        "/gate_pass_security_inbox/scan": True,
        "/gate_pass_security_inbox/scan/": True,
        "/gate_pass_security_inbox/scan?phone=1": True,
        "/index.php/gate_pass_security_inbox/scan": True,
        "/index.php/gate_pass_security_inbox/scan/?phone=1": True,
        "/subapp/gate_pass_security_inbox/scan": True,
        "/subapp/gate_pass_security_inbox/scan/?phone=1": True,
        "/subapp/index.php/gate_pass_security_inbox/scan": True,
        "/subapp/index.php/gate_pass_security_inbox/scan?phone=1": True,
        "/index.php": False,
        "/signin": False,
        "/index.php/signin?next=/gate_pass_security_inbox/scan": False,
        "/gate_pass_security_inbox": False,
        "/gate_pass_security_inbox/dashboard": False,
        "/gate_pass_security_inbox/lookup_by_qr": False,
        "/gate_pass_security_inbox/save_scan_action": False,
        "/gate_pass_security_inbox/scan_extra": False,
        "/gate_pass_security_inbox/scan/extra": False,
        "/subapp/index.php/signin": False,
        "/.env": False,
    }
    results = []
    for method in ["GET", "HEAD"]:
        for path, allow_camera in cases.items():
            with request(path, method) as response:
                values = response.headers.get_all("Permissions-Policy") or []
                assert len(values) == 1, f"Duplicate/missing policy for {path}: {values}"
                policy = values[0]
                camera = "camera=(self)" if allow_camera else "camera=()"
                assert camera in policy, f"Wrong camera policy for {path}: {policy}"
                for directive in ["microphone=()", "geolocation=()", "display-capture=()", "usb=()"]:
                    assert directive in policy, f"Lost {directive} for {path}: {policy}"
                assert response.headers.get("X-Content-Type-Options") == "nosniff"
                assert response.headers.get("X-Frame-Options") == "SAMEORIGIN"
                if path == "/.env":
                    assert response.status == 403
                else:
                    assert response.status == 200, f"Rewrite failed for {path}: {response.status}"
                results.append({"method": method, "path": path, "camera": camera})
    print(json.dumps({"passed": len(results), "isolated_port": port, "results": results}))
finally:
    proc.terminate()
    proc.wait(timeout=10)
