<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NationwidePublicSeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_marketing_pages_have_distinct_metadata_and_primary_canonicals(): void
    {
        $this->withoutVite();

        $pages = [
            '/' => 'FBR Digital Invoicing, POS & ERP Software Pakistan | TaxNest',
            '/compare' => 'Compare FBR Invoicing, POS & ERP Software | TaxNest',
            '/digital-invoice' => 'FBR Digital Invoicing Software Pakistan | TaxNest',
            '/pos' => 'PRA POS Software for Restaurants & Punjab Businesses | TaxNest',
            '/fbr-pos-landing' => 'FBR POS Software for Retailers in Pakistan | TaxNest',
            '/nest-erps' => \App\Support\NestErps::LABEL.' | Hospital, Lab & School ERP Pakistan',
            '/product-guide' => 'Product guide, demos & getting started — TaxNest',
        ];

        $descriptions = [];
        foreach ($pages as $path => $title) {
            $response = $this->get($path)->assertOk();
            $xpath = $this->parseHtml($response->getContent());

            $this->assertSame($title, $xpath->evaluate('string(//head/title)'), $path);
            $this->assertSame(1, $xpath->query('//head/link[@rel="canonical"]')->length, $path);
            $this->assertSame('https://taxnest.pk'.$path, $xpath->evaluate('string(//head/link[@rel="canonical"]/@href)'), $path);
            $description = $xpath->evaluate('string(//head/meta[@name="description"]/@content)');
            $this->assertNotEmpty($description, $path);
            $this->assertNotContains($description, $descriptions, $path);
            $descriptions[] = $description;

            $robots = $xpath->evaluate('string(//head/meta[@name="robots"]/@content)');
            $this->assertStringNotContainsString('noindex', strtolower($robots), $path);
            $verification = $xpath->query('//head/meta[@name="google-site-verification"]');
            $this->assertSame($path === '/' ? 1 : 0, $verification->length, $path);
            if ($path === '/') {
                $this->assertNotEmpty($verification->item(0)->getAttribute('content'));
            }

            if (in_array($path, ['/digital-invoice', '/pos', '/fbr-pos-landing', '/nest-erps'], true)) {
                $software = [];
                foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
                    $schema = json_decode($script->textContent, true, 512, JSON_THROW_ON_ERROR);
                    if (($schema['@type'] ?? null) === 'SoftwareApplication') {
                        $software[] = $schema;
                    }
                }
                $this->assertCount(1, $software, $path);
                $this->assertSame('https://taxnest.pk'.$path, $software[0]['url'], $path);
                $this->assertArrayNotHasKey('offers', $software[0], $path);
            }
        }
    }

    public function test_sitemap_promotes_marketing_pages_without_login_pages(): void
    {
        $response = $this->get('/sitemap.xml')->assertOk();
        $response->assertHeader('Content-Type', 'application/xml');

        foreach (['/', '/compare', '/digital-invoice', '/pos', '/fbr-pos-landing', '/nest-erps', '/product-guide', '/our-clients'] as $path) {
            $response->assertSee('<loc>https://taxnest.pk'.$path.'</loc>', false);
        }

        $response->assertDontSee('/pos/login', false);
        $response->assertDontSee('/fbr-pos/login', false);
    }

    public function test_pos_login_pages_remain_accessible_but_are_not_indexed(): void
    {
        $this->withoutVite();

        foreach (['/pos/login', '/fbr-pos/login'] as $path) {
            $response = $this->get($path)->assertOk();
            $xpath = $this->parseHtml($response->getContent());

            $this->assertSame('noindex, follow', $xpath->evaluate('string(//head/meta[@name="robots"]/@content)'), $path);
            $this->assertGreaterThan(0, $xpath->query('//form')->length, $path);
        }
    }

    public function test_retail_faq_distinguishes_acceptance_installation_and_signup(): void
    {
        $this->withoutVite();
        $xpath = $this->parseHtml($this->get('/fbr-pos-landing')->assertOk()->getContent());

        $sale = $xpath->evaluate('normalize-space(//*[@id="fbr-pos-faq-answer-1"])');
        $this->assertStringContainsString('fiscal invoice number', $sale);
        $this->assertStringContainsString('central confirmation', $sale);
        $this->assertStringContainsString('before retrying', $sale);
        $this->assertStringNotContainsString('hospital', strtolower($sale));

        $setup = $xpath->evaluate('normalize-space(//*[@id="fbr-pos-faq-answer-3"])');
        $this->assertStringContainsString('browser', $setup);
        $this->assertStringContainsString('Windows Desktop Agent', $setup);
        $this->assertStringContainsString('local IMS service', $setup);

        $signup = $xpath->evaluate('normalize-space(//*[@id="fbr-pos-faq-answer-4"])');
        $this->assertStringContainsString('does not start live FBR reporting', $signup);
        $this->assertStringContainsString('POS ID', $signup);
        $this->assertGreaterThan(0, $xpath->query('//a[@href="/fbr-pos/register"]')->length);
        $this->assertStringNotContainsString('compliance immediately', $xpath->evaluate('string(//body)'));
    }

    public function test_pra_and_di_faq_markup_matches_the_questions_and_answers_on_screen(): void
    {
        $this->withoutVite();

        foreach (['/pos' => 'pra', '/digital-invoice' => 'di'] as $path => $prefix) {
            $xpath = $this->parseHtml($this->get($path)->assertOk()->getContent());
            $schemas = [];
            foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
                $data = json_decode($script->textContent, true, 512, JSON_THROW_ON_ERROR);
                if (($data['@type'] ?? null) === 'FAQPage') {
                    $schemas[] = $data['mainEntity'];
                }
            }
            $this->assertCount(1, $schemas, $path);
            $buttons = $xpath->query('//button[starts-with(@aria-controls, "'.$prefix.'-faq-answer-")]');
            $this->assertSame(5, $buttons->length, $path);
            $this->assertCount($buttons->length, $schemas[0], $path);
            foreach ($buttons as $index => $button) {
                $id = $button->getAttribute('aria-controls');
                $answers = $xpath->query('//*[@id="'.$id.'"]');
                $this->assertSame(1, $answers->length, $id);
                $entry = $schemas[0][$index];
                $this->assertSame($entry['name'], $xpath->evaluate('normalize-space(./span[1])', $button), $id);
                $this->assertSame($entry['acceptedAnswer']['text'], trim($answers->item(0)->textContent), $id);
            }
        }
    }

    public function test_pra_offline_guidance_separates_kitchen_printing_from_reporting(): void
    {
        $this->withoutVite();
        $xpath = $this->parseHtml($this->get('/pos')->assertOk()->getContent());
        $offline = $xpath->evaluate('normalize-space(//*[@id="pra-faq-answer-3"])');
        foreach (['eligible cash sales', 'enrolled counter', 'valid offline access', 'powered on', 'sync queue', 'configured Desktop Agent', 'kitchen order ticket (KOT)', 'does not confirm PRA acceptance', 'before retrying'] as $term) {
            $this->assertStringContainsString($term, $offline);
        }
        $this->assertStringContainsString('on your plan', $xpath->evaluate('string(//*[@id="pra-faq-answer-2"])'));
    }

    public function test_di_example_and_draft_api_guidance_link_to_current_pricing(): void
    {
        $this->withoutVite();
        $xpath = $this->parseHtml($this->get('/digital-invoice')->assertOk()->getContent());
        $this->assertSame(1, $xpath->query('//*[@id="pricing"]')->length);
        foreach (['excel-import', 'invoice-api'] as $section) {
            $this->assertSame(1, $xpath->query('//*[@id="'.$section.'"]')->length);
            $this->assertGreaterThan(0, $xpath->query('//a[@href="#'.$section.'"]')->length);
            $this->assertGreaterThan(0, $xpath->query('//*[@id="'.$section.'"]//a[@href="#pricing"]')->length);
        }

        $rows = $xpath->query('//*[@id="excel-import"]//tbody/tr');
        $this->assertSame(2, $rows->length);
        $total = 0;
        foreach ($rows as $row) {
            $total += (int) $xpath->evaluate('string(./td[2])', $row) * (int) $xpath->evaluate('string(./td[3])', $row);
        }
        $this->assertGreaterThan(0, $total);
        $example = $xpath->evaluate('string(//*[@id="excel-import"])');
        $this->assertStringContainsString('PKR '.number_format($total), $example);
        $this->assertStringContainsString('source_invoice_number', $example);

        $api = $xpath->evaluate('string(//*[@id="invoice-api"])');
        foreach (['Public API access', '"mode": "draft"', 'omit the mode', 'client_reference', 'GET /api/di/v1/invoices/status'] as $term) {
            $this->assertStringContainsString($term, $api);
        }
    }

    private function parseHtml(string $html): DOMXPath
    {
        $document = new DOMDocument;
        // Declare encoding explicitly for HTML4's DOM parser.
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);

        return new DOMXPath($document);
    }
}
