<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class PosDineInAmountTypographyTest extends TestCase
{
    public function test_picker_and_board_keep_existing_amount_bindings_readable(): void
    {
        $view = file_get_contents(__DIR__.'/../../resources/views/pos/universal.blade.php');
        $this->assertIsString($view);
        $labels = [
            "incomingForTable(t).waiter + ' • Rs ' + Math.round(incomingForTable(t).total_amount).toLocaleString()",
            'tableOrderLine(t)',
            'boardTileSub(t)',
        ];

        foreach ($labels as $binding) {
            $pattern = '~<span\b[^>]*\bx-text="'.preg_quote($binding, '~').'"[^>]*>~';
            $this->assertSame(1, preg_match_all($pattern, $view, $matches), $binding);
            $span = $matches[0][0];
            $this->assertStringContainsString('style="overflow-wrap:anywhere;"', $span, $binding);
            if ($binding === 'boardTileSub(t)') {
                $this->assertMatchesRegularExpression(
                    "~:class=\"t\.order \? '([^']+)' : 'text-\[10px\] truncate font-medium opacity-90'\"~",
                    $span
                );
                $span = explode("'", $span)[1];
            }
            foreach (['text-sm', 'font-bold', 'tabular-nums', 'whitespace-normal'] as $style) {
                $this->assertStringContainsString($style, $span, $binding);
            }
            $this->assertStringNotContainsString('truncate', $span, $binding);
        }
    }
}
