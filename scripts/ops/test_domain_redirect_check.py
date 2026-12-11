import json
import unittest
from unittest.mock import patch

from domain_redirect_check import PUBLIC_APKS, main, probe


class RedirectTest(unittest.TestCase):
    def test_only_allowlisted_public_apks_can_be_probed(self):
        self.assertEqual(len(PUBLIC_APKS), 7)
        self.assertEqual(len(set(PUBLIC_APKS)), 7)
        self.assertIn("/downloads/taxnest-caller-plus.apk", PUBLIC_APKS)
        self.assertNotIn("/downloads/taxnest-agent.exe", PUBLIC_APKS)

    @patch("domain_redirect_check.subprocess.run")
    def test_exact_mapping_protocol_and_tls(self, run):
        target = "https://taxnest.pk/download?a=%2F&b=2"
        for status, protocol, tls, locations, rc, ok in [
            (302, "2", 0, [target], 0, True),
            (302, "2", 0, [target.split("?")[0]], 0, False),
            (302, "2", 0, [target, target], 0, False),
            (302, "1.1", 0, [target], 0, False),
            (302, "2", 9, [target], 0, False),
            (302, "2", 0, [target], 60, False),
            (301, "2", 0, [target], 0, False),
        ]:
            run.return_value.returncode = rc
            headers = json.dumps({"location": locations})
            run.return_value.stdout = f"{status} {protocol} {tls} {headers}".encode()
            self.assertEqual(probe("https://taxnest.com.pk/", "2", {"302"}, target) == "pass", ok)
        run.return_value.stdout = b"200 1.1 0 {}"
        self.assertEqual(probe(target, "1.1", {"200"}), "pass")
        self.assertNotIn("--location", run.call_args.args[0])


    @patch("builtins.print")
    @patch("sys.argv", ["check", "trial", "/", "/compare", "/product-guide", "/our-clients"])
    @patch("domain_redirect_check.probe", return_value="pass")
    def test_trial_keeps_existing_permanent_homepages(self, check, _print):
        self.assertEqual(main(), 0)
        self.assertEqual(check.call_count, 32)
        for call in check.call_args_list:
            url, protocol, expected, target = call.args
            self.assertIn(protocol, ("1.1", "2"))
            if target is None:
                self.assertTrue(url.startswith("https://taxnest.pk/"))
                self.assertEqual(expected, {"200"})
            elif ".com.pk/?" in url:
                self.assertEqual(expected, {"301", "308"})
            else:
                self.assertEqual(expected, {"302"})
