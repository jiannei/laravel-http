"""Run the real Guzzle transport against a short-lived, loopback-only fixture."""
import os
import subprocess
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path


class Handler(BaseHTTPRequestHandler):
    def read_body(self):
        return self.rfile.read(int(self.headers['Content-Length']))

    def do_GET(self):
        if self.path != '/download':
            self.send_error(404)
            return
        self.server.downloads += 1
        failed = self.server.downloads == 1
        self.send_response(503 if failed else 200)
        self.end_headers()
        self.wfile.write(b'long failure message' if failed else b'ok')

    def do_POST(self):
        if (self.path != '/json' or self.headers['Authorization'] != 'Bearer test'
                or self.headers['Content-Type'] != 'application/json'
                or self.read_body() != b'{"item":42}'):
            self.send_error(400)
            return
        self.send_response(201)
        self.send_header('Content-Type', 'application/json')
        self.send_header('X-Case', 'json')
        self.end_headers()
        self.wfile.write(b'{"item":42}')

    def do_PUT(self):
        if (self.path != '/stream' or self.headers['Content-Type'] != 'application/octet-stream'
                or self.read_body() != b'bytes\x00'):
            self.send_error(400)
            return
        self.server.attempts += 1
        self.send_response(503 if self.server.attempts == 1 else 204)
        self.end_headers()


if __name__ == '__main__':
    with HTTPServer(('127.0.0.1', 0), Handler) as server:
        server.attempts = 0
        server.downloads = 0
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            subprocess.run(
                [os.environ.get('PHP_BINARY', 'php'), str(Path(__file__).with_suffix('.php'))],
                env=dict(os.environ, LARAVEL_HTTP_TEST_URL=f'http://127.0.0.1:{server.server_port}'),
                timeout=15, check=True,
            )
            if server.attempts != 2 or server.downloads != 2:
                raise RuntimeError('Expected two PUT and two GET attempts')
        finally:
            server.shutdown()
            thread.join()
