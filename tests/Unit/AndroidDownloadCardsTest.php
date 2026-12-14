<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../scripts/verify-android-cards.php';

final class AndroidDownloadCardsTest extends TestCase
{
    private function fixture(): array
    {
        $html = '<html><head><meta charset="utf-8"></head><body>';
        $rows = [];
        foreach ([
            'pos' => ['PRA POS', '1.2.0'],
            'fbr-pos' => ['FBR POS', '1.2.0'],
            'di' => ['Digital Invoices', '1.0.3'],
            'waiter' => ['Waiter', '1.0.4'],
            'caller' => ['Caller', '1.7.1'],
            'rider' => ['Rider', '1.7.3'],
            'caller-plus' => ['Caller+', '1.7.1'],
        ] as $slug => [$title, $version]) {
            $name = "taxnest-$slug.apk";
            $rows[] = compact('name', 'version');
            $link = "<a href=\"https://taxnest.pk/downloads/$name\">Download</a>";
            $tag = $slug === 'caller-plus' ? 'h4' : 'h3';
            $html .= "<div><$tag>TaxNest $title</$tag><p>Android · v$version · APK</p>";
            $html .= ($tag === 'h4' ? $link : "<div>$link</div>").'</div>';
        }

        return [$html.'</body></html>', ['artifacts' => array_reverse($rows)]];
    }

    public function test_matches_all_cards_independent_of_manifest_order(): void
    {
        [$html, $manifest] = $this->fixture();
        $this->expectNotToPerformAssertions();
        verifyAndroidCards($html, $manifest);
    }

    public function test_rejects_stale_card_even_when_another_card_has_the_correct_version(): void
    {
        [$html, $manifest] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('taxnest-pos.apk missing or mismatched version');
        verifyAndroidCards(preg_replace('/v1\.2\.0/', 'v1.1.1', $html, 1), $manifest);
    }

    public function test_rejects_swapped_caller_links_even_at_identical_versions(): void
    {
        [$html, $manifest] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('taxnest-caller-plus.apk wrong product name');
        verifyAndroidCards(strtr($html, ['caller.apk' => 'caller-plus.apk', 'caller-plus.apk' => 'caller.apk']), $manifest);
    }

    public function test_rejects_abbreviated_di_heading(): void
    {
        [$html, $manifest] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('taxnest-di.apk wrong product name');
        verifyAndroidCards(str_replace('Digital Invoices', 'DI App', $html), $manifest);
    }

    public function test_rejects_noncanonical_link(): void
    {
        [$html, $manifest] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('taxnest-rider.apk missing or duplicate canonical link');
        verifyAndroidCards(str_replace('/downloads/taxnest-rider.apk', '/old/rider.apk', $html), $manifest);
    }
}
