<?php

namespace Tests\Unit;

use App\Services\Auth\Gateway\GatewayAssertion;
use App\Services\Auth\Gateway\GatewayAssertionError;
use PHPUnit\Framework\TestCase;

/**
 * The 16 cross-language vectors of the gateway identity assertion (api_maanger
 * gateway/internal/assertion/testdata/vectors.json), run in order against one verifier with a shared replay cache.
 */
class GatewayAssertionVectorsTest extends TestCase
{
    public function test_every_vector(): void
    {
        $v = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/gateway/assertion-vectors.json'), true);
        $this->assertCount(16, $v['vectors']);
        $seen = [];
        $g = new GatewayAssertion(
            GatewayAssertion::staticKeys(GatewayAssertion::pemsFromJwks($v['jwks'])),
            $v['issuer'], $v['audience'],
            function (string $id, int $until) use (&$seen) {
                if (isset($seen[$id])) {
                    return false;
                }
                $seen[$id] = $until;

                return true;
            },
            fn () => (float) $v['now'], $v['leeway_s'], $v['max_lifetime_s'],
        );
        foreach ($v['vectors'] as $x) {
            try {
                $claims = $g->verify($x['token'], $x['method'], $x['path']);
                $this->assertSame('accept', $x['expect'], $x['name']);
                $this->assertEquals($x['claims'], $claims, $x['name']);
            } catch (GatewayAssertionError $e) {
                $this->assertSame('reject', $x['expect'], $x['name'].': '.$e->getMessage());
                $this->assertSame($x['reason'], $e->reason, $x['name']);
            }
        }
    }

    public function test_trusted_networks_and_header_parsing(): void
    {
        $c = GatewayAssertion::parseCidrs('10.0.0.0/8, 2001:db8::/32 203.0.113.7');
        $this->assertTrue(GatewayAssertion::inCidrs('10.2.3.4', $c));
        $this->assertTrue(GatewayAssertion::inCidrs('::ffff:203.0.113.7', $c));
        $this->assertTrue(GatewayAssertion::inCidrs('2001:db8::1', $c));
        $this->assertFalse(GatewayAssertion::inCidrs('203.0.113.8', $c));
        $this->assertFalse(GatewayAssertion::inCidrs('11.0.0.1', $c));
        $this->assertFalse(GatewayAssertion::inCidrs('10.0.0.1', GatewayAssertion::parseCidrs('')));
        try {
            GatewayAssertion::parseCidrs('10.0.0.0/33');
            $this->fail('an invalid CIDR must be refused');
        } catch (\RuntimeException) {
        }
        $this->assertSame('abc', GatewayAssertion::token('WS-API-Gateway abc'));
        $this->assertNull(GatewayAssertion::token('Bearer abc'));
        $this->assertNull(GatewayAssertion::token('ws-api-gateway abc'));
        $this->assertTrue(GatewayAssertion::hasScheme('WS-API-Gateway '));
        $this->assertSame('/api/v1/app/a b', GatewayAssertion::requestPath('/api/v1/app/a%20b?x=1'));
    }

    public function test_remote_keys_cache_and_refetch_policy(): void
    {
        $v = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/gateway/assertion-vectors.json'), true);
        $state = null;
        $fetches = 0;
        $now = 1000.0;
        $up = true;
        $keys = GatewayAssertion::remoteKeys('https://gw.test/jwks',
            function () use (&$state) {
                return $state;
            },
            function (array $s) use (&$state) {
                $state = $s;
            },
            function () use (&$fetches, &$up, $v) {
                $fetches++;
                if (! $up) {
                    throw new \RuntimeException('down');
                }

                return json_encode($v['jwks']);
            },
            function () use (&$now) {
                return $now;
            });
        $keys('test-vector-1');
        $keys('test-vector-1');
        $this->assertSame(1, $fetches, 'cached for 5 minutes');
        foreach (['nope', 'nope'] as $kid) {
            try {
                $keys($kid);
                $this->fail('unknown kid');
            } catch (GatewayAssertionError $e) {
                $this->assertSame('unknown_kid', $e->reason);
            }
        }
        $this->assertSame(1, $fetches, 'an unknown kid refetches at most every 30 s');
        $now += 31;
        try {
            $keys('nope');
        } catch (GatewayAssertionError) {
        }
        $this->assertSame(2, $fetches);
        $up = false;
        $now += 400;
        $keys('test-vector-1'); // stale cache, gateway down: the cached key keeps working
        $this->assertSame(3, $fetches);
    }
}
