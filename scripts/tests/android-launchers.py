"""Run with python3 scripts/tests/android-launchers.py. No SDK or signed APK required."""
from pathlib import Path
import unittest
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parents[2]
A = '{http://schemas.android.com/apk/res/android}'
APPS = (
    ('pos', 'main', 'TaxNest PRA POS'),
    ('fbr-pos', 'main', 'TaxNest FBR POS'),
    ('di', 'main', 'TaxNest Digital Invoices'),
    ('waiter', 'main', 'TaxNest Waiter'),
    ('rider', 'main', 'TaxNest Rider'),
    ('caller', 'sim', 'TaxNest Caller'),
    ('caller', 'plus', 'TaxNest Caller+'),
)


def resource(src, flavor, path):
    # A flavor may replace an individual drawable while sharing the adaptive wrapper.
    override = src / flavor / 'res' / path
    return override if override.is_file() else src / 'main' / 'res' / path


def luminance(rgb):
    values = [int(rgb[i:i + 2], 16) / 255 for i in (1, 3, 5)]
    linear = [v / 12.92 if v <= .04045 else ((v + .055) / 1.055) ** 2.4 for v in values]
    return sum(c * w for c, w in zip(linear, (.2126, .7152, .0722)))


class Launchers(unittest.TestCase):
    def test_fleet(self):
        seen = {}
        for app, flavor, expected in APPS:
            src = ROOT / (app + '-app') / 'app/src'
            with self.subTest(app=expected):
                manifest = ET.parse(src / 'main/AndroidManifest.xml').find('application')
                strings = {}
                for layer in ('main', flavor):
                    for path in (src / layer / 'res/values').glob('*.xml'):
                        strings.update((s.get('name'), s.text) for s in ET.parse(path).findall('string'))
                label = manifest.get(A + 'label')
                while label.startswith('@string/'):
                    label = strings.pop(label.split('/')[1])
                self.assertEqual(label, expected)
                for attr in ('icon', 'roundIcon'):
                    name = manifest.get(A + attr).removeprefix('@mipmap/') + '.xml'
                    for api in (26, 33):
                        wrapper = resource(src, flavor, f'mipmap-anydpi-v{api}/{name}')
                        icon = ET.parse(wrapper).getroot()
                        self.assertEqual(icon.tag, 'adaptive-icon')
                        for layer in (['foreground', 'background'] + (['monochrome'] if api >= 33 else [])):
                            target = icon.find(layer).get(A + 'drawable').removeprefix('@') + '.xml'
                            drawable = resource(src, flavor, target)
                            self.assertTrue(drawable.is_file(), str(drawable))
                            if layer != 'background':
                                self.check_artwork(drawable, expected, (attr, api, layer), seen)
                    legacy = resource(src, flavor, 'mipmap-anydpi/' + name)
                    self.check_artwork(legacy, expected, (attr, 24, 'legacy'), seen)

    def check_artwork(self, path, app, mode, seen):
        vector = ET.parse(path).getroot()
        self.assertEqual(vector.tag, 'vector')
        geometry = tuple(p.get(A + 'pathData') for p in vector.iter('path'))
        self.assertTrue(geometry)
        self.assertEqual(seen.setdefault((mode, geometry), app), app, f'duplicate glyph in {mode}')
        if mode[-1] == 'monochrome':
            return  # Android supplies the themed icon colors.
        # Both legacy and adaptive artwork end with the backing path and outlined letters.
        background, lettering = vector.find('group')[-2:]
        self.assertEqual(background.tag, 'path')
        self.assertEqual(lettering.tag, 'group')
        letters = list(lettering.iter('path'))
        self.assertEqual(len(letters), len('TaxNest'))
        bg = luminance(background.get(A + 'fillColor'))
        for letter in letters:
            fg = luminance(letter.get(A + 'fillColor'))
            self.assertGreaterEqual((max(bg, fg) + .05) / (min(bg, fg) + .05), 4.5, str(path))


if __name__ == '__main__':
    unittest.main()
