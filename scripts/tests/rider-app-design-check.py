"""Offline resource contracts for the Rider list and delivery confirmation."""
from pathlib import Path
import re
import unittest
import xml.etree.ElementTree as ET

APP = Path(__file__).resolve().parents[2] / "rider-app/app/src/main"
RES = APP / "res"
A = "{http://schemas.android.com/apk/res/android}"


def views(name):
    """Resolve Android includes so both screens are checked as inflated."""
    result = {}
    for element in ET.parse(RES / "layout" / (name + ".xml")).iter():
        if element.tag == "include":
            children = views(element.get("layout").split("/")[-1])
        elif A + "id" in element.attrib:
            children = {element.get(A + "id").split("/")[-1]: element}
        else:
            continue
        if result.keys() & children.keys():
            raise ValueError(f"Duplicate view ID in {name}")
        result.update(children)
    return result


class RiderDeliveryDesign(unittest.TestCase):
    def test_collection_and_destination(self):
        for layout, address in (("item_delivery", "address"), ("dialog_delivery_confirm", "dialogAddress")):
            screen = views(layout)
            for name in ("amount", "paymentMethod", address):
                self.assertEqual(screen[name].tag, "TextView")
                self.assertIsNone(screen[name].get(A + "ellipsize"))
                self.assertIsNone(screen[name].get(A + "maxLines"))

    def test_touch_targets_and_visibility(self):
        row = views("item_delivery")
        dialog = views("dialog_delivery_confirm")
        for name in ("phone", "address", "navigateBtn", "billPreviewBtn", "deliveredBtn",
                     "deliveryCashReceived", "placeLabel", "placeHome", "placeBusiness", "placeOther"):
            field = row[name] if name in row else dialog[name]
            self.assertGreaterEqual(int(field.get(A + "minHeight", "0dp")[:-2]), 48, name)
            self.assertEqual(field.get(A + "layout_height"), "wrap_content", name)
        for name in ("navigateBtn", "billPreviewBtn", "deliveredBtn", "proximityChip", "arrivalBanner"):
            self.assertEqual(row[name].get(A + "visibility"), "gone", name)
        for name in ("cashEntryLabel", "deliveryCashReceived", "dialogAddress"):
            self.assertEqual(dialog[name].get(A + "visibility"), "gone", name)
        self.assertEqual(dialog["deliveryCashReceived"].get(A + "inputType"), "numberDecimal")
        self.assertEqual(dialog["cashEntryLabel"].get(A + "labelFor"), "@id/deliveryCashReceived")
        self.assertEqual(dialog["placeLabel"].get(A + "maxLength"), "80")

    def test_nullable_assignment_and_collection_contract(self):
        source = (APP / "java/pk/taxnest/rider/MainActivity.kt").read_text()
        for field in ("customer_name", "customer_phone", "maps_url", "address"):
            self.assertIn(f'previewValue(item, "{field}").orEmpty()', source)
            self.assertNotIn(f'item.optString("{field}")', source)
        for view in ("row", "dialogView"):
            self.assertIn(f"bindCollectionSummary({view}, item)", source)
        self.assertIn('val noCollection = item.optBoolean("is_prepaid")', source)
        self.assertIn('noCollection -> getString(R.string.delivery_no_cash)', source)
        self.assertIn('item.optBoolean("delivery_cash_entry") && cashDue != null', source)

    def test_stationary_delivery_and_gps_retry(self):
        source = (APP / "java/pk/taxnest/rider/MainActivity.kt").read_text()
        for name in ("reviewRejectedGps", "showDeliveryConfirmDialog"):
            dialog = source.split(f"private fun {name}(", 1)[1].split("private fun ", 1)[0]
            self.assertIn("prepareDeliveryDialog(dialog, token)", dialog)
        prepare = source.split("private fun prepareDeliveryDialog(", 1)[1].split("private fun ", 1)[0]
        self.assertIn("getCurrentLocation(", prepare)
        self.assertIn("signal.cancel()", prepare)
        self.assertNotIn("submitDelivery(", prepare)
        submit = source.split("private fun submitDelivery(", 1)[1].split("private fun ", 1)[0]
        self.assertLess(submit.index("rejected != null && !Prefs.duty(this)"), submit.index("DeliveryOutbox.recapture"))
        self.assertIn("Prefs.duty(this) && Prefs.token(this) == token", submit)
        self.assertIn("capturedAtMs = capAt", submit)

    def test_localized_actions_and_amounts(self):
        strings = [{s.get("name"): s.text for s in ET.parse(RES / folder / "strings.xml").findall("string")}
                   for folder in ("values", "values-en")]
        for name in ("phone_prefix", "address_prefix", "delivered_btn", "navigate_btn", "delivery_cash_due",
                     "delivery_collection", "delivery_no_cash", "delivery_amount_unavailable", "delivery_cash_received",
                     "delivery_retry_gps", "delivery_waiting_sync", "delivery_gps_rejected",
                     "delivery_saved_amount", "delivery_gps_review", "delivery_retry_duty",
                     "delivery_cash_hint", "delivery_cash_invalid", "amount_fmt", "delivered_confirm_msg"):
            urdu, english = [locale[name] for locale in strings]
            self.assertRegex(urdu, r"[\u0600-\u06ff]")
            self.assertRegex(english, r"[A-Za-z]")
            self.assertEqual(re.findall(r"%\d+\$s", urdu), re.findall(r"%\d+\$s", english))


if __name__ == "__main__":
    unittest.main()
