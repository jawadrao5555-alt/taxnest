"""Offline checks only. No Windows build or network access."""
import hashlib
import json
from pathlib import Path
import runpy
import tempfile
import unittest
from unittest.mock import patch

m = runpy.run_path(str(Path(__file__).with_name('private-build.py')))


class BuildTest(unittest.TestCase):
    def exercise(self, fault=None):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp).resolve() / 'source'
            agent = root / 'pra-agent'
            agent.mkdir(parents=True)
            dest = root.parent / 'measurements.json'
            (agent / 'package.json').write_text(json.dumps(dict(version='1.13.54',
                scripts={'build:win': 'build --publish never'})))
            dist = agent / 'dist'
            dist.mkdir()
            assets = []
            for name in ('TaxNest-Agent-Setup-1.13.54.exe', 'TaxNest-PRA-Agent-Windows.zip'):
                data = b'A' * 1000000
                (dist / name).write_bytes(data)
                assets.append(dict(name=name, size=len(data), sha256=hashlib.sha256(data).hexdigest()))
            if fault == 'tampered':
                (dist / assets[0]['name']).write_bytes(b'B' * 1000000)
            if fault == 'missing':
                assets.pop()
            if fault == 'unexpected':
                assets[0]['name'] = '../outside.exe'
            answers = [str(root), 'wrong' if fault == 'sha' else m['SHA'],
                       'stale' if fault == 'dirty' else '', 'v22.23.2/x64',
                       'changed' if fault == 'changed' else '',
                       json.dumps(dict(source_sha=m['SHA'], version='1.13.54', assets=assets,
                                       schema_version=1, purpose='disposable_pr_verification', product='taxnest-pra-agent'))]
            with patch('sys.platform', 'win32'), patch.dict('os.environ', {}, clear=True), \
                    patch('shutil.which', return_value='npm.cmd'), \
                    patch('subprocess.check_output', side_effect=answers), patch('subprocess.run') as run:
                if fault:
                    with self.assertRaises(ValueError):
                        m['build'](root, dest)
                    self.assertFalse(dest.exists())
                    self.assertEqual(run.call_count, 0 if fault in ('dirty', 'sha') else 2)
                else:
                    m['build'](root, dest)
                    self.assertEqual(json.loads(dest.read_text())['source_sha'], m['SHA'])
                    self.assertEqual([c.args[0][1] for c in run.call_args_list], ['ci', 'run'])

    def test_refuse_same_size_tampering(self):
        self.exercise('tampered')

    def test_refuse_incomplete_inventory(self):
        self.exercise('missing')

    def test_refuse_unexpected_filename(self):
        self.exercise('unexpected')

    def test_build_sequence(self):
        self.exercise()

    def test_refuse_wrong_source(self):
        self.exercise('sha')

    def test_refuse_stale_outputs(self):
        self.exercise('dirty')

    def test_refuse_changed_inputs(self):
        self.exercise('changed')


if __name__ == '__main__':
    unittest.main()
