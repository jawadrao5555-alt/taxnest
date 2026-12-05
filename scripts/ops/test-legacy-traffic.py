import runpy
import unittest
from pathlib import Path

classify = runpy.run_path(str(Path(__file__).with_name("legacy-traffic.py")))["classify"]


class TrafficTest(unittest.TestCase):
    def test_no_identifiers(self):
        self.assertEqual(classify('"POST /api/agent/claim?token=private HTTP/2.0" 409 12'), 'api/agent write-or-other 409')
        self.assertEqual(classify('"GET /pos/123 HTTP/1.1" 200 12'), 'pos read 200')
        self.assertEqual(classify('"GET /position HTTP/1.1" 308 12'), 'other read 308')
        self.assertEqual(classify('invalid private data'), 'unparsed')


if __name__ == "__main__":
    unittest.main()
