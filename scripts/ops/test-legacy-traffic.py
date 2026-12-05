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

    def test_no_identifiers(self):
        self.assertEqual(classify('"POST /api/agent/claim?token=private HTTP/2.0" 409 12'), 'api/agent write-or-other 409')
        self.assertEqual(classify('"GET /pos/123 HTTP/1.1" 200 12'), 'pos read 200')
        self.assertEqual(classify('"GET /position HTTP/1.1" 308 12'), 'other read 308')
        self.assertEqual(classify('invalid private data'), 'unparsed')


if __name__ == "__main__":
    unittest.main()
