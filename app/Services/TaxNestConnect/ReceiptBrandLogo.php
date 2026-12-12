<?php

namespace App\Services\TaxNestConnect;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Only pixels from a decoded raster survive. No original bytes, filenames or URLs are stored. */
final class ReceiptBrandLogo
{
    public const MAX_INPUT = 262144;
    public const MAX_OUTPUT = 24576;
    public const WIDTH = 256;
    public const HEIGHT = 96;

    public static function normalize(UploadedFile $file): string
    {
        abort_unless(function_exists('imagecreatefromstring') && function_exists('imagepng'), 503, 'Raster processing unavailable.');
        if (! $file->isValid() || ! $file->getSize() || $file->getSize() > self::MAX_INPUT) {
            self::invalid();
        }
        $bytes = file_get_contents($file->getPathname(), false, null, 0, self::MAX_INPUT + 1);
        $size = is_string($bytes) && strlen($bytes) <= self::MAX_INPUT ? @getimagesizefromstring($bytes) : false;
        if (! $size || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)
            || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > 1600 || $size[0] * $size[1] > 1600000) {
            self::invalid();
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source || imagesx($source) !== $size[0] || imagesy($source) !== $size[1]) {
            self::invalid();
        }
        $scale = min(1, self::WIDTH / $size[0], self::HEIGHT / $size[1]);
        $w = max(1, (int) round($size[0] * $scale));
        $h = max(1, (int) round($size[1] * $scale));
        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        imagetruecolortopalette($canvas, false, 64);
        ob_start();
        try {
            $ok = imagepng($canvas, null, 9);
        } finally {
            $png = ob_get_clean();
        }
        if (! $ok || ! $png || strlen($png) > self::MAX_OUTPUT) {
            self::invalid();
        }
        return $png;
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['logo' => 'Use a PNG or JPEG up to 256 KiB, 1600 pixels on either side and 1.6 megapixels.']);
    }
}
