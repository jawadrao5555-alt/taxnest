"""Test sync.py with a loopback HTTP server and disposable Dastak databases."""
import hashlib
import importlib.util
import json
import os
import secrets
import sqlite3
import subprocess
import sys
import tempfile
import threading
import unittest
from contextlib import closing
from datetime import datetime, timedelta, timezone
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from unittest.mock import patch

import sync


class FakeHR(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        payload = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        self.server.calls.append((self.path, self.headers.get('Authorization'), payload))
        reply = {k: payload[k] for k in ('site', 'source_id', 'organization_id', 'linked_company_id', 'mapping_hash')}
        reply['accepted'] = [e['action_id'] for e in payload['events']]
        reply.update(self.server.override)
        for key in self.server.omit:
            reply.pop(key, None)
        if self.server.code == 0:
            return  # lost acknowledgement
        self.send_response(self.server.code)
        self.send_header('Content-Type', 'application/json')
        if self.server.code == 307:
            self.send_header('Location', '/leak')
        self.end_headers()
        self.wfile.write(json.dumps(reply).encode())


class SyncTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        root = Path(temporary.name)
        self.db = root / 'attendance.sqlite3'
        self.state = root / 'state.sqlite'
        self.token = root / 'secret'
        self.config = root / 'config.json'
        self.secret = secrets.token_hex(32)
        self.token.write_text(self.secret)
        self.token.chmod(0o600)
        self.when = (datetime.now(timezone(timedelta(hours=5))).date() - timedelta(days=1)).isoformat()
        self.mapping = dict(organization_id=101, linked_company_id=38, site='TEST-01',
                            bindings=[dict(person=1, code='RS-101', employee_id=801, number='HR-0049')],
                            until='2099-12-31')
        self.mapping['from'] = '2020-01-01'
        self.save()
        self.server = HTTPServer(('127.0.0.1', 0), FakeHR)
        self.server.calls = []
        self.server.omit = []
        self.server.override = {}
        self.server.code = 200
        threading.Thread(target=self.server.serve_forever, args=(0.01,), daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        self.argv = ['--config', str(self.config), '--ledger', str(self.db), '--state', str(self.state),
                     '--token-file', str(self.token), '--source-id', 'gate-01', '--allow-http-loopback',
                     '--origin', 'http://127.0.0.1:%s' % self.server.server_port]
        with closing(sqlite3.connect(self.db)) as db:
            db.executescript("""
                CREATE TABLE staff(id INTEGER PRIMARY KEY, name TEXT, code TEXT UNIQUE COLLATE NOCASE, face BLOB);
                CREATE TABLE actions(id INTEGER PRIMARY KEY, person INTEGER, dt TEXT, clock TEXT, way TEXT,
                                     source TEXT, note TEXT, void TEXT DEFAULT '');
                INSERT INTO staff VALUES(1,'HIDDEN','RS-101',X'1234'),(2,'PRIVATE','RS-102',NULL);
            """)

    def save(self):
        self.config.write_text(json.dumps({'hr_check': self.mapping, 'other_setting': 'PRIVATE'}))

    def exec(self, sql, *params):
        with closing(sqlite3.connect(self.db)) as db, db:
            db.execute(sql, params)

    def add(self, count=1, person=1, day=None):
        with closing(sqlite3.connect(self.db)) as db, db:
            for i in range(count):
                db.execute("INSERT INTO actions(person,dt,clock,way,source,note) VALUES(?,?,?,?,?,?)",
                           (person, day or self.when, '09:%02d:%02d' % divmod(i, 60),
                            'IN' if not i % 2 else 'OUT', 'QR', 'PRIVATE'))

    def run_once(self, code=0):
        result = subprocess.run([sys.executable, '-B', sync.__file__, *self.argv, '--once'],
                                capture_output=True, encoding='utf-8', timeout=10)
        self.assertEqual(code, result.returncode, result.stderr)
        self.assertNotIn(self.secret, result.stderr + result.stdout)
        self.assertNotIn('PRIVATE', result.stderr + result.stdout)

    def batches(self):
        return [body['events'] for _, _, body in self.server.calls]

    def test_scope_minimal_fields_read_only_and_idle(self):
        self.add(2)
        self.add(person=2)
        self.add(day='2019-04-01')
        before = self.db.read_bytes()
        self.run_once()
        self.run_once()
        self.assertEqual(self.db.read_bytes(), before)
        self.assertEqual(list(map(len, self.batches())), [2, 0, 0])
        path, auth, body = self.server.calls[0]
        self.assertEqual(path, '/api/hr/dastak/v1/sync')
        self.assertEqual(auth, 'Bearer ' + self.secret)
        self.assertEqual(set(body), {'organization_id', 'linked_company_id', 'source_id', 'site', 'mapping_hash', 'events'})
        self.assertEqual(body['events'][0], dict(action_id=1, person=1, code='RS-101', employee_id=801,
                                                number='HR-0049', day=self.when, clock='09:00:00',
                                                direction='IN', voided=False))
        self.assertNotIn('PRIVATE', json.dumps(body))

    def test_numeric_mapping_order_and_utf8(self):
        self.mapping['bindings'] = [
            dict(person=10, code='RS-10', employee_id=810, number='HR/دس'),
            dict(person=2, code='RS-02', employee_id=802, number='HR-2'),
        ]
        expected = '["2020-01-01","2099-12-31",[[2,"RS-02",802,"HR-2"],[10,"RS-10",810,"HR/دس"]]]'
        self.assertEqual(sync.mapping_hash(self.mapping), hashlib.sha256(expected.encode('utf-8')).hexdigest())

    def test_mismatched_roster_and_stale_receipt_retry(self):
        self.mapping['until'] = '2098-12-31'
        self.save()
        self.run_once()
        prior = self.server.calls[-1][2]['mapping_hash']
        self.mapping['until'] = '2099-12-31'
        self.mapping['bindings'].append(dict(person=2, code='RS-102', employee_id=802, number='HR-0050'))
        self.save()
        self.add(person=2)
        self.server.code = 403
        self.run_once(1)
        self.assertNotEqual(prior, self.server.calls[-1][2]['mapping_hash'])
        self.server.code = 200
        self.server.override = {'mapping_hash': prior}
        self.run_once(1)
        self.server.override = {}
        self.server.omit = ['mapping_hash']
        self.run_once(1)
        self.server.omit = []
        self.run_once()
        self.assertEqual(list(map(len, self.batches())), [0, 1, 1, 1, 1, 0])

    def test_removed_link_and_opening_date_change_block_heartbeat(self):
        self.mapping['bindings'].append(dict(person=2, code='RS-102', employee_id=802, number='HR-0050'))
        self.save()
        self.add(person=2)
        self.run_once()
        self.mapping['from'] = '2020-01-02'
        self.save()
        self.run_once(1)
        self.mapping['from'] = '2020-01-01'
        self.mapping['bindings'].pop()
        self.save()
        self.run_once(1)
        self.assertEqual(list(map(len, self.batches())), [1, 0])

    def test_company_receipt_requires_explicit_nullable_integer(self):
        self.mapping['linked_company_id'] = None
        self.save()
        self.add()
        self.server.omit = ['linked_company_id']
        self.run_once(1)
        self.server.omit = []
        self.server.override = {'linked_company_id': False}
        self.run_once(1)
        self.server.override = {}
        self.run_once()
        self.assertEqual(list(map(len, self.batches())), [1, 1, 1, 0])

    def test_first_seen_void_and_late_void(self):
        self.add(2)
        self.exec("UPDATE actions SET void='PRIVATE' WHERE id=2")
        self.run_once()
        self.exec("UPDATE actions SET void='PRIVATE' WHERE id=1")
        self.run_once()
        self.run_once()
        nonempty = [[(e['action_id'], e['voided']) for e in b] for b in self.batches() if b]
        self.assertEqual(nonempty, [[(1, False), (2, True)], [(1, True)]])

    def test_lost_ack_retry_restart_batch_limit(self):
        self.add(203)
        self.server.code = 0
        self.run_once(1)
        self.server.code = 200
        self.run_once()
        self.assertEqual(list(map(len, self.batches())), [100, 100, 100, 3, 0])
        self.assertEqual(self.batches()[0], self.batches()[1])
        self.assertEqual([a['action_id'] for b in self.batches()[1:] for a in b], list(range(1, 204)))

    def test_wrong_ack_wrong_org_and_non_integer_ack(self):
        self.add(2)
        for override in ({'accepted': [1]}, {'accepted': [1, 1]}, {'accepted': [True, 2]},
                         {'organization_id': 3}, {'linked_company_id': 7}, {'site': 'wrong'}, {'source_id': 'wrong'}):
            self.server.override = override
            self.run_once(1)
        self.server.override = {}
        self.run_once()
        self.assertEqual(list(map(len, self.batches())), [2] * 8 + [0])

    def test_redirect_and_denial_kept_for_retry(self):
        self.add()
        for code in (307, 403, 409, 429, 503):
            self.server.code = code
            self.run_once(1)
        self.assertEqual(len(self.server.calls), 5)
        self.assertTrue(all(path == sync.ROUTE for path, _, _ in self.server.calls))
        self.server.code = 200
        self.run_once()
        self.assertEqual(list(map(len, self.batches())), [1] * 6 + [0])

    def test_restored_ledger_does_not_claim_fresh_heartbeat(self):
        self.add()
        self.run_once()
        self.exec("UPDATE actions SET clock='08:00:00' WHERE id=1")
        self.run_once(1)
        self.exec("DELETE FROM actions")
        self.run_once(1)
        self.assertEqual(list(map(len, self.batches())), [1, 0])

    def test_clock_mapping_and_checkpoint_guard(self):
        self.add(day='2099-12-31')
        self.run_once(1)
        self.exec("DELETE FROM actions")
        self.mapping['organization_id'] = 202
        self.save()
        self.run_once(1)
        self.mapping['organization_id'] = 101
        self.mapping['bindings'][0]['employee_id'] = 999
        self.save()
        self.run_once(1)
        self.mapping['bindings'][0]['employee_id'] = 801
        self.save()
        self.exec("UPDATE staff SET code='rs-101' WHERE id=1")
        self.run_once(1)
        self.assertFalse(self.server.calls)

    def test_duplicate_links_expiry_and_token_permissions(self):
        self.mapping['until'] = self.when
        self.save()
        self.run_once(1)
        self.mapping['until'] = '2099-12-31'
        self.mapping['bindings'].append(dict(self.mapping['bindings'][0]))
        self.save()
        self.run_once(1)
        self.mapping['bindings'].pop()
        self.save()
        self.token.chmod(0o644)
        self.run_once(1)
        self.assertFalse(self.server.calls)

    def test_https_and_explicit_loopback_only(self):
        for origin, allow in [('http://127.0.0.1', False), ('http://office.example', True),
                              ('https://host:80/x', True), ('https://user@host', False)]:
            with self.assertRaises(sync.Blocked):
                sync.destination(origin, allow)
        self.assertEqual(sync.destination('https://hr.example', False).hostname, 'hr.example')

    def test_loop_recovers_after_outage(self):
        self.add()
        self.server.code = 503
        calls = []

        def wait(n):
            calls.append(n)
            if len(calls) == 2:
                raise KeyboardInterrupt
            self.server.code = 200

        old = os.umask(0o077)
        try:
            with patch.object(sync.time, 'sleep', wait), patch.object(sys, 'argv', ['sync.py', *self.argv]):
                with self.assertRaises(KeyboardInterrupt):
                    sync.main()
        finally:
            os.umask(old)
        self.assertEqual(calls, [60, 30])
        self.assertEqual(list(map(len, self.batches())), [1, 1, 0])

    @unittest.skipUnless(os.environ.get('DASTAK_LEDGER_PY'), 'Set DASTAK_LEDGER_PY for the full 5.1 schema')
    def test_real_ledger_movement_and_correction(self):
        self.db.unlink()
        spec = importlib.util.spec_from_file_location('ledger', os.environ['DASTAK_LEDGER_PY'])
        ledger = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(ledger)
        ledger.init(self.db)
        with ledger.transaction(self.db, True) as db:
            person = ledger.save_staff(db, dict(code='RS-101', name='Example', joined=self.when, salary=100))
            ledger.movement(db, person, self.when, '08:58', 'IN', 'QR')
            ledger.movement(db, person, self.when, '12:30', 'OUT', 'Manual', 'PRIVATE')
        self.run_once()
        with ledger.transaction(self.db, True) as db:
            ledger.change(db, 'void', dict(event=2, note='PRIVATE'))
            ledger.movement(db, person, self.when, '17:05', 'OUT', 'QR')
        self.run_once()
        self.assertEqual([[e['action_id'] for e in b] for b in self.batches()], [[1, 2], [], [2, 3], []])
        self.assertTrue(self.batches()[2][0]['voided'])
        self.assertEqual(self.batches()[2][1]['clock'], '17:05:00')


if __name__ == '__main__':
    unittest.main()
