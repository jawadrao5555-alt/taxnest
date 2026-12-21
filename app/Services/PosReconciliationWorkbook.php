<?php

namespace App\Services;

use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/** Streaming OOXML from captured typed CSV rows. No formula or macro cells. */
final class PosReconciliationWorkbook
{
    private const SHEET_ROWS = 1048576;
    private const CELL_UNITS = 32767;

    public static function build(string $typedPath, string $directory, int $expectedRows): string
    {
        $source = fopen($typedPath, 'rb');
        if (!$source) throw new \RuntimeException('Reconciliation workbook source is unavailable.');

        $sheets = [];
        $output = null;
        $written = 0;
        try {
            while (($line = fgets($source)) !== false) {
                $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($row) || !array_is_list($row)) {
                    throw new \UnexpectedValueException('Reconciliation workbook encountered an invalid source row.');
                }
                $n = $written % self::SHEET_ROWS + 1;
                if ($n === 1) {
                    if (is_resource($output)) self::finishSheet($output);
                    $path = $directory.'/sheet-'.(count($sheets) + 1).'.xml';
                    $output = fopen($path, 'xb');
                    if (!$output) throw new \RuntimeException('Cannot create reconciliation worksheet.');
                    $sheets[] = $path;
                    self::write($output, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
                }
                $xml = '<row r="'.$n.'">';
                foreach ($row as $column => $value) {
                    $ref = self::column($column).$n;
                    $number = is_int($value) || is_float($value)
                        ? json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION) : null;
                    // Excel rounds numbers past 15 significant digits. Keep
                    // longer exact identifiers/amounts as text, not rounded cells.
                    if ($number !== null && strlen(ltrim(preg_replace('/[^0-9]/', '', preg_split('/e/i', $number)[0]), '0')) <= 15) {
                        $xml .= '<c r="'.$ref.'" t="n"><v>'.$number.'</v></c>';
                    } else {
                        $xml .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.self::string($number ?? (string) $value).'</t></is></c>';
                    }
                }
                self::write($output, $xml.'</row>');
                ++$written;
            }
            if ($written !== $expectedRows || $sheets === []) {
                throw new \UnexpectedValueException('Workbook records do not match the sealed reconciliation manifest.');
            }
            self::finishSheet($output);
            $output = null;
        } finally {
            fclose($source);
            if (is_resource($output)) fclose($output);
        }

        $file = $directory.'/reconciliation.xlsx';
        $zipOut = fopen($file, 'xb');
        if (!$zipOut) throw new \RuntimeException('Cannot seal reconciliation workbook.');
        try {
            $zip = new ZipStream(outputStream: $zipOut, defaultCompressionMethod: CompressionMethod::DEFLATE, sendHttpHeaders: false);
            $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
            $workbook = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
            $relationships = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
            foreach ($sheets as $i => $path) {
                $n = $i + 1;
                $entry = 'xl/worksheets/sheet'.$n.'.xml';
                $types .= '<Override PartName="/'.$entry.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                $workbook .= '<sheet name="Reconciliation '.$n.'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
                $relationships .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
                $zip->addFileFromPath($entry, $path);
            }
            $zip->addFile('[Content_Types].xml', $types.'</Types>');
            $zip->addFile('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFile('xl/workbook.xml', $workbook.'</sheets></workbook>');
            $zip->addFile('xl/_rels/workbook.xml.rels', $relationships.'</Relationships>');
            $zip->finish();
            if (!fflush($zipOut)) throw new \RuntimeException('Cannot flush reconciliation workbook.');
        } finally {
            fclose($zipOut);
            foreach ($sheets as $sheet) unlink($sheet);
        }

        return $file;
    }

    private static function finishSheet($out): void
    {
        self::write($out, '</sheetData></worksheet>');
        if (!fflush($out)) throw new \RuntimeException('Cannot flush reconciliation worksheet.');
        fclose($out);
    }

    private static function write($out, string $xml): void
    {
        if (fwrite($out, $xml) !== strlen($xml)) throw new \RuntimeException('Cannot write full workbook bytes.');
    }

    private static function string(string $value): string
    {
        if (strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) / 2 > self::CELL_UNITS) {
            throw new \UnexpectedValueException('An Excel cell exceeds 32,767 character units; use the complete CSV.');
        }
        // OOXML escapes control codepoints. Escape any literal lookalike before
        // translating the real controls so Excel restores the original text.
        $value = preg_replace('/_x([0-9a-fA-F]{4})_/', '_x005F_x$1_', $value);
        $value = preg_replace_callback('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', fn ($m) => sprintf('_x%04X_', ord($m[0])), $value);

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function column(int $index): string
    {
        if ($index < 0 || $index >= 16384) {
            throw new \UnexpectedValueException('The report exceeds Excel column capacity; use the complete CSV.');
        }
        $result = '';
        do {
            $result = chr(ord('A') + $index % 26).$result;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);

        return $result;
    }
}
