"""Local Dastak 5.1 exercises. Use DASTAK_LEDGER_PY=/trusted/path/to/ledger.py."""
import hashlib
import json
import os
import secrets
import tempfile
import threading
import unittest
from datetime import datetime
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import advanced
import sync


class HR(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        payload = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        env = self.server
        if hasattr(env, 'expected_mapping') and payload['mapping_hash'] != env.expected_mapping:
            self.send_error(409)
            return
        item = payload.pop('item', None)
        token = env.movement
        if item:
            assert self.path == '/api/hr/dastak/v1/exchange'
            if item['kind'].startswith('salary'):
                token = env.payroll
            canonical = json.dumps(item, sort_keys=True, separators=(',', ':'), ensure_ascii=False)
            assert payload['receipt'] == hashlib.sha256(canonical.encode()).hexdigest()
            assert set(payload) == {'receipt', 'site', 'source_id', 'organization_id',
                                    'linked_company_id', 'mapping_hash'}
            env.calls.append(item)
            payload['decision'] = None
            if env.respond(item, payload) is False:
                return
        else:
            assert self.path == sync.ROUTE
            env.batches.append(payload['events'])
            payload['accepted'] = [e['action_id'] for e in payload.pop('events')]
        assert self.headers['Authorization'] == 'Bearer ' + token
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps(payload).encode())


