"""Bridge a synthetic local HTTP exchange into the Laravel feature-test kernel over pipes."""
import json
import sqlite3
import tempfile
import threading
from contextlib import closing
from datetime import datetime
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import sync


class Relay(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length'])).decode()
        assert self.headers['Authorization'] == 'Bearer ' + self.server.token
        print(json.dumps([self.path, raw]), flush=True)
        result = input().encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(result)))
        self.end_headers()
        self.wfile.write(result)


class Clock(datetime):
    @classmethod
    def now(cls, tz=None):
        return cls(2026, 12, 1, 12, tzinfo=tz)


def check():
    mapping, token = json.loads(input())
    with tempfile.TemporaryDirectory() as temp, HTTPServer(('127.0.0.1', 0), Relay) as server:
        base = Path(temp)
        args = SimpleNamespace(origin='http://127.0.0.1:' + str(server.server_port),
                               source_id='gate-01', allow_http_loopback=True,
                               token_file=base/'key', config=base/'mapping.json',
                               ledger=base/'office.sqlite', state=base/'state.sqlite')
        server.token = token
        args.token_file.write_text(server.token)
        args.token_file.chmod(0o600)
        args.config.write_text(json.dumps({'hr_check': mapping}))
        with closing(sqlite3.connect(args.ledger)) as db:
            db.executescript("""
                CREATE TABLE staff(id INTEGER PRIMARY KEY, code TEXT);
                CREATE TABLE actions(id INTEGER PRIMARY KEY, person INTEGER, dt TEXT,
                                     clock TEXT, way TEXT, void TEXT DEFAULT '');
                INSERT INTO staff VALUES(1,'RS-1');
            """)
            db.executemany("INSERT INTO actions(person,dt,clock,way) VALUES(1,'2026-11-30',?,?)", [
                ('08:58:00','IN'), ('12:30:00','OUT'), ('12:49:00','IN'), ('17:05:00','OUT')])
            db.commit()

        threading.Thread(target=server.serve_forever, args=(0.01,), daemon=True).start()
        try:
            with patch.object(sync, 'datetime', Clock):
                first = sync.sync(args)
                second = sync.sync(args)
                assert (first, second) == (4, 0)
        finally:
            server.shutdown()


if __name__ == '__main__':
    check()
