"""Send fictional approval and salary records into the Laravel kernel over pipes."""
import json
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer

import sync


class Relay(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length'])).decode()
        kind = json.loads(raw)['item']['kind']
        token = self.server.payroll if kind.startswith('salary') else self.server.movement
        assert self.headers['Authorization'] == 'Bearer ' + token
        print(json.dumps([self.path, raw]), flush=True)
        result = input().encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(result)))
        self.end_headers()
        self.wfile.write(result)


def check():
    mapping, token, payroll_token = json.loads(input())
    assert token != payroll_token
    header = {key: mapping[key] for key in ('organization_id', 'linked_company_id', 'site')}
    header.update(source_id='gate-01', mapping_hash=sync.mapping_hash(mapping))
    staff = {key: mapping['bindings'][0][key] for key in ('person', 'employee_id')}
    request = dict(staff, kind='exit', id=1, parent=0, day='2026-12-01', requested='09:45:00',
                   expires=61200, minutes=5, purpose='Office work', reason='بینک / office',
                   state='pending', decided='', note='')
    salary = dict(staff, kind='salary', period='2026-11', revision=2, state='approved',
                  fingerprint='a'*64, basic=50000, allowances=200, overtime=75,
                  deductions=150, bonus=0, net=50125)
    with HTTPServer(('127.0.0.1', 0), Relay) as server:
        url = sync.destination('http://127.0.0.1:' + str(server.server_port), True)
        server.movement, server.payroll = token, payroll_token
        threading.Thread(target=server.serve_forever, args=(0.01,), daemon=True).start()
        try:
            assert sync.exchange(url, token, header, request) is None
            decision = sync.exchange(url, token, header, request)
            assert decision == {'accept': True, 'note': 'Approved'}
            request.update(state='approved', decided='09:46:00', note=decision['note'])
            assert sync.exchange(url, token, header, request) is None
            assert sync.exchange(url, payroll_token, header, salary) is None
            assert sync.exchange(url, payroll_token, header, {'kind':'salary_complete'}) is None
        finally:
            server.shutdown()


if __name__ == '__main__':
    check()
