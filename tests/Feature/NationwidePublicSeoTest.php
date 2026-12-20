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

    private function parseHtml(string $html): DOMXPath
    {
        $document = new DOMDocument;
        // Declare encoding explicitly for HTML4's DOM parser.
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);

        return new DOMXPath($document);
    }
}
