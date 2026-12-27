<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\HotelPricingService;
use App\Support\PosTaxCardPreview;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class PosTaxCardPreviewTest extends TestCase
{
    public function test_hotel_samples_match_quotes_without_saving_a_company(): void
    {
        $company = new class extends Company {
            public string $sampleMode;

            public function posTaxPricingMode(): string
            {
                return $this->sampleMode;
            }
        };
        foreach ([[16, 8], [0, 8], [8, 8], [8, 16], [16.25, 7.5]] as [$cash, $card]) {
            $company->pos_tax_rate_cash = $cash;
            $company->pos_tax_rate_card = $card;
            foreach (['exclusive', 'inclusive', 'inclusive_card_save'] as $mode) {
                $company->sampleMode = $mode;
                foreach (['cash' => $cash, 'card' => $card] as $method => $rate) {
                    $quote = HotelPricingService::quote($company, 1000, 0, $method);
                    $this->assertSame($quote['total'], PosTaxCardPreview::total(1000, $mode, $cash, $rate));
                }
            }
        }
        $this->assertSame(1000.0, PosTaxCardPreview::total(1000, 'inclusive_card_save', 0, 8));
        $this->assertSame(931.0, PosTaxCardPreview::total(1000, 'inclusive_card_save', 16, 8));
        $this->assertSame(1074.0, PosTaxCardPreview::total(1000, 'inclusive_card_save', 8, 16));
    }

    public function test_receipt_totals_preserve_saved_amounts_and_fractional_rate(): void
    {
        app()->setLocale('en');
        foreach (['58mm', '80mm'] as $width) {
            // Render only the two existing money tables, without invoking any printer.
            $source = file_get_contents(resource_path("views/pos/receipts/receipt_{$width}.blade.php"));
            $begin = strrpos(substr($source, 0, strpos($source, '@if(($showTaxLines || $rcptCardSave)')), '<table class="totals-table">');
            $end = strpos($source, '</table>', strpos($source, "@include('pos.hotel._receipt-settlement')"));
            $this->assertNotFalse($begin);
            $this->assertNotFalse($end);
            $html = Blade::render(substr($source, $begin, $end + 8 - $begin), [
                'showTaxLines' => true, 'rcptCardSave' => true, 'rcptInclusive' => true,
                'optionVisible' => static fn ($key) => true, 'rcptSubtotal' => 1000,
                'hotelCreditSummary' => null,
                'transaction' => (object) [
                    'discount_type' => 'fixed', 'discount_amount' => 100, 'tax_rate' => '7.50',
                    'tax_amount' => 58.19, 'total_amount' => 834, 'payment_method' => 'card',
                    'rider_collection_amount' => 34, 'hotel_money_from_folio' => false,
                ],
            ], true);
            $this->assertStringContainsString('7.5%', $html);
            $this->assertStringContainsString('58.19', $html);
            $this->assertStringContainsString('834.00', $html);
            $this->assertStringContainsString('800.00', $html);
            $this->assertSame(1, substr_count($html, '100.00'));
            $this->assertStringNotContainsStringIgnoringCase('card discount', $html);
        }
    }
}
