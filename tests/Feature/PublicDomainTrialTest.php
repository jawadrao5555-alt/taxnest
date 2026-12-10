<?php

namespace Tests\Feature;

use App\Http\Middleware\PublicDomainTrial;
use Illuminate\Http\Request;
use Tests\TestCase;

class PublicDomainTrialTest extends TestCase
{
    public function test_mapped_pages_preserve_the_original_query_on_get_and_head(): void
    {
        foreach (['www.taxnest.pk', 'taxnest.com.pk', 'www.taxnest.com.pk'] as $host) {
            $paths = ['/compare', '/product-guide', '/our-clients', '/compare/'];
            if ($host === 'www.taxnest.pk') {
                $paths[] = '/';
            }
            foreach ($paths as $path) {
                $uri = $path.'?product=pos&tag=a%2Fb&tag=c+d&page=2';
                foreach (['GET', 'HEAD'] as $method) {
                    $response = $this->call($method, "https://{$host}{$uri}");
                    $response->assertStatus(302)->assertHeader('Location', 'https://taxnest.pk'.$uri);
                    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
                }
            }
        }
    }

    public function test_embedded_pos_keeps_its_origin(): void
    {
        $request = Request::create('https://taxnest.com.pk/compare');
        $request->headers->set('User-Agent', 'NestPOSDesktop');
        $response = (new PublicDomainTrial)->handle($request, fn () => response('unchanged'));
        $this->assertSame('unchanged', $response->getContent());
    }

    public function test_other_hosts_routes_signed_links_and_writes_pass_through(): void
    {
        foreach ([
            ['GET', 'taxnest.pk/compare'],
            ['GET', 'partner.example/compare'],
            ['GET', 'taxnest.com.pk/'],
            ['GET', 'taxnest.com.pk/compare?signature=test'],
            ['GET', 'taxnest.com.pk/pos'],
            ['GET', 'taxnest.com.pk/api/caller-app/v1'],
            ['POST', 'taxnest.com.pk/compare'],
            ['POST', 'taxnest.com.pk/api/agent'],
            ['GET', 'www.taxnest.pk/admin/dashboard'],
        ] as [$method, $target]) {
            $request = Request::create('https://'.$target, $method);
            $response = (new PublicDomainTrial)->handle($request, fn () => response('unchanged'));
            $this->assertSame('unchanged', $response->getContent(), $target);
        }
    }
}
