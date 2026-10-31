<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the production nginx rules that rate limiting depends on. Behaviour is verified against the
 * running stack with infra/scripts/verify-rate-limits.sh; this catches config regressions in CI.
 */
class NginxConfigTest extends TestCase
{
    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3).'/infra/nginx/'.$relative;
        if (! is_file($path)) {
            $this->markTestSkipped("infra/ not available here ({$relative})");
        }

        return (string) file_get_contents($path);
    }

    /** @return array<string, string> server blocks of prod.conf.template keyed by their listen port */
    private function servers(): array
    {
        preg_match_all('/^server \{\n(.*?)^\}/ms', $this->read('prod.conf.template'), $matches);
        $servers = [];
        foreach ($matches[1] as $body) {
            preg_match('/listen (\d+)/', $body, $port);
            $servers[$port[1]] = $body;
        }

        return $servers;
    }

    public function test_throttled_requests_return_429_not_503(): void
    {
        $this->assertMatchesRegularExpression('/^limit_req_status 429;/m', $this->read('prod.conf.template'));
    }

    public function test_public_listener_never_appends_client_forwarded_for(): void
    {
        $conf = $this->read('prod.conf.template').$this->read('snippets/proxy-to-next.conf');

        $this->assertStringNotContainsString('$proxy_add_x_forwarded_for', $conf);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-For $remote_addr;', $this->read('snippets/proxy-to-next.conf'));
    }

    public function test_every_next_and_php_location_sanitises_forwarded_headers(): void
    {
        foreach ($this->servers() as $port => $body) {
            preg_match_all('/location [^{]+\{(.*?)\n    \}/s', $body, $locations);
            foreach ($locations[1] as $location) {
                if (str_contains($location, 'proxy_pass')) {
                    $this->assertStringContainsString('snippets/proxy-to-next.conf', $location, "proxy location on {$port}");
                }
                if (str_contains($location, 'fastcgi_pass')) {
                    $this->assertStringContainsString('snippets/fastcgi-strip-forwarded.conf', $location, "fastcgi location on {$port}");
                }
            }
        }

        $strip = $this->read('snippets/fastcgi-strip-forwarded.conf');
        foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST'] as $param) {
            $this->assertMatchesRegularExpression("/fastcgi_param {$param} \"\";/", $strip);
        }
    }

    public function test_forwarded_ip_is_trusted_only_on_the_internal_listener_from_private_peers(): void
    {
        $servers = $this->servers();

        foreach (['80', '443'] as $public) {
            $this->assertStringNotContainsString('set_real_ip_from', $servers[$public], "listener {$public}");
            $this->assertStringNotContainsString('RAILVERSE_FRONTEND_PEER', $servers[$public], "listener {$public}");
        }

        preg_match_all('/set_real_ip_from (\S+);/', $servers['8080'], $trusted);
        $this->assertSame(['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'], $trusted[1]);
        $this->assertStringContainsString('real_ip_header X-Forwarded-For;', $servers['8080']);
        $this->assertStringContainsString('fastcgi_param RAILVERSE_FRONTEND_PEER $realip_remote_addr;', $servers['8080']);
    }

    public function test_pages_and_api_are_rate_limited_per_visitor_at_the_edge(): void
    {
        $https = $this->servers()['443'];

        $this->assertMatchesRegularExpression('#location /api/session/ \{\s+limit_req zone=api#', $https);
        $this->assertMatchesRegularExpression('#location /api/ \{\s+limit_req zone=api#', $https);
        $this->assertMatchesRegularExpression('#location / \{\s+limit_req zone=pages#', $https);
    }

    public function test_internal_listener_is_not_published(): void
    {
        $compose = (string) file_get_contents(dirname(__DIR__, 3).'/infra/docker-compose.prod.yml');

        $this->assertDoesNotMatchRegularExpression('/^\s*-\s*"?[\d.:\[\]]*8080:\d+/m', $compose);
        $this->assertStringContainsString('API_INTERNAL_URL: http://web:8080/api/v1', $compose);
    }
}
