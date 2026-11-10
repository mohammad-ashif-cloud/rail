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
        $this->assertMatchesRegularExpression('#location /api/data/ \{\s+limit_req zone=api#', $https);
        $this->assertMatchesRegularExpression('#location /api/ \{\s+limit_req zone=api#', $https);
        $this->assertMatchesRegularExpression('#location / \{\s+limit_req zone=pages#', $https);
    }

    /** @return array<string, string> header => value from `add_header Name "value" always;` lines */
    private function nginxHeaders(string $snippet): array
    {
        preg_match_all('/^add_header (\S+) "([^"]*)" always;/m', $this->read($snippet), $m);

        return array_combine($m[1], $m[2]);
    }

    /** @return array<string, string> header => value from `{ key: '…', value: '…' }` entries in next.config.ts */
    private function nextHeaders(): array
    {
        $path = dirname(__DIR__, 3).'/frontend/next.config.ts';
        if (! is_file($path)) {
            $this->markTestSkipped('frontend/ not available here');
        }
        preg_match_all("/\{ key: '([^']+)', value: '([^']+)' \}/", (string) file_get_contents($path), $m);

        return array_combine($m[1], $m[2]);
    }

    public function test_permissions_policy_matches_nextjs_and_allows_same_origin_geolocation(): void
    {
        $nginx = $this->nginxHeaders('snippets/security-headers.conf');
        $next = $this->nextHeaders();

        $this->assertArrayHasKey('Permissions-Policy', $nginx);
        $this->assertSame($next['Permissions-Policy'] ?? null, $nginx['Permissions-Policy']);

        $policy = array_map('trim', explode(',', $nginx['Permissions-Policy']));
        // The on-board tracker needs the device position; camera and microphone stay off.
        $this->assertContains('geolocation=(self)', $policy);
        $this->assertContains('camera=()', $policy);
        $this->assertContains('microphone=()', $policy);
    }

    public function test_every_header_set_by_both_nginx_and_nextjs_has_the_same_value(): void
    {
        $nginx = $this->nginxHeaders('snippets/security-headers.conf');
        $shared = array_intersect_key($this->nextHeaders(), $nginx);

        $this->assertNotEmpty($shared);
        foreach ($shared as $header => $value) {
            $this->assertSame($value, $nginx[$header], $header);
        }
    }

    public function test_proxied_nextjs_responses_carry_each_nginx_security_header_once(): void
    {
        $proxy = $this->read('snippets/proxy-to-next.conf');

        foreach (array_keys($this->nginxHeaders('snippets/security-headers.conf')) as $header) {
            if ($header === 'Cross-Origin-Resource-Policy') {
                continue; // Next.js does not set it
            }
            $this->assertStringContainsString("proxy_hide_header {$header};", $proxy, $header);
        }
        // nginx does not set a CSP: Next's must pass through.
        $this->assertStringNotContainsString('proxy_hide_header Content-Security-Policy', $proxy);
    }

    public function test_https_locations_with_their_own_add_header_repeat_the_security_headers(): void
    {
        $https = $this->servers()['443'];
        $this->assertStringContainsString('include /etc/nginx/snippets/security-headers-https.conf;', $https);
        $this->assertStringNotContainsString('add_header Strict-Transport-Security', $https, 'HSTS lives in the snippet');
        $this->assertSame(
            ['Strict-Transport-Security' => 'max-age=31536000; includeSubDomains'],
            $this->nginxHeaders('snippets/security-headers-https.conf'),
        );
        $this->assertStringContainsString('include /etc/nginx/snippets/security-headers.conf;', $this->read('snippets/security-headers-https.conf'));

        preg_match_all('/location ([^{]+)\{(.*?)\n    \}/s', $https, $locations, PREG_SET_ORDER);
        $checked = 0;
        foreach ($locations as [, $name, $body]) {
            if (str_contains($body, 'add_header')) {
                $this->assertStringContainsString('include /etc/nginx/snippets/security-headers-https.conf;', $body, trim($name));
                $checked++;
            }
        }
        $this->assertGreaterThan(0, $checked, 'expected /_next/static/ to set its own headers');
    }

    public function test_next_static_assets_are_immutable_only_when_found(): void
    {
        preg_match('#location /_next/static/ \{(.*?)\n    \}#s', $this->servers()['443'], $static);
        $this->assertNotEmpty($static);

        $this->assertStringContainsString('include /etc/nginx/snippets/security-headers-https.conf;', $static[1]);
        $this->assertStringContainsString('proxy_hide_header Cache-Control;', $static[1]);
        $this->assertStringContainsString('add_header Cache-Control $next_static_cache_control always;', $static[1]);
        $this->assertStringNotContainsString('limit_req', $static[1]);

        preg_match('/map \$status \$next_static_cache_control \{(.*?)\}/s', $this->read('prod.conf.template'), $map);
        $this->assertNotEmpty($map);
        $this->assertMatchesRegularExpression('/~\^\[23\]\s+"public, max-age=31536000, immutable";/', $map[1]);
        $this->assertMatchesRegularExpression('/default\s+"no-store";/', $map[1]);
    }

    public function test_internal_listener_is_not_published(): void
    {
        $compose = (string) file_get_contents(dirname(__DIR__, 3).'/infra/docker-compose.prod.yml');

        $this->assertDoesNotMatchRegularExpression('/^\s*-\s*"?[\d.:\[\]]*8080:\d+/m', $compose);
        $this->assertStringContainsString('API_INTERNAL_URL: http://web:8080/api/v1', $compose);
    }
}
