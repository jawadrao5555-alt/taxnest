"""Source checks for the native Caller screens, without signing or running an APK."""
from pathlib import Path
import unittest
from xml.etree import ElementTree as ET

SRC = Path(__file__).resolve().parents[2] / 'caller-app/app/src'
ANDROID = '{http://schemas.android.com/apk/res/android}'
SCREENS = ('login', 'main', 'lan_pair', 'notification_disclosure')


def screen(name):
    flavor = 'notif' if name == 'notification_disclosure' else 'main'
    return ET.parse(SRC / flavor / f'res/layout/activity_{name}.xml').getroot()


class CallerDesign(unittest.TestCase):
    def test_controls_can_grow_with_font_size(self):
        for name in SCREENS:
            root = screen(name)
            self.assertEqual(root.tag, 'ScrollView', name)
            for view in root.iter():
                if view.tag not in ('Button', 'EditText'):
                    continue
                with self.subTest(screen=name, control=view.get(ANDROID + 'id')):
                    self.assertEqual(view.get(ANDROID + 'layout_height'), 'wrap_content')
                    self.assertGreaterEqual(int(view.attrib[ANDROID + 'minHeight'].removesuffix('dp')), 48)

    def test_language_buttons_share_full_width(self):
        for name in ('login', 'main', 'lan_pair'):
            picker = screen(name).find(".//include[@layout='@layout/view_lang_switch']")
            self.assertIsNotNone(picker, name)
            self.assertEqual(picker.get(ANDROID + 'layout_width'), 'match_parent', name)
        layout = ET.parse(SRC / 'main/res/layout/view_lang_switch.xml').getroot()
        self.assertEqual({v.get(ANDROID + 'id') for v in layout},
                         {'@+id/langEn', '@+id/langRur', '@+id/langUr'})
        self.assertTrue(all(v.get('style') == '@style/LangPill' for v in layout))
        style = ET.parse(SRC / 'main/res/values/styles.xml').find("style[@name='LangPill']")
        items = {i.get('name'): i.text for i in style}
        self.assertEqual(items['android:layout_width'], '0dp')
        self.assertGreater(float(items['android:layout_weight']), 0)
        self.assertGreaterEqual(int(items['android:minHeight'].removesuffix('dp')), 48)

    def test_both_consent_choices_remain_visible(self):
        root = screen('notification_disclosure')
        for action in ('agree', 'decline'):
            button = root.find(f".//Button[@{ANDROID}id='@+id/{action}Btn']")
            self.assertIsNotNone(button)
            self.assertEqual(button.get(ANDROID + 'text'), '@string/disclosure_' + action)
            self.assertEqual(button.get(ANDROID + 'visibility', 'visible'), 'visible')
            self.assertEqual(button.get(ANDROID + 'enabled', 'true'), 'true')


if __name__ == '__main__':
    unittest.main()