@unittest.skipUnless(os.environ.get('DASTAK_LEDGER_PY'), 'Set DASTAK_LEDGER_PY to exercise Dastak Live 5.1')
class AdvancedTests(unittest.TestCase):
    def setUp(self):
        self.root = Path(os.environ['DASTAK_LEDGER_PY']).resolve().parent
        self.l, self.p, self.app, self.pay = advanced.modules(self.root, ('ledger','permissions','app','paycheck'))
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        base = Path(tmp.name)
        server = self.hr = HTTPServer(('127.0.0.1', 0), HR)
        server.calls, server.batches = [], []
        server.respond = lambda item, reply: None
        server.movement, server.payroll = secrets.token_hex(32), secrets.token_hex(32)
        threading.Thread(target=server.serve_forever, args=(.01,), daemon=True).start()
        self.addCleanup(server.server_close)
        self.addCleanup(server.shutdown)
        self.args = SimpleNamespace(origin='http://127.0.0.1:'+str(server.server_port), allow_http_loopback=True,
                ledger=base/'ledger.sqlite', state=base/'ack.sqlite', config=base/'office.json',
                token_file=base/'movement', payroll_token_file=base/'payroll', source_id='gate-01',
                dastak_dir=self.root, interval=30, once=True, payroll=False, approvals=False)
        for path, value in [(self.args.token_file,server.movement),(self.args.payroll_token_file,server.payroll)]:
            path.write_text(value)
            path.chmod(0o600)
        self.mapping = dict(organization_id=101, linked_company_id=None, site='TEST-01',
                            bindings=[dict(person=1, code='A', employee_id=801, number='HR-1')],
                            until='2099-12-31')
        self.mapping['from'] = '2026-11-01'
        self.args.config.write_text(json.dumps({'hr_check':self.mapping}))
        self.day = '2026-12-01'
        clock = patch.object(self.l, 'now', return_value=datetime(2026,12,1,10,0))
        class Clock(datetime):
            @classmethod
            def now(cls, tz=None):
                return cls(2026, 12, 1, 12, tzinfo=tz)
        movement_clock = patch.object(sync, 'datetime', Clock)
        movement_clock.start()
        self.addCleanup(movement_clock.stop)
        self.clock = clock.start()
        self.addCleanup(clock.stop)
        self.l.init(self.args.ledger)
        self.db = db = self.l.connect(self.args.ledger)
        self.addCleanup(db.close)
        self.p.init(db)
        self.pay.init(db)
        for code in ('A','B'):
            sid = self.l.save_staff(db,dict(name='Private '+code,code=code,joined='2026-11-30',salary=65000))
            self.l.movement(db,sid,'2026-11-30','09:00','IN','Camera')
            self.l.movement(db,sid,'2026-11-30','17:00','OUT','QR')
            self.l.movement(db,sid,self.day,'09:00','IN','Camera')

    def run_once(self):
        self.db.commit()
        if hasattr(self.args,'retry'):
            del self.args.retry
        return sync.sync(self.args)

    def sign(self, yes=True):
        report, visits = self.app.attendance(self.db,'2026-11')
        emp = next(e for e in report['team'] if e['id'] == 1)
        version = self.pay.summary(self.db,report,emp,visits)['version']
        self.pay.decide(self.db,report,emp,visits,version,yes,'Owner only')
        return emp

    @staticmethod
    def accept(item, reply):
        if item.get('state') == 'pending':
            reply['decision'] = {'accept':True, 'note':''}

    def test_opt_in_only(self):
        self.sign()
        self.p.ask(self.db,1,'Lunch',minutes=7)
        self.run_once()
        self.assertEqual(self.hr.calls,[])
        self.assertEqual(len(self.hr.batches[0]),3)

    def test_variable_trip_and_extension(self):
        self.args.approvals = True
        self.p.ask(self.db,1,'بینک','Office work',5)
        self.p.ask(self.db,2,'Private',minutes=60)
        self.run_once()
        self.hr.respond = self.accept
        self.run_once()
        self.l.movement(self.db,1,self.day,'10:00','OUT','Camera')
        self.p.extend(self.db,1,13,'Queue')
        self.run_once()
        self.run_once()
        self.assertEqual([(i['kind'],i['state'],i['minutes']) for i in self.hr.calls],
                         [('exit','pending',5), ('exit','pending',5), ('exit','approved',5),
                          ('extension','pending',13), ('extension','approved',13)])
        self.assertEqual(self.hr.calls[3]['parent'],1)
        self.assertNotIn('Private',json.dumps(self.hr.calls))
        self.assertEqual(self.p.summary(self.db,'2026-12')[0]['minutes'],18)

    def test_lost_confirmation_retries_no_duplicate_decision(self):
        self.args.approvals = True
        self.p.ask(self.db,1,'Errand',minutes=81)
        def reject(item, reply):
            if item['state']=='pending':
                reply['decision'] = dict(accept=False,note='Coverage')
            else:
                return False
        self.hr.respond = reject
        with self.assertRaises(sync.Blocked):
            self.run_once()
        self.hr.respond = self.accept
        self.run_once()
        self.assertEqual([i['state'] for i in self.hr.calls],['pending','rejected','rejected'])
        self.assertEqual(self.hr.calls[-1]['note'],'Coverage')
        self.assertEqual(self.db.execute("SELECT count(*) FROM audit WHERE message LIKE '%rejected%'").fetchone()[0],1)

    def test_revalidate_expiry_after_request_was_sent(self):
        self.args.approvals = True
        self.p.ask(self.db,1,'Errand')
        def depart(item, reply):
            if item['state']=='pending':
                with self.l.transaction(self.args.ledger, True) as db:
                    self.l.movement(db,1,self.day,'10:00','OUT','Camera')
                self.accept(item,reply)
        self.hr.respond = depart
        self.run_once()
        self.assertEqual(self.hr.calls[-1]['state'],'expired')
        self.assertIsNone(self.db.execute('SELECT decision FROM exit_requests').fetchone()[0])

    def test_no_write_on_receipt_or_decision_mismatch(self):
        self.args.approvals = True
        self.p.ask(self.db,1,'Bank')
        for bad in [dict(receipt='a'*64),dict(linked_company_id=4),dict(organization_id=102),
                    dict(decision={'accept':1,'note':''}),dict(decision={'accept':False,'note':' '})]:
            def invalid(item, reply):
                self.accept(item,reply)
                reply.update(bad)
            self.hr.respond = invalid
            with self.assertRaises(sync.Blocked):
                self.run_once()
            self.assertIsNone(self.db.execute('SELECT decision FROM exit_requests').fetchone()[0])

    def test_december_rollover_requires_both_end_dates_and_keeps_the_checkpoint(self):
        self.args.payroll = True
        self.mapping['until'] = '2026-12-31'

        def save_mapping():
            self.args.config.write_text(json.dumps({'hr_check': self.mapping}))

        def set_time(now):
            self.clock.return_value = now
            clock = patch.object(sync, 'datetime', wraps=datetime)
            clock.start().now.return_value = now.replace(tzinfo=sync.PKT)
            self.addCleanup(clock.stop)

        save_mapping()
        self.hr.expected_mapping = sync.mapping_hash(self.mapping)
        set_time(datetime(2026, 12, 31, 23, 59))
        self.l.movement(self.db, 1, self.day, '17:00', 'OUT', 'QR')
        december = self.l.report(self.db, '2026-12')
        staff = next(e for e in december['team'] if e['id'] == 1)
        dates = [day['dt'] for day in staff['days'] if day['scheduled'] and day['dt'] != self.day]
        for date in dates:
            self.l.movement(self.db, 1, date, '09:00', 'IN', 'QR')
            self.l.movement(self.db, 1, date, '17:00', 'OUT', 'QR')
        self.assertEqual(self.run_once(), 4 + 2 * len(dates))
        self.assertEqual(self.hr.calls, [{'kind': 'salary_complete'}])
        self.assertEqual(self.hr.batches[-1], [])
        report, visits = self.app.attendance(self.db, '2026-12')
        emp = next(e for e in report['team'] if e['id'] == 1)
        self.assertFalse(self.pay.summary(self.db, report, emp, visits)['can_approve'])

        set_time(datetime(2027, 1, 1, 10))
        report, visits = self.app.attendance(self.db, '2026-12')
        emp = next(e for e in report['team'] if e['id'] == 1)
        version = self.pay.summary(self.db, report, emp, visits)['version']
        self.pay.decide(self.db, report, emp, visits, version, True, 'Synthetic review')
        self.l.movement(self.db, 1, '2027-01-01', '09:00', 'IN', 'QR')
        before = self.args.state.read_bytes()
        with self.assertRaisesRegex(sync.Blocked, 'outside its effective dates'):
            self.run_once()
        self.mapping['until'] = '2027-01-31'
        save_mapping()
        with self.assertRaisesRegex(sync.Blocked, 'HTTP 409'):
            self.run_once()
        self.assertEqual(self.args.state.read_bytes(), before)
        self.assertEqual(len(self.hr.batches), 2)
        self.assertEqual(len(self.hr.calls), 1)

        self.hr.expected_mapping = sync.mapping_hash(self.mapping)
        self.assertEqual(self.run_once(), 1)
        self.assertEqual([e['day'] for e in self.hr.batches[-2]], ['2027-01-01'])
        self.assertEqual(self.hr.batches[-1], [])
        self.assertEqual(self.run_once(), 0)
        self.assertEqual([i['kind'] for i in self.hr.calls],
                         ['salary_complete', 'salary', 'salary_complete', 'salary_complete'])
        self.assertEqual(self.hr.calls[1]['period'], '2026-12')
        self.assertEqual(self.hr.calls[1]['state'], 'approved')
        self.assertEqual(self.hr.calls[1]['net'], emp['net'])

    def test_salary_only_closed_signed_month_then_reopen_change_void(self):
        self.args.payroll = True
        self.run_once()
        self.assertEqual(self.hr.calls,[dict(kind='salary_complete')])
        self.l.change(self.db,'extras',dict(person=1,period='2026-11',bonus=10,overtime=120,
                                             allowance=55,advance=13,other=12,note='Private'))
        emp = self.sign()
        self.run_once()
        self.run_once()
        self.sign(False)
        self.run_once()
        self.sign()
        self.run_once()
        self.l.change(self.db,'void',dict(event=2,note='Corrected'))
        self.run_once()
        rows = [r for r in self.hr.calls if r['kind']=='salary']
        self.assertEqual([r['revision'] for r in rows],[2,5,6,7])
        self.assertEqual([r['state'] for r in rows],['approved','withdrawn','approved','withdrawn'])
        self.assertEqual(rows[0]['basic'],emp['base'])
        self.assertEqual(rows[0]['net'],emp['base']+10+120+55-25)
        self.assertTrue(all(rows[-1][k]==0 for k in ('net','basic','overtime','allowances','bonus','deductions')))
        self.assertNotIn('Private',json.dumps(rows))
        self.assertNotIn('Owner only',json.dumps(rows))
        self.assertEqual(self.hr.calls.count(dict(kind='salary_complete')),6)

    def test_no_payroll_heartbeat_on_concurrent_change(self):
        self.args.payroll=True
        self.sign()
        def change(item, reply):
            if item['kind']=='salary':
                with self.l.transaction(self.args.ledger, True) as db:
                    self.l.change(db,'extras',dict(person=1,period='2026-11',bonus=45,note='Private'))
        self.hr.respond=change
        with self.assertRaises(sync.Blocked):
            self.run_once()
        self.assertEqual([r['kind'] for r in self.hr.calls],['salary'])
        self.hr.respond=self.accept
        self.run_once()
        self.assertEqual(self.hr.calls[1]['state'],'withdrawn')
        self.assertEqual(self.hr.calls[-1]['kind'],'salary_complete')

    def test_history_replay_yields_to_movements_and_prioritizes_current_day(self):
        self.args.approvals = True
        self.args.once = False
        self.db.executemany("""INSERT INTO exit_requests(person,dt,requested,request_mark,reason,purpose,
            valid_until,minutes) VALUES(1,'2026-11-30','10:00:00',1,?,'Personal',61200,5)""",
            [('History %d' % i,) for i in range(71)])
        self.p.ask(self.db,1,'New')
        self.run_once()
        self.assertEqual(len(self.hr.calls),64)
        self.assertEqual(self.hr.calls[0]['state'],'pending')
        self.l.movement(self.db,1,self.day,'10:00','OUT','QR')
        self.assertEqual(self.run_once(),1)
        self.assertEqual(len(self.hr.calls),73)
        self.assertEqual(len(set(i['id'] for i in self.hr.calls)),72)
        self.assertEqual(self.hr.calls[-1]['state'],'expired')
        self.assertEqual(len(self.hr.batches),4)

    def test_bad_payroll_channel_cannot_stop_valid_out_decision(self):
        self.args.approvals = self.args.payroll = True
        self.hr.respond = self.accept
        self.p.ask(self.db,1,'Lunch',minutes=11)
        self.args.payroll_token_file.chmod(0o644)
        with self.assertRaises(sync.Blocked):
            self.run_once()
        self.assertEqual(self.db.execute('SELECT decision FROM exit_requests').fetchone()[0],1)
        self.assertEqual([r['kind'] for r in self.hr.calls],['exit','exit'])
        self.args.payroll_token_file.chmod(0o600)
        self.run_once()
        self.assertEqual(self.hr.calls[-1]['kind'],'salary_complete')

    def test_reject_shared_tokens_and_continue_movement_polling(self):
        self.args.payroll = True
        self.sign()
        self.args.payroll_token_file=self.args.token_file
        with self.assertRaises(sync.Blocked):
            self.run_once()
        self.l.movement(self.db,1,self.day,'10:00','OUT','QR')
        self.args.once=False
        self.db.commit()
        self.assertEqual(sync.sync(self.args),1)
        self.assertEqual(len(self.hr.batches),4)
        self.assertEqual(self.hr.calls,[])


if __name__ == '__main__':
    unittest.main()
