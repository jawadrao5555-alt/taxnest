import json
import runpy
from datetime import date
import unittest
from pathlib import Path

classify = runpy.run_path(str(Path(__file__).with_name("legacy-traffic.py")))["classify"]


class TrafficTest(unittest.TestCase):
    summarize = staticmethod(runpy.run_path(str(Path(__file__).with_name("legacy-traffic.py")))["summarize"])
    row = 'private - - [05/Dec/2026:19:01:00 +0000] "POST /api/agent/claim?secret=private HTTP/2.0" 409 12'

    def test_first_field_only(self):
        self.assertEqual(classify('bad "-" 400 0 "-" "GET /up HTTP/1.1" 200 1'), 'unparsed')
        self.assertEqual(classify('"GET /up HTTP/1.1" 999 3'), 'unparsed')

    def test_midnight_and_privacy(self):
        day = date(2026, 12, 6)
        report, ok = self.summarize([self.row, self.row.replace('19:01', '18:59')], day, day)
        self.assertTrue(ok)
        self.assertEqual(report['total'], 1)
        self.assertEqual(report['days_pkt'][day.isoformat()], {'api/agent write-or-other 409': 1})
        self.assertNotIn('private', json.dumps(report))

    def test_gaps_and_bad_dates(self):
        day = date(2026, 12, 6)
        report, ok = self.summarize([self.row], date(2026, 12, 5), day)
        self.assertFalse(ok)
        self.assertEqual(report['missing_days'], ['2026-12-05'])
        self.assertFalse(self.summarize([self.row, 'bad'], day, day)[1])
        self.assertFalse(self.summarize([])[1])
        with self.assertRaises(ValueError):
            self.summarize([], day, date(2026, 12, 1))

    def test_encoded_routes_cannot_hide_legacy_agents(self):
        for path in ('/%61pi/agent', 'https://example.invalid/api/%41gent'):
            self.assertEqual(classify(self.row.replace('/api/agent', path)),
                             'api/agent write-or-other 409')
        for path in ('//api/agent', '/api//agent', '/api%2Fagent', '/api/%252fagent',
                     '/other/%2e%2e/api/agent', '/api/%ZZagent', '/api/%5Cagent'):
            with self.subTest(path=path):
                report, valid = self.summarize([self.row.replace('/api/agent', path)])
                self.assertFalse(valid)
                self.assertEqual(report['groups'], {'unparsed': 1})
                self.assertNotIn('private', json.dumps(report))
        self.assertEqual(classify(self.row.replace('private HTTP', '%2F%25private HTTP')),
                         'api/agent write-or-other 409')

    def test_daily_client_families_are_distinct_and_private(self):
        day = date(2026, 12, 6)
        routes = {
            '/api/%43aller-app/v1/private': 'api/caller-app',
            '/api/rider-app/v1/private': 'api/rider-app',
            '/api/di/v1/private': 'api/di',
            '/api/lab-ims/vendor/private': 'api/lab-ims',
            '/api/live-ops/v1/private': 'api/live-ops',
            '/api/deployment-approval/v1/private': 'api/deployment-approval',
            '/api/caller-app-lookalike/private': 'api',
            '/waiter/private': 'waiter',
            '/downloads/private.apk': 'downloads',
        }
        rows = [self.row.replace('/api/agent/claim', path) for path in routes]
        report, valid = self.summarize(rows, day, day)
        self.assertTrue(valid)
        self.assertEqual(report['days_pkt'][day.isoformat()],
                         {name + ' write-or-other 409': 1 for name in routes.values()})
        self.assertEqual(report['total'], len(routes))
        self.assertNotIn('private', json.dumps(report))

    def test_no_identifiers(self):
        self.assertEqual(classify('"POST /api/agent/claim?token=private HTTP/2.0" 409 12'), 'api/agent write-or-other 409')
        self.assertEqual(classify('"GET /pos/123 HTTP/1.1" 200 12'), 'pos read 200')
        self.assertEqual(classify('"GET /position HTTP/1.1" 308 12'), 'other read 308')
        self.assertEqual(classify('invalid private data'), 'unparsed')


if __name__ == "__main__":
    unittest.main()
