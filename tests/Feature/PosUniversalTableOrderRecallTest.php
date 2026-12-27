<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * PRA sale-screen table recall regression coverage.
 *
 * Table-status and by-table are separate MySQL result sets: one can carry an
 * integer order id while the other carries the same id as a string.  Matching
 * must normalize both values, and a failed match must not silently recall the
 * first (possibly different) order returned for a multi-order table.
 */
class PosUniversalTableOrderRecallTest extends TestCase
{
    public function test_occupied_table_open_edit_normalizes_mysql_order_ids_without_sibling_fallback(): void
    {
        $blade = file_get_contents(resource_path('views/pos/universal.blade.php'));
        $this->assertNotFalse($blade);

        $boardViewEdit = $this->methodBody($blade, 'async boardViewEdit()');
        $directOpen = $this->methodBody($blade, 'async directOpenTable(t)');

        // Direct open still uses its inline numeric match. The popup delegates to
        // the exact string matcher so large decimal IDs cannot alias a sibling.
        $this->assertStringContainsString(
            'list.find(o => Number(o.id) === Number(t.order.id))',
            $directOpen
        );
        $read = $this->methodBody($blade, 'boardReadOrder(list, tableId, orderId) {');
        $this->assertStringContainsString('tableId = String(t.id), orderId = String(t.order.id)', $boardViewEdit);
        $this->assertStringContainsString('this.boardMenuCurrent(seq, tableId, orderId)', $boardViewEdit);
        $this->assertStringContainsString('if (!current()) return;', $boardViewEdit);
        $this->assertStringContainsString('const match = this.boardReadOrder(orders, tableId, orderId);', $boardViewEdit);
        $this->assertStringContainsString("const ord = match?.items.length && match.source !== 'waiter' ? match : null;", $boardViewEdit);
        $this->assertStringContainsString('const matches = list.filter(', $read);
        $this->assertStringContainsString("typeof o.id === 'string' || Number.isSafeInteger(o.id)", $read);
        $this->assertStringContainsString('String(o.id) === orderId', $read);
        $this->assertStringContainsString('if (matches.length !== 1) return null;', $read);
        $this->assertStringContainsString('String(order.table_id) !== tableId', $read);
        $this->assertStringContainsString('String(order.table.id) !== tableId', $read);

        foreach ([$boardViewEdit, $directOpen, $read] as $method) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b(?:list|orders|arr)\s*\[\s*0\s*\]/',
                $method,
                'A failed match must not load another open order from the same table.'
            );
        }
    }

    public function test_boot_prefers_explicit_order_but_keeps_the_occupied_table_rescue_fallback(): void
    {
        $blade = file_get_contents(resource_path('views/pos/universal.blade.php'));
        $this->assertNotFalse($blade);

        $autoRecall = $this->methodBody($blade, 'async autoRecallFromUrl()');
        $this->assertStringContainsString('if (!rid) return this.autoOpenPreselectedTable();', $autoRecall);
        $this->assertStringContainsString(
            'this.heldOrders.find(o => Number(o.id) === Number(rid))',
            $autoRecall
        );
        $this->assertStringContainsString('if (!ord) return this.autoOpenPreselectedTable();', $autoRecall);

        // Keep tenant-selected click behavior intact: OFF continues to open the
        // action menu; ON alone uses the explicit direct-edit path.
        $selectTable = $this->methodBody($blade, 'async selectTable(table, opts)');
        $this->assertStringContainsString(
            'if (this.tableClickDirectOpen) { await this.directOpenTable(table); } else { this.openBoardMenu(table); }',
            $selectTable
        );
    }

    public function test_occupied_table_popup_items_are_readable_and_actions_stay_wired(): void
    {
        $blade = file_get_contents(resource_path('views/pos/universal.blade.php'));
        $this->assertNotFalse($blade);

        $this->assertStringContainsString('max-h-36 overflow-y-auto', $blade);
        $this->assertStringContainsString('min-w-0 flex-1 text-sm font-bold leading-snug', $blade);
        $this->assertStringContainsString('text-sm font-extrabold tabular-nums', $blade);
        $this->assertStringContainsString('flex-shrink-0 whitespace-nowrap', $blade);

        foreach (['boardViewEdit()', "boardProofBill('cash')", "boardProofBill('card')", 'toggleOnlinePayment(boardMenuTable.order, true)', 'boardAskFinal()'] as $action) {
            $this->assertStringContainsString('@click="' . $action . '"', $blade);
        }
    }

    private function methodBody(string $blade, string $signature): string
    {
        $start = strpos($blade, $signature);
        $this->assertNotFalse($start, "{$signature} not found");

        $next = strpos($blade, "\n        },", $start);
        $this->assertNotFalse($next, "end of {$signature} not found");

        return substr($blade, $start, $next - $start);
    }
}
