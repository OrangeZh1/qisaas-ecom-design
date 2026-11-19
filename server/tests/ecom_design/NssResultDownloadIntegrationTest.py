"""Run with python server/tests/ecom_design/NssResultDownloadIntegrationTest.py.

Uses Python's standard library and the selected PHP CLI (PHP_TEST_BINARY or php).
All certificates, servers and downloaded data belong to an OS temporary directory.
"""
import base64
import hashlib
import json
import os
from pathlib import Path
import shutil
import ssl
import subprocess
import tempfile
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit

PHP = os.environ.get("PHP_TEST_BINARY") or shutil.which("php")
SERVER_ROOT = Path(__file__).resolve().parents[2]
IMAGE = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z8e0AAAAASUVORK5CYII="
) + bytes(2048)

CERTIFICATE_SCRIPT = r"""<?php
$dir = $argv[1];
$options = ['config' => $dir . '/openssl.cnf', 'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
function issueFixtureCertificate($name, $profile, $serial, $ca, $caKey, $options) {
    $key = openssl_pkey_new($options);
    if (!$key) throw new RuntimeException('Fixture key generation failed');
    $csr = openssl_csr_new(['commonName' => $name], $key, $options);
    $certificate = openssl_csr_sign($csr, $ca, $caKey ?? $key, 2,
        array_merge($options, ['x509_extensions' => $profile]), $serial);
    if (!$certificate) throw new RuntimeException('Fixture certificate generation failed');
    openssl_x509_export($certificate, $pem);
    return [$key, $certificate, $pem];
}
[$caKey, $ca, $caPem] = issueFixtureCertificate('Fixture CA', 'ca_cert', 1, null, null, $options);
[$key, $certificate, $pem] = issueFixtureCertificate('probe.invalid', 'server_cert', 2, $ca, $caKey, $options);
[, , $otherCa] = issueFixtureCertificate('Unrelated CA', 'ca_cert', 3, null, null, $options);
openssl_pkey_export($key, $privateKey, null, $options);
file_put_contents($dir . '/ca.pem', $caPem);
file_put_contents($dir . '/other-ca.pem', $otherCa);
file_put_contents($dir . '/server.pem', $pem . $caPem);
file_put_contents($dir . '/server.key', $privateKey);
"""
CLIENT_SCRIPT = r"""<?php
require $argv[1] . '/app/ecom_design/service/ResultPersistenceService.php';
$method = new ReflectionMethod(
    \app\ecom_design\service\ResultPersistenceService::class, 'downloadNssResultWithOpenSsl'
);
$method->setAccessible(true);
// The production caller obtains this target from OutboundUrlGuard. This fixture
// exercises TLS and HTTP against a local server without changing DNS or hosts.
$target = ['scheme' => $argv[7], 'host' => $argv[3],
    'port' => (int)$argv[2], 'addresses' => ['127.0.0.1']];
try {
    $result = $method->invoke(null, 'https://' . $argv[3] . ':' . $argv[2] . $argv[4],
        $target, $argv[5], (int)$argv[6]);
    echo json_encode(['ok' => true, 'http' => $result[0], 'mime' => $result[1],
        'sha256' => hash_file('sha256', $argv[5]), 'bytes' => filesize($argv[5])]);
} catch (Throwable $error) {
    echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
}
"""


class FixtureHandler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def handle(self):
        try:
            super().handle()
        except (ConnectionResetError, BrokenPipeError, ssl.SSLEOFError):
            # Rejected certificates and size limits can close the client early.
            pass

    def log_message(self, *args):
        pass

    def do_GET(self):
        self.server.hits.append((self.path, self.headers.get("Host")))
        route = urlsplit(self.path).path
        if route == "/redirect":
            self.send_response(302)
            self.send_header("Location", "https://127.0.0.1/private")
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        self.send_response(200)
        self.send_header("Content-Type", "image/png; charset=binary")
        if route == "/chunked":
            self.send_header("Transfer-Encoding", "chunked")
            self.end_headers()
            self.wfile.write(f"{len(IMAGE):x}\r\n".encode() + IMAGE + b"\r\n0\r\n\r\n")
        elif route == "/truncated":
            self.send_header("Content-Length", str(len(IMAGE) + 100))
            self.end_headers()
            self.wfile.write(IMAGE)
            self.close_connection = True
        else:
            self.send_header("Content-Length", str(len(IMAGE)))
            self.end_headers()
            self.wfile.write(IMAGE)


class NssResultDownloadIntegrationTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        if not PHP:
            raise RuntimeError("PHP CLI with openssl is required")
        cls.temporary = tempfile.TemporaryDirectory(prefix="ecom-nss-download-")
        cls.addClassCleanup(cls.temporary.cleanup)
        cls.directory = Path(cls.temporary.name)
        (cls.directory / "openssl.cnf").write_text(
            "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=probe.invalid\n"
            "[ca_cert]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n"
            "[server_cert]\nbasicConstraints=critical,CA:FALSE\n"
            "keyUsage=critical,digitalSignature\nextendedKeyUsage=serverAuth\n"
            "subjectAltName=DNS:probe.invalid\n",
            encoding="utf-8",
        )
        (cls.directory / "certificates.php").write_text(CERTIFICATE_SCRIPT, encoding="utf-8")
        (cls.directory / "client.php").write_text(CLIENT_SCRIPT, encoding="utf-8")
        subprocess.run(
            [PHP, str(cls.directory / "certificates.php"), str(cls.directory)],
            check=True, capture_output=True, timeout=30,
        )
        os.chmod(cls.directory / "server.key", 0o600)
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), FixtureHandler)
        cls.server.hits = []
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.load_cert_chain(cls.directory / "server.pem", cls.directory / "server.key")
        cls.server.socket = context.wrap_socket(cls.server.socket, server_side=True)
        cls.thread = threading.Thread(target=cls.server.serve_forever, daemon=True)
        cls.thread.start()
        cls.addClassCleanup(cls.stop_server)
        cls.port = cls.server.server_address[1]

    @classmethod
    def stop_server(cls):
        cls.server.shutdown()
        cls.server.server_close()
        cls.thread.join(timeout=5)

    def probe(self, route, limit=8192, host="probe.invalid", ca="ca.pem", scheme="https"):
        result = subprocess.run(
            [PHP, "-d", "openssl.cafile=" + str(self.directory / ca),
             "-d", "allow_url_fopen=1", str(self.directory / "client.php"),
             str(SERVER_ROOT), str(self.port), host, route,
             str(self.directory / "download.bin"), str(limit), scheme],
            check=True, capture_output=True, text=True, timeout=25,
        )
        return json.loads(result.stdout)

    def test_signing_only_certificate_preserves_binary_host_and_query(self):
        result = self.probe("/image?source=fixture")
        self.assertEqual(result, {
            "ok": True, "http": 200, "mime": "image/png", "bytes": len(IMAGE),
            "sha256": hashlib.sha256(IMAGE).hexdigest(),
        })
        self.assertEqual(self.server.hits[-1], (
            "/image?source=fixture", "probe.invalid:" + str(self.port),
        ))

    def test_redirect_is_rejected_without_visiting_destination(self):
        before = len(self.server.hits)
        result = self.probe("/redirect")
        self.assertFalse(result["ok"])
        self.assertIn("302", result["error"])
        self.assertEqual(len(self.server.hits), before + 1)

    def test_size_limits_with_declared_and_chunked_lengths(self):
        for route in ["/image", "/chunked"]:
            with self.subTest(route=route):
                result = self.probe(route, limit=1024)
                self.assertFalse(result["ok"])
                self.assertIn("大小限制", result["error"])

    def test_truncated_response_is_rejected(self):
        result = self.probe("/truncated")
        self.assertFalse(result["ok"])
        self.assertIn("不完整", result["error"])

    def test_hostname_mismatch_is_rejected_without_leaking_query(self):
        before = len(self.server.hits)
        result = self.probe("/image?token=fixture-secret", host="wrong.invalid")
        self.assertFalse(result["ok"])
        self.assertNotIn("fixture-secret", result["error"])
        self.assertEqual(len(self.server.hits), before)

    def test_untrusted_ca_is_rejected(self):
        before = len(self.server.hits)
        self.assertFalse(self.probe("/image", ca="other-ca.pem")["ok"])
        self.assertEqual(len(self.server.hits), before)

    def test_http_target_is_rejected(self):
        before = len(self.server.hits)
        self.assertFalse(self.probe("/image", scheme="http")["ok"])
        self.assertEqual(len(self.server.hits), before)


if __name__ == "__main__":
    unittest.main(verbosity=2)
