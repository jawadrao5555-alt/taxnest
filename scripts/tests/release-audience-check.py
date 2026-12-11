"""Synthetic fixtures only. No database, publication or network."""
import importlib
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "ops"))
check = importlib.import_module("check-release-audience")
old = dict(points=["Old printer sample"])
new = dict(points=["New benefit"], audience="pos", categories=["hotel"])


class ReviewTest(unittest.TestCase):
    def test_each_supported_product(self):
        for product, category in [("pos", "hotel"), ("fbr_pos", "pharmacy"), ("di", "di_services")]:
            notice = dict(new, audience=product, categories=[category])
            self.assertEqual([], check.review(old, notice, product, [category]))
            for other in {"pos", "fbr_pos", "di"} - {product}:
                self.assertTrue(check.review(old, notice, other, [category]))

    def test_reject_broadcast_and_unsupported_product(self):
        for audience in ["all", "hr", "unknown"]:
            self.assertTrue(check.review(old, dict(new, audience=audience), audience, ["hotel"]))
        self.assertTrue(check.review(old, dict(new, audience="all"), "pos", ["hotel"]))

    def test_both_pos_requires_the_exact_pair(self):
        notice = dict(new, audience="all", categories=[])
        self.assertFalse(check.review(old, notice, "pos+fbr_pos", []))
        for product in ["all", "pos", "fbr_pos", "di", "hr"]:
            self.assertTrue(check.review(old, notice, product, []))

    def test_restaurant_only_also_reaches_hotels_with_food_outlets(self):
        notice = dict(new, categories=["restaurant"])
        self.assertTrue(check.review(old, notice, "pos", ["restaurant"]))
        self.assertFalse(check.review(old, notice, "pos", ["restaurant"], include_hotel_outlets=True))
        self.assertTrue(check.review(old, notice, "pos", ["hotel"], include_hotel_outlets=True))
        self.assertTrue(check.review(old, new, "pos", ["hotel"], include_hotel_outlets=True))

    def test_synthetic_preview_separates_panels_and_hotel_modules(self):
        notice = dict(new, categories=["restaurant"])
        preview = check.preview(notice)
        self.assertTrue(preview["pos"]["hotel+food"])
        self.assertFalse(preview["pos"]["hotel"])
        self.assertTrue(preview["pos"]["restaurant"])
        self.assertFalse(any(preview["fbrpos"].values()))
        self.assertFalse(any(preview["di"].values()))
        both = check.preview(dict(new, audience="all", categories=[]))
        self.assertTrue(all(both["pos"].values()))
        self.assertTrue(all(both["fbrpos"].values()))
        self.assertFalse(any(both["di"].values()))
        di = check.preview(dict(new, audience="di", categories=["di_services"]))
        self.assertTrue(di["di"]["di_services"])
        self.assertFalse(di["di"]["di_unspecified"])
        self.assertFalse(any(di["pos"].values()))

    def test_cli_requires_explicit_hotel_outlet_review_without_changing_copy(self):
        notice = dict(new, categories=["restaurant"])
        args = ["check", "a"*40, "b"*40, "pos", "--category", "restaurant"]
        for extra, expected in [([], 1), (["--include-hotel-outlets"], 0)]:
            with patch.object(sys, "argv", args + extra), patch.object(
                    check, "committed_notice", side_effect=[old, notice]):
                self.assertEqual(expected, check.main())
                self.assertEqual(["restaurant"], notice["categories"])

    def test_exact_category_set(self):
        both = dict(new, categories=["hotel", "restaurant"])
        self.assertFalse(check.review(old, both, "pos", ["restaurant", "hotel"]))
        for categories in [[], ["hotel"], ["hotel", "restaurant", "salon"]]:
            self.assertTrue(check.review(old, both, "pos", categories))
        self.assertTrue(check.review(old, dict(new, categories=[]), "pos", ["hotel"]))
        self.assertFalse(check.review(old, dict(new, categories=[]), "pos", []))

    def test_retarget_or_new_title_does_not_justify_replay(self):
        notice = dict(new, title="Another title", points=["New benefit", " OLD  printer sample "])
        self.assertTrue(check.review(old, notice, "pos", ["hotel"]))

    def test_duplicate_points_inside_one_notice_are_held(self):
        repeated = dict(new, points=["New benefit", " NEW  benefit "])
        self.assertTrue(check.review(old, repeated, "pos", ["hotel"]))
        distinct = dict(new, points=["New benefit", "Another benefit"])
        self.assertFalse(check.review(old, distinct, "pos", ["hotel"]))

    def test_equivalent_unicode_spelling_cannot_replay_an_earlier_point(self):
        previous = dict(points=["Café"])
        repeated = dict(new, points=["CAFE\u0301"])
        self.assertTrue(check.review(previous, repeated, "pos", ["hotel"]))

    def test_cosmetic_edits_cannot_replay_english_or_urdu_copy(self):
        for previous, changed in [
            ("Old printer sample.", " OLD printer sample! "),
            ("اعلان پڑھ لیا۔", "اعلان پڑھ لیا؟"),
            ("Receipt ready", "Receipt\u200b ready…"),
            ("اعلان پڑھ لیا", "\u200fاعلان پڑھ لیا۔"),
        ]:
            with self.subTest(changed=changed):
                self.assertTrue(check.review(dict(points=[previous]), dict(new, points=[changed]), "pos", ["hotel"]))

    def test_repeated_points_and_only_invisible_copy_are_held(self):
        for points in [["New benefit", "New benefit."], ["\u200b۔"]]:
            self.assertTrue(check.review(old, dict(new, points=points), "pos", ["hotel"]))

    def test_meaningful_numbers_and_joiners_remain_distinct(self):
        for points in [["Version 1.2", "Version 12"], ["Save 5%", "Save 5"], ["می\u200cرود", "میرود"]]:
            self.assertFalse(check.review(old, dict(new, points=points), "pos", ["hotel"]))

    def test_review_all_pinned_releases_even_after_a_clean_base(self):
        base, head, first, second = (letter * 40 for letter in "abcd")
        args = ["check", base, head, "pos", "--category", "hotel",
                "--prior-release", first, "--prior-release", second]
        notices = {base: old, head: new, first: old, second: dict(points=[" NEW  benefit! "])}
        with patch.object(sys, "argv", args), patch.object(check, "committed_notice", side_effect=notices.__getitem__):
            self.assertEqual(1, check.main())
            notices[second] = dict(points=["Different benefit"])
            self.assertEqual(0, check.main())
            notices[head] = dict(new, audience="all")
            self.assertEqual(1, check.main())

    def test_unreadable_prior_release_blocks_review(self):
        args = ["check", "a"*40, "b"*40, "pos", "--category", "hotel", "--prior-release", "main"]
        with patch.object(sys, "argv", args), patch.object(check, "committed_notice",
                side_effect=[old, new, ValueError("unpinned history")]) as read:
            with self.assertRaises(SystemExit) as error:
                check.main()
            self.assertEqual(2, error.exception.code)
            self.assertEqual(3, read.call_count)

    def test_no_implicit_whole_product(self):
        with patch.object(sys, "argv", ["check", "a"*40, "b"*40, "pos"]):
            with self.assertRaises(SystemExit) as error:
                check.main()
            self.assertEqual(2, error.exception.code)

    def test_explicit_empty_target_cannot_pass_as_whole_product(self):
        old_copy = "title: Earlier\naudience: pos\nbody: Earlier benefit\ncategories:\n"
        current = "title: Current\naudience: pos\nbody: Current benefit\n"
        args = ["check", "a"*40, "b"*40, "pos", "--whole-product"]
        for suffix, expected in [("", 0), ("# categories: ignored", 0), ("category: ''", 1),
                                 ('category: "   "', 1), ("categories:\n", 1),
                                 ('categories:\n  - "  "', 1)]:
            files = ["deploy/elaan.yml", old_copy, "deploy/elaan.yml", current + suffix]
            with self.subTest(suffix=suffix), patch.object(sys, "argv", args), patch.object(
                    check.subprocess, "check_output", side_effect=files):
                self.assertEqual(expected, check.main())

    def test_internal_history_requires_a_real_earlier_notice(self):
        parent = "a" * 40
        policy = '{"mode":"internal","base":"' + parent + '","reason":"Admin"}'
        files = ["", "deploy/elaan-policy.json", parent, policy]
        with patch.object(check.subprocess, "check_output", side_effect=files):
            internal = check.committed_notice("b"*40)
        args = ["check", "b"*40, "c"*40, "pos", "--category", "hotel"]
        with patch.object(sys, "argv", args), patch.object(check, "committed_notice", side_effect=[internal, new]):
            self.assertEqual(1, check.main())
        with patch.object(sys, "argv", args + ["--prior-release", parent]), patch.object(
                check, "committed_notice", side_effect=[internal, new, old]):
            self.assertEqual(0, check.main())

    def test_only_unambiguous_pinned_files(self):
        with self.assertRaises(ValueError):
            check.committed_notice("main")
        for paths in ["", "deploy/elaan.yml\ndeploy/elaan.yaml\n"]:
            with patch.object(check.subprocess, "check_output", return_value=paths):
                with self.assertRaises(ValueError):
                    check.committed_notice("a"*40)


if __name__ == "__main__":
    unittest.main()
