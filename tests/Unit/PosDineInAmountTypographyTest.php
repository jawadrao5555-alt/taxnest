<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PosDineInAmountTypographyTest extends TestCase
{
    public function test_final_payment_emphasizes_the_live_cash_difference(): void
    {
        $view = file_get_contents(__DIR__.'/../../resources/views/pos/universal.blade.php');
        $this->assertIsString($view);
        $this->assertSame(1, preg_match_all('~<p\b[^>]*x-text="boardCashDifferenceText\(\)"[^>]*>~', $view, $matches));
        $line = $matches[0][0];
        $this->assertStringContainsString('aria-live="polite"', $line);
        foreach (['text-lg', 'font-black', 'tabular-nums'] as $style) {
            $this->assertStringContainsString($style, $line);
        }
        $this->assertStringNotContainsString('truncate', $line);

        // Screen Fit scales viewport units. Keep the scroll area inside the padded overlay.
        $this->assertSame(1, preg_match('~<template x-if="boardConfirm">\s*(<div\b[^>]*>)~', $view, $dialog));
        $this->assertStringContainsString('overflow-y-auto', $dialog[1]);
        $this->assertStringContainsString('max-height: 100%', $dialog[1]);
    }

    public function test_picker_and_board_keep_their_original_compact_labels(): void
    {
        $view = file_get_contents(__DIR__.'/../../resources/views/pos/universal.blade.php');
        $this->assertIsString($view);
        $labels = [
            "incomingForTable(t).waiter + ' • Rs ' + Math.round(incomingForTable(t).total_amount).toLocaleString()" => ['text-[9px]', 'font-medium'],
            'tableOrderLine(t)' => ['text-[9px]', 'font-bold'],
            'boardTileSub(t)' => ['text-[10px]', 'font-medium'],
        ];

        foreach ($labels as $binding => $styles) {
            $pattern = '~<span\b[^>]*\bx-text="'.preg_quote($binding, '~').'"[^>]*>~';
            $this->assertSame(1, preg_match_all($pattern, $view, $matches), $binding);
            $span = $matches[0][0];
            foreach ([...$styles, 'truncate'] as $style) {
                $this->assertStringContainsString($style, $span, $binding);
            }
            $this->assertStringNotContainsString('whitespace-normal', $span, $binding);
        }
    }
}
