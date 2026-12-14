#!/usr/bin/env python3
import importlib.util
import json
import pathlib
import subprocess
import sys
import unittest

# Loading this standalone validator must not leave bytecode beside the release source.
sys.dont_write_bytecode = True

SCRIPT = pathlib.Path(__file__).resolve().parents[1] / "connect-field-evidence.py"
SPEC = importlib.util.spec_from_file_location("connect_field_evidence", SCRIPT)
mod = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(mod)
SHA = "a" * 40


def filled(lane):
    return dict(mod.template(SHA, lane), origin="enrolled_sandbox", owner_scope="confirmed",
                approved_mapping="confirmed", target_isolation="confirmed",
                outbound_attempts="one", original_recovery="matched", qr_comparison="matched",
                physical_receipt="reprinted_same_original", restricted_evidence_review="reviewed",
                response=mod.LANES[lane])


def verdict(data, lane=None):
    return mod.assess(json.dumps(data).encode("ascii"), SHA, lane or data["lane"])


class FieldEvidenceTest(unittest.TestCase):
    def test_templates_never_pass(self):
        for lane in mod.LANES:
            self.assertEqual(verdict(mod.template(SHA, lane))["conclusion"], "no_field_evidence")

    def test_complete_is_only_ready_for_review(self):
        for lane in mod.LANES:
            out = verdict(filled(lane))
            self.assertFalse(out["release_authorized"])
            self.assertEqual(out["conclusion"], "packet_ready_for_independent_review")

    def test_ims_local_never_sets_central(self):
        self.assertEqual(verdict(filled("lab_ims"))["ims_central"], "unknown")
        with self.assertRaises(ValueError):
            verdict(dict(filled("pra_eims"), ims_central="verified_original"))
        with self.assertRaises(ValueError):
            verdict(dict(filled("lab_ims"), response="unobserved", ims_central="verified_original"))

    def test_independent_central_observation_needs_matching_reviewed_original(self):
        for key, value in (("original_recovery", "different"), ("restricted_evidence_review", "unreviewed")):
            with self.assertRaises(ValueError):
                verdict(dict(filled("lab_ims"), ims_central="verified_original", **{key:value}))

    def test_simulated_evidence_does_not_qualify(self):
        out = verdict(dict(filled("lab_ims"), origin="simulation", ims_central="verified_original"))
        self.assertEqual((out["conclusion"], out["ims_central"], out["physical_receipt"]),
                         ("no_field_evidence", "unknown", "unobserved"))

    def test_incomplete_capability_or_scope_cannot_be_recorded_as_field(self):
        for key in ("target_isolation", "approved_mapping", "owner_scope"):
            with self.assertRaises(ValueError):
                verdict(dict(filled("fbr_di"), **{key:"unconfirmed"}))

    def test_original_or_duplicate_submission_requires_reconciliation(self):
        for key, value in (("outbound_attempts", "multiple"), ("outbound_attempts", "unobserved"),
                           ("original_recovery", "different"), ("original_recovery", "unobserved")):
            self.assertEqual(verdict(dict(filled("fbr_di"), **{key:value}))["conclusion"],
                             "hold_for_original_reconciliation")

    def test_uncertain_or_rejected_cannot_create_print_evidence(self):
        for status in ("uncertain", "rejected", "unobserved"):
            with self.assertRaises(ValueError):
                verdict(dict(filled("lab_ims"), response=status))
            d = dict(filled("lab_ims"), response=status, physical_receipt="unobserved", qr_comparison="unobserved")
            self.assertEqual(verdict(d)["conclusion"], "hold_for_original_reconciliation")

    def test_unverified_di_paper_stays_explicit(self):
        out = verdict(dict(filled("fbr_di"), physical_receipt="unobserved"))
        self.assertEqual(out["physical_receipt"], "unobserved")
        self.assertEqual(verdict(dict(filled("fbr_di"), physical_receipt="failed"))["conclusion"],
                         "physical_print_unverified")
        for lane in ("lab_ims","pra_eims"):
            self.assertEqual(verdict(dict(filled(lane), physical_receipt="first_print_only"))["conclusion"],
                             "physical_print_unverified")

    def test_mismatch_incomplete_private_review(self):
        for key, value in (("qr_comparison","different"),("restricted_evidence_review","unreviewed")):
            self.assertEqual(verdict(dict(filled("pra_eims"), **{key:value}))["conclusion"], "evidence_incomplete")

    def test_candidate_lane_schema_and_source_bind(self):
        for key, value in (("candidate","b"*40),("lane","pra_eims"),("schema",True),
                           ("response","pra_accepted"),("origin","not_run"),("origin","production")):
            with self.assertRaises(ValueError):
                verdict(dict(filled("fbr_di"), **{key:value}), "fbr_di")

    def test_cli_never_echoes_rejected_values_and_rejects_duplicate_keys(self):
        known = json.dumps(filled("lab_ims"))
        unknown = "PRIVATE_SENTINEL_DO_NOT_PRINT"
        for payload in (known[:-1] + ', "free_text": "' + unknown + '"}', known.replace("confirmed",unknown),
                        known[:-1] + ', "origin":"simulation"}', unknown*100, "[", "null", "{}", "["*1800):
            cp = self.call(payload)
            self.assertEqual(cp.returncode, 2)
            self.assertNotIn(unknown, cp.stdout + cp.stderr)

    def test_cli_succeeds_only_for_complete_field_worksheet(self):
        self.assertEqual(self.call(json.dumps(mod.template(SHA,"lab_ims"))).returncode,3)
        self.assertEqual(self.call(json.dumps(filled("lab_ims"))).returncode,0)

    def test_invalid_cli_option_does_not_echo_input(self):
        cp = subprocess.run([sys.executable, SCRIPT, "check", "--lane", "PRIVATE_SENTINEL"],
                            capture_output=True, text=True, check=False)
        self.assertEqual(cp.returncode, 2)
        self.assertNotIn("PRIVATE_SENTINEL", cp.stdout + cp.stderr)

    def test_current_adapter_vocabulary_and_routes(self):
        repo = SCRIPT.parents[1]
        pairs = [
            ("pra-agent/src/connect-ims-receipt.js", mod.LANES["lab_ims"]),
            ("app/Services/TaxNestConnect/NativeDiSandboxBinding.php", mod.LANES["fbr_di"]),
            ("app/Services/TaxNestConnect/NativePraSandboxOutcome.php", mod.LANES["pra_eims"]),
            ("routes/taxnest-connect-sandbox.php", "invoices/recovery"),
            ("routes/taxnest-connect-sandbox.php", "api/connect/v1/pra_eims/invoices/receipt"),
            ("pra-agent/src/connect-local-capabilities.js", "invoices + '/ims/recovery'"),
            ("app/Http/Controllers/Api/ConnectFiscalSandboxController.php", "['sandbox-submit']"),
        ]
        for path, token in pairs:
            self.assertIn(token, (repo / path).read_text())

    def call(self, text):
        return subprocess.run([sys.executable, SCRIPT, "check", "--expected-sha", SHA, "--lane", "lab_ims"],
                              input=text, capture_output=True, text=True, check=False)


if __name__ == "__main__":
    unittest.main()
