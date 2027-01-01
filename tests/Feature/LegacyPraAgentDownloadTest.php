<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class LegacyPraAgentDownloadTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.github.com/repos/jawadrao5555-alt/taxnest/releases/tags/pra-legacy-channel';
    private const DOWNLOAD = 'https://taxnest.pk/download/agent?type=legacy-x86';
    private const PAGE = 'https://taxnest.pk/download';
    private const BASE = 'https://github.com/jawadrao5555-alt/taxnest/releases/download/pra-legacy-channel/';

    private function release(string $version = '7.1.1'): array
    {
        $file = "TaxNest-PRA-Agent-Legacy-x86-{$version}-Setup.exe";

        return [
            'tag_name' => 'pra-legacy-channel', 'name' => "TaxNest PRA Legacy {$version}",
            'draft' => false, 'prerelease' => true,
            'assets' => [
                ['name' => $file, 'browser_download_url' => self::BASE.$file, 'digest' => 'sha256:'.str_repeat('a', 64)],
                ['name' => 'legacy.yml', 'browser_download_url' => self::BASE.'legacy.yml'],
            ],
        ];
    }

    private function setupPage(): void
    {
        $this->withoutVite();
        $this->freezeTime();
        Http::preventStrayRequests();
        cache()->put('taxnest_agent_latest_release', ['available' => false], 3600);
    }

    public function test_transient_failure_at_refresh_keeps_the_card_and_exact_redirect_until_recovery(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()->push($this->release())->push([], 503)
            ->push([], 502)->push($this->release('7.1.2'))]);
        $this->get(self::DOWNLOAD)->assertStatus(302);
        $this->travel(59)->seconds();
        $this->get(self::PAGE)->assertOk()->assertSee('id="pra-agent-legacy"', false)
            ->assertSee('data-download-app="legacy"', false)
            ->assertSee('TaxNest PRA POS Desktop Agent (Legacy 32-bit)');
        Http::assertSentCount(1);
        $this->travel(2)->seconds();
        $this->get(self::DOWNLOAD)->assertRedirect($this->release()['assets'][0]['browser_download_url'])
            ->assertHeader('X-Agent-Version', '7.1.1')->assertHeader('X-Agent-SHA256', str_repeat('a', 64));
        $this->get(self::PAGE)->assertOk()->assertSee('id="pra-agent-legacy"', false);
        $this->travel(15)->seconds();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.1');
        $this->travel(15)->seconds();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.2');
        Http::assertSentCount(4);
    }

    public function test_cold_outage_coalesces_requests_then_retries_until_recovery(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()->push([], 503)->push([], 502)->push($this->release())]);
        $this->get(self::DOWNLOAD)->assertStatus(503);
        $this->get(self::PAGE)->assertOk()->assertDontSee('id="pra-agent-legacy"', false);
        Http::assertSentCount(1);
        $this->travel(10)->seconds();
        $this->get(self::DOWNLOAD)->assertStatus(503);
        $this->travel(10)->seconds();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.1');
        Http::assertSentCount(3);
    }

    public function test_connection_and_rate_limits_cannot_extend_original_ten_minute_deadline(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()->push($this->release())->pushFailedConnection()
            ->push([], 429)->push([], 403, ['X-RateLimit-Remaining' => '0'])->push([], 503)]);
        $this->get(self::DOWNLOAD)->assertStatus(302);
        foreach ([60, 30, 509] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.1');
        }
        $this->travel(1)->second();
        $this->get(self::DOWNLOAD)->assertStatus(503);
        Http::assertSentCount(4);
        $this->travel(9)->seconds();
        $this->get(self::DOWNLOAD)->assertStatus(503);
        Http::assertSentCount(5);
    }

    public function test_invalid_or_withdrawn_release_revokes_previous_result_even_on_subsequent_outage(): void
    {
        $this->setupPage();
        $good = $this->release();
        $invalid = [
            [404, []], [403, []], [302, []], [200, []],
            [200, ['draft' => true] + $good], [200, ['prerelease' => false] + $good],
            [200, ['tag_name' => 'other'] + $good],
            [200, ['assets' => [$good['assets'][0]]] + $good],
            [200, ['assets' => [...$good['assets'], $good['assets'][0]]] + $good],
            [200, array_replace_recursive($good, ['assets' => [['digest' => 'bad']]])],
            [200, array_replace_recursive($good, ['assets' => [1 => ['browser_download_url' => 'https://example.invalid']]])],
        ];
        $sequence = Http::sequence();
        foreach ($invalid as [$status, $payload]) {
            $sequence->push($good)->push($payload, $status)->push([], 503);
        }
        Http::fake([self::API => $sequence]);
        foreach ($invalid as $_) {
            $this->get(self::DOWNLOAD)->assertStatus(302);
            $this->travel(61)->seconds();
            $this->get(self::DOWNLOAD)->assertStatus(503);
            $this->get(self::DOWNLOAD)->assertStatus(503);
            $this->travel(10)->seconds();
        }
    }

    public function test_corrupt_cached_redirect_is_never_returned(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()->push($this->release())->push([], 503)]);
        $this->get(self::DOWNLOAD)->assertStatus(302);
        $entry = cache()->get('pra_legacy_download_v2');
        $entry['download']['url'] = 'https://example.invalid/installer.exe';
        cache()->put('pra_legacy_download_v2', $entry, 600);
        $this->get(self::DOWNLOAD)->assertStatus(503);
    }

    public function test_expired_metadata_stays_unavailable_during_reset_and_recovers_once(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()->push($this->release())
            ->push([], 403, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) (now()->timestamp + 720)])
            ->push($this->release('7.1.2'))->push([], 404)->pushFailedConnection()]);
        $this->get(self::DOWNLOAD)->assertStatus(302);
        $this->travel(600)->seconds();
        $this->get(self::DOWNLOAD)->assertStatus(503);
        $this->travel(119)->seconds();
        $this->get(self::PAGE)->assertOk()->assertDontSee('id="pra-agent-legacy"', false);
        $this->get(self::DOWNLOAD)->assertStatus(503);
        Http::assertSentCount(2);
        $this->travel(1)->second();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.2');
        $this->travel(60)->seconds();
        $this->get(self::DOWNLOAD)->assertStatus(503);
        $this->get(self::DOWNLOAD)->assertStatus(503);
        Http::assertSentCount(5);
    }

    public function test_rate_limit_retry_survives_metadata_expiry_without_extending_it(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()->push($this->release())
            ->push([], 429, ['Retry-After' => '120'])->push($this->release('7.1.2'))]);
        $this->get(self::DOWNLOAD)->assertStatus(302);
        $this->travel(540)->seconds();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.1');
        $this->travel(59)->seconds();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.1');
        $this->travel(1)->second();
        $this->get(self::DOWNLOAD)->assertStatus(503);
        Http::assertSentCount(2);
        $this->travel(60)->seconds();
        $this->get(self::DOWNLOAD)->assertHeader('X-Agent-Version', '7.1.2');
        Http::assertSentCount(3);
    }

    public function test_cold_retry_after_date_and_invalid_or_extreme_headers_have_bounded_delays(): void
    {
        $this->setupPage();
        Http::fake([self::API => Http::sequence()
            ->push([], 429, ['Retry-After' => gmdate(DATE_RFC7231, now()->timestamp + 45)])
            ->push([], 403, ['X-RateLimit-Remaining' => '0', 'Retry-After' => '90'])
            ->push([], 429, ['Retry-After' => 'tomorrow', 'X-RateLimit-Reset' => '1'])
            ->push([], 429, ['Retry-After' => str_repeat('9', 30)])
            ->push($this->release())]);
        foreach ([45, 90, 10, 3600] as $i => $seconds) {
            $this->get(self::DOWNLOAD)->assertStatus(503);
            $this->travel($seconds - 1)->seconds();
            $this->get(self::DOWNLOAD)->assertStatus(503);
            Http::assertSentCount($i + 1);
            $this->travel(1)->second();
        }
        $this->get(self::DOWNLOAD)->assertStatus(302);
        Http::assertSentCount(5);
    }
}
