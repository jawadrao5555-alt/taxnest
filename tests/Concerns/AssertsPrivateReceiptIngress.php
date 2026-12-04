<?php

namespace Tests\Concerns;

/** Simulate metadata supplied by a trusted TLS listener for an already verified synthetic receipt. */
trait AssertsPrivateReceiptIngress
{
    private function assertPrivateReceiptIngress(string $mintUrl, array $mintHeaders, string $readUrl, string $receipt): void
    {
        $previous = config('taxnest-connect-private-ingress.enabled');
        $server = $this->serverVariables;
        $environment = app()->environment();
        $readFlag = config('taxnest-connect-domains.receipts_enabled');

        $merchant = parse_url($readUrl, PHP_URL_HOST);
        $canonical = parse_url($mintUrl, PHP_URL_HOST);
        try {
            $this->app->detectEnvironment(fn () => 'staging');
            config(['taxnest-connect-private-ingress.enabled' => false]);
            $this->withServerVariables(['SSL_TLS_SNI' => $canonical]);
            $this->post($mintUrl, [], $mintHeaders)->assertNotFound()->assertJsonMissingPath('receipt_proof');
            config(['taxnest-connect-private-ingress.enabled' => true]);
            $proof = $this->post($mintUrl, [], $mintHeaders)->assertOk()->json('receipt_proof');
            self::assertIsString($proof);
            $headers = ['Authorization' => 'Bearer '.$proof];
            $this->get($readUrl, $headers)->assertNotFound()->assertHeaderMissing('Set-Cookie');
            $this->withServerVariables(['SSL_TLS_SNI' => $merchant]);
            $this->get('https://'.$merchant.'/admin/login', ['X-Forwarded-Host' => $canonical])->assertNotFound()
                ->assertHeaderMissing('Location')->assertHeaderMissing('Set-Cookie');
            config(['taxnest-connect-private-ingress.enabled' => false]);
            $this->get($readUrl, $headers)->assertNotFound();
            config(['taxnest-connect-private-ingress.enabled' => true, 'taxnest-connect-domains.receipts_enabled' => false]);
            $this->get($readUrl, $headers)->assertNotFound();
            $this->get('https://'.$merchant.'/up')->assertNotFound()->assertHeaderMissing('Set-Cookie');
            config(['taxnest-connect-domains.receipts_enabled' => true]);
            $this->get($readUrl, $mintHeaders)->assertUnauthorized();
            $original = $this->get($readUrl, $headers)->assertOk()->assertHeaderMissing('Set-Cookie')->assertHeaderMissing('Location');
            self::assertSame($receipt, $original->getContent());
            self::assertSame($receipt, $this->get($readUrl, $headers)->assertOk()->getContent());
        } finally {
            $this->serverVariables = $server;
            $this->app->detectEnvironment(fn () => $environment);
            config(['taxnest-connect-private-ingress.enabled' => $previous, 'taxnest-connect-domains.receipts_enabled' => $readFlag]);
        }
    }
}
