<?php

namespace Tests\Feature;

use App\Http\Middleware\ConnectPrivateReceiptIngress;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class ConnectPrivateReceiptIngressTest extends TestCase
{
    private const BASE = 'qa.platform.test';

    private const HOST = 'receipt.synthetic.test';

    private const PATH = '/api/connect/v1/pra_eims/custom-domain/receipt';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://'.self::BASE, 'taxnest-connect-private-ingress.enabled' => true,
            'taxnest-connect-domains.receipts_enabled' => true, 'taxnest-connect-domains.enabled' => true, 'taxnest-connect.enabled' => true]);
    }

    public function test_noncanonical_hosts_use_the_same_private_denial_before_erp_sessions_queries_and_routing(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) { $queries[] = $query->sql; });
        $payload = null;
        foreach ([self::HOST, 'unknown.another.test'] as $host) {
            $this->withServerVariables(['SSL_TLS_SNI' => $host]);
            foreach (['/', '/up', '/admin/login', '/pos/login', '/connect/developer/external', '/storage/logo.png',
                '/build/assets/app.js', '/api/connect/v1/fbr_di/custom-domain/receipt-proof', '/api/connect/v1/invoices',
                '/api/connect/v1/unknown/custom-domain/receipt', str_replace('receipt','%72eceipt',self::PATH)] as $path) {
                $r = $this->get('https://'.$host.$path, ['Cookie' => 'example=fictional',
                    'X-Forwarded-Host' => self::BASE, 'Forwarded' => 'host='.self::BASE]);
                $r->assertNotFound()->assertHeaderMissing('Location')->assertHeaderMissing('Set-Cookie')->assertHeader('Referrer-Policy', 'no-referrer');
                self::assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
                self::assertSame([], $r->headers->getCookies());
                $payload ??= $r->getContent();
                self::assertSame($payload, $r->getContent());
                self::assertNull($this->app['request']->route());
            }
        }
        self::assertSame([], $queries);
    }

    public function test_direct_tls_sni_and_host_must_match_and_can_never_be_replaced_by_forwarded_or_http_headers(): void
    {
        $this->withServerVariables(['SSL_TLS_SNI' => self::BASE]);
        $this->get('https://'.self::BASE.'/up', ['X-Forwarded-Host' => self::HOST, 'Forwarded' => 'host='.self::HOST])->assertOk();
        $this->withServerVariables(['SSL_TLS_SNI' => self::HOST]);
        $this->get('https://'.self::BASE.'/up', ['SSL-TLS-SNI' => self::BASE])->assertNotFound();
        $this->withServerVariables(['SSL_TLS_SNI' => '']);
        $this->get('https://'.self::BASE.'/up', ['SSL-TLS-SNI' => self::BASE, 'X-Forwarded-Proto' => 'https'])->assertNotFound();
        $this->withServerVariables(['SSL_TLS_SNI' => self::BASE]);
        $this->get('http://'.self::BASE.'/up', ['X-Forwarded-Proto' => 'https'])->assertNotFound();
        $this->get('https://'.self::BASE.':8443/up')->assertNotFound();
        $req = Request::create('https://'.self::BASE.'/up', 'GET', [], [], [], ['SSL_TLS_SNI' => self::BASE]);
        foreach ([[self::BASE.','.self::HOST], [self::BASE, self::HOST]] as $hosts) {
            $req->headers->set('Host', $hosts);
            $res = app(ConnectPrivateReceiptIngress::class)->handle($req, fn () => throw new \LogicException('Unexpected downstream route'));
            self::assertSame(404, $res->getStatusCode());
        }
    }

    public function test_only_exact_stateless_get_can_reach_the_authenticated_receipt_route(): void
    {
        $gate = app(ConnectPrivateReceiptIngress::class);
        $probe = function (string $path, string $method = 'GET', array $server = [], ?string $body = null) use ($gate) {
            $request = Request::create('https://'.self::HOST.$path, $method, [], [], [], $server + ['SSL_TLS_SNI' => self::HOST,
                'HTTP_AUTHORIZATION' => 'Bearer tn_receipt_ZmljdGlvbg==', 'HTTP_FORWARDED' => 'host='.self::BASE,
                'HTTP_X_FORWARDED_HOST' => self::BASE, 'HTTP_X_ORIGINAL_URL' => '/admin/login'], $body);
            return $gate->handle($request, function (Request $request) {
                $route = (new Route('GET', $request->path(), fn () => ''))->name('connect.fiscal.domain-receipt');
                $request->setRouteResolver(fn () => $route);
                self::assertFalse($request->headers->has('forwarded'));
                self::assertFalse($request->headers->has('x-forwarded-host'));
                self::assertFalse($request->headers->has('x-original-url'));
                self::assertFalse($request->hasSession());
                return new Response('<p>Synthetic receipt</p>', 200, ['Content-Type' => 'text/html', 'Content-Security-Policy' => "default-src 'none'"]);
            });
        };
        foreach (['fbr_pos','fbr_di','pra_eims'] as $service) {
            self::assertSame(200, $probe(str_replace('pra_eims', $service, self::PATH))->getStatusCode());
        }
        foreach (['POST', 'PUT', 'HEAD', 'DELETE', 'OPTIONS'] as $method) {
            self::assertSame(404, $probe(self::PATH, $method)->getStatusCode());
        }
        self::assertSame(404, $probe(self::PATH.'-proof')->getStatusCode());
        self::assertSame(404, $probe(self::PATH.'/')->getStatusCode());
        self::assertSame(400, $probe(self::PATH.'?authorization=fictional')->getStatusCode());
        self::assertSame(400, $probe(self::PATH, 'GET', ['HTTP_COOKIE' => 'sample=ignored'])->getStatusCode());
        self::assertSame(400, $probe(self::PATH, 'GET', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST'])->getStatusCode());
        self::assertSame(400, $probe(self::PATH, 'GET', [], 'sample')->getStatusCode());
        self::assertSame(401, $probe(self::PATH, 'GET', ['HTTP_AUTHORIZATION' => 'Bearer vendor-key-placeholder'])->getStatusCode());
        config(['taxnest-connect-domains.receipts_enabled' => false]);
        self::assertSame(404, $probe(self::PATH)->getStatusCode());
        self::assertSame(404, $probe('/admin/login')->getStatusCode());
    }

    public function test_domain_gate_sanitizes_fallbacks_unexpected_cookies_redirects_and_sensitive_error_messages(): void
    {
        $gate = app(ConnectPrivateReceiptIngress::class);
        foreach (['Cookie', 'Redirect', 'Wrong route', 'Untrusted content', 'Private error'] as $case) {
            $req = Request::create('https://'.self::HOST.self::PATH, 'GET', [], [], [], ['SSL_TLS_SNI' => self::HOST,
                'HTTP_AUTHORIZATION' => 'Bearer tn_receipt_ZmljdGlvbg==']);
            $res = $gate->handle($req, function (Request $req) use ($case) {
                $req->setRouteResolver(fn () => (new Route('GET', $req->path(), fn () => ''))->name($case === 'Wrong route' ? 'other' : 'connect.fiscal.domain-receipt'));
                $response = new Response('internal route or stack detail', $case === 'Redirect' ? 302 : ($case === 'Private error' ? 500 : 200),
                    ['Content-Type' => 'text/html', 'Content-Security-Policy' => $case === 'Untrusted content' ? 'default-src *' : "default-src 'none'"]);
                if ($case === 'Redirect') { $response->headers->set('Location', '/login'); }
                if ($case === 'Cookie') { $response->headers->setCookie(Cookie::create('erp', 'synthetic')); }
                return $response;
            });
            self::assertSame($case === 'Private error' ? 503 : 404, $res->getStatusCode());
            self::assertStringNotContainsString('internal route', $res->getContent());
            self::assertFalse($res->headers->has('Location'));
            self::assertSame([], $res->headers->getCookies());
        }
    }

    public function test_opt_in_is_isolated_and_staging_receipts_activate_the_guard_automatically(): void
    {
        config(['taxnest-connect-private-ingress.enabled' => false]);
        $this->get('http://'.self::HOST.'/up')->assertOk();
        $this->app->detectEnvironment(fn () => 'staging');
        $this->get('http://'.self::HOST.'/up')->assertNotFound();
        config(['taxnest-connect-domains.receipts_enabled' => false]);
        $this->get('http://'.self::HOST.'/up')->assertOk();
        $this->app->detectEnvironment(fn () => 'production');
        config(['taxnest-connect-private-ingress.enabled' => true, 'taxnest-connect-domains.receipts_enabled' => true]);
        $this->get('https://'.self::BASE.'/up')->assertOk();
        $this->app->detectEnvironment(fn () => 'testing');
    }
}
