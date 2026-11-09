<?php

declare(strict_types=1);

use Bpmore\Beacon\Fetch\Destination;
use Bpmore\Beacon\Fetch\OutboundUrl;
use Bpmore\Beacon\Fetch\Request;
use Bpmore\Beacon\Fetch\TransportFailed;
use Bpmore\Beacon\Fetch\UnsafeUrl;
use Bpmore\Beacon\Statamic\LaravelTransport;
use Bpmore\Beacon\Tests\FakeResolver;
use Illuminate\Http\Client\Factory;

/**
 * Where a source may point. A source address is typed into the settings
 * screen and what it answers with renders on every page, so an address
 * on the private network, the loopback, or the cloud metadata range is
 * a way to read those through the banner. Nothing here resolves a real
 * name or opens a socket.
 */
function guard(array $map = [], bool $allowPrivate = false, array $allowHosts = [], bool $unknownResolves = true): OutboundUrl
{
    return new OutboundUrl(new FakeResolver($map, $unknownResolves), $allowPrivate, $allowHosts);
}

function refused(OutboundUrl $guard, string $url): string
{
    try {
        $guard->check($url);
    } catch (UnsafeUrl $e) {
        return $e->getMessage();
    }

    throw new RuntimeException("`{$url}` was not refused");
}

it('knows a public address from one that is not', function (string $ip, bool $public) {
    expect(OutboundUrl::isPublicAddress($ip))->toBe($public, "{$ip} should ".($public ? 'be public' : 'not be public'));
})->with([
    'loopback' => ['127.0.0.1', false],
    'loopback, high' => ['127.255.255.254', false],
    'this network' => ['0.0.0.0', false],
    '10/8' => ['10.0.0.1', false],
    '172.16/12, low' => ['172.16.0.1', false],
    '172.16/12, high' => ['172.31.255.255', false],
    '172.32 is public' => ['172.32.0.1', true],
    '192.168/16' => ['192.168.1.1', false],
    'link-local, cloud metadata' => ['169.254.169.254', false],
    'carrier-grade NAT' => ['100.64.0.1', false],
    '100.128 is public' => ['100.128.0.1', true],
    'protocol assignments' => ['192.0.0.8', false],
    'TEST-NET-1' => ['192.0.2.1', false],
    'TEST-NET-2' => ['198.51.100.1', false],
    'TEST-NET-3' => ['203.0.113.1', false],
    'benchmarking' => ['198.19.0.1', false],
    'multicast' => ['224.0.0.1', false],
    'reserved' => ['240.0.0.1', false],
    'broadcast' => ['255.255.255.255', false],
    'public v4' => ['93.184.216.34', true],
    'public v4, high' => ['223.255.255.1', true],
    'v6 loopback' => ['::1', false],
    'v6 unspecified' => ['::', false],
    'v6 mapped loopback' => ['::ffff:127.0.0.1', false],
    'v6 mapped link-local' => ['::ffff:169.254.169.254', false],
    'v6 mapped private' => ['::ffff:10.0.0.1', false],
    'v6 mapped public' => ['::ffff:93.184.216.34', true],
    'NAT64 private' => ['64:ff9b::a9fe:a9fe', false],
    'NAT64 public' => ['64:ff9b::5db8:d822', true],
    'local NAT64' => ['64:ff9b:1::1', false],
    '6to4 private' => ['2002:a00:1::', false],
    '6to4 public' => ['2002:5db8:d822::', true],
    'unique local' => ['fd12:3456:789a::1', false],
    'unique local, fc' => ['fc00::1', false],
    'link-local' => ['fe80::1', false],
    'site-local' => ['fec0::1', false],
    'multicast v6' => ['ff02::1', false],
    'discard' => ['100::1', false],
    'documentation v6' => ['2001:db8::1', false],
    'benchmarking v6' => ['2001:2::1', false],
    'ORCHID' => ['2001:10::1', false],
    'public v6' => ['2606:2800:220:1:248:1893:25c8:1946', true],
    'not an address' => ['example.org', false],
]);

it('allows http and https to a public address and pins the address it checked', function () {
    $to = guard(['feed.example' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']])->check('https://feed.example/alerts?n=20');

    expect($to)->toBeInstanceOf(Destination::class)
        ->and($to->host)->toBe('feed.example')
        ->and($to->port)->toBe(443)
        ->and($to->ip)->toBe('93.184.216.34')
        ->and($to->pin())->toBe('feed.example:443:93.184.216.34');

    expect(guard()->check('http://feed.example:8080/alerts')->pin())->toBe('feed.example:8080:'.FakeResolver::PUBLIC);
});

it('refuses any scheme but http and https', function (string $url) {
    expect(refused(guard(), $url))->toContain('http');
})->with([
    'ftp' => ['ftp://feed.example/alerts.json'],
    'file' => ['file:///etc/passwd'],
    'gopher' => ['gopher://feed.example:70/_stats'],
    'relative' => ['/alerts.json'],
    'no host' => ['https:///alerts.json'],
    'nonsense' => ['not a url'],
]);

it('refuses an address literal in any blocked range, IPv6 and bracketed forms included', function (string $url) {
    expect(refused(guard(), $url))->toContain('public addresses only');
})->with([
    'metadata service' => ['http://169.254.169.254/latest/meta-data/'],
    'loopback' => ['http://127.0.0.1:8080/'],
    'private' => ['https://10.0.0.5/alerts.json'],
    'v6 loopback' => ['http://[::1]/'],
    'v6 mapped' => ['http://[::ffff:169.254.169.254]/'],
    'NAT64' => ['http://[64:ff9b::a9fe:a9fe]/'],
    'unique local' => ['http://[fd00::1]/'],
]);

it('refuses a name that resolves to a blocked range, and names the range', function () {
    $message = refused(guard(['alerts.intranet' => ['10.0.0.5']]), 'https://alerts.intranet/feed.json');

    expect($message)->toContain('10.0.0.5')->and($message)->toContain('private network');

    // A numeric form of 127.0.0.1 is not an address to filter_var, but it
    // is one to the resolver, which is what the socket would use.
    expect(refused(guard(['2130706433' => ['127.0.0.1']]), 'http://2130706433/'))->toContain('loopback');
});

it('refuses a name with one public and one private address', function () {
    $message = refused(guard(['split.example' => ['93.184.216.34', '192.168.1.1']]), 'https://split.example/');

    expect($message)->toContain('192.168.1.1');
});

it('refuses localhost by name without asking the resolver', function () {
    $neverAnswers = new class implements \Bpmore\Beacon\Fetch\HostResolver
    {
        public function resolve(string $host): array
        {
            throw new LogicException('the resolver was asked');
        }
    };

    $guard = new OutboundUrl($neverAnswers);

    expect(refused($guard, 'http://localhost/'))->toContain('this server')
        ->and(refused($guard, 'http://LOCALHOST./'))->toContain('this server')
        ->and(refused($guard, 'http://db.localhost:5432/'))->toContain('this server');
});

it('treats a name that does not resolve as unreachable, not as refused', function () {
    try {
        guard([], unknownResolves: false)->check('https://nowhere.example/');
    } catch (TransportFailed $e) {
        expect($e)->not->toBeInstanceOf(UnsafeUrl::class)
            ->and($e->getMessage())->toContain('does not resolve');

        return;
    }

    throw new RuntimeException('an unresolvable name was accepted');
});

it('lets everything resolvable through when private hosts are allowed by config', function () {
    $guard = guard(['alerts.intranet' => ['10.0.0.5']], allowPrivate: true);

    expect($guard->check('https://alerts.intranet/feed.json')->ip)->toBe('10.0.0.5')
        ->and($guard->check('http://169.254.169.254/')->ip)->toBe('169.254.169.254')
        ->and($guard->check('http://localhost/')->ip)->toBe(FakeResolver::PUBLIC);

    // The scheme check stays: the hatch is about addresses, not protocols.
    expect(refused($guard, 'file:///etc/hosts'))->toContain('http');
});

it('exempts a named host and only that host', function () {
    $guard = guard(['alerts.intranet' => ['10.0.0.5'], 'other.intranet' => ['10.0.0.6']], allowHosts: ['Alerts.Intranet']);

    expect($guard->check('https://alerts.intranet/feed.json')->ip)->toBe('10.0.0.5')
        ->and(refused($guard, 'https://other.intranet/feed.json'))->toContain('10.0.0.6')
        ->and(refused($guard, 'http://169.254.169.254/'))->toContain('link-local');
});

/**
 * The transport follows redirects itself so each hop is checked. A public
 * host answering 302 to a private address was the way past a check that
 * looked at the first URL only.
 */
function transportWith(Factory $http, array $map = [], bool $allowPrivate = false): LaravelTransport
{
    return new LaravelTransport($http, guard($map, $allowPrivate));
}

function sentUrls(Factory $http): array
{
    return $http->recorded()->map(fn ($pair) => $pair[0]->url())->all();
}

it('follows a redirect to another public host and answers with the final response', function () {
    $http = (new Factory)->fake([
        'old.example/*' => Factory::response('', 301, ['Location' => 'https://new.example/alerts.json']),
        'new.example/*' => Factory::response('{"found":0}', 200, ['Content-Type' => 'application/json']),
    ]);

    $response = transportWith($http)->send(new Request('https://old.example/alerts.json'));

    expect($response->status)->toBe(200)
        ->and($response->body)->toBe('{"found":0}')
        ->and(sentUrls($http))->toBe(['https://old.example/alerts.json', 'https://new.example/alerts.json']);
});

it('resolves a relative Location against the address that answered', function () {
    $http = (new Factory)->fake([
        'feed.example/v1/*' => Factory::response('', 302, ['Location' => '../v2/alerts.json']),
        'feed.example/v2/*' => Factory::response('ok', 200),
    ]);

    $response = transportWith($http)->send(new Request('https://feed.example/v1/alerts.json'));

    expect($response->body)->toBe('ok')
        ->and(sentUrls($http))->toBe(['https://feed.example/v1/alerts.json', 'https://feed.example/v2/alerts.json']);
});

it('refuses a redirect to a private address and never sends the second request', function (string $location) {
    $http = (new Factory)->fake([
        'feed.example/*' => Factory::response('', 302, ['Location' => $location]),
        '*' => Factory::response('secret', 200),
    ]);

    $transport = transportWith($http, ['alerts.intranet' => ['10.0.0.5']]);

    try {
        $transport->send(new Request('https://feed.example/alerts'));
    } catch (UnsafeUrl $e) {
        expect(sentUrls($http))->toBe(['https://feed.example/alerts']);

        return;
    }

    throw new RuntimeException('the redirect was followed');
})->with([
    'metadata' => ['http://169.254.169.254/latest/meta-data/'],
    'loopback' => ['http://127.0.0.1:8080/admin'],
    'private by name' => ['https://alerts.intranet/feed.json'],
    'v6 loopback' => ['http://[::1]/'],
]);

it('gives up after five redirects', function () {
    $http = (new Factory)->fake([
        '*' => Factory::response('', 302, ['Location' => 'https://loop.example/again']),
    ]);

    try {
        transportWith($http)->send(new Request('https://loop.example/start'));
    } catch (TransportFailed $e) {
        expect($e)->not->toBeInstanceOf(UnsafeUrl::class)
            ->and($e->getMessage())->toContain('5 redirects')
            ->and(count(sentUrls($http)))->toBe(LaravelTransport::MAX_REDIRECTS + 1);

        return;
    }

    throw new RuntimeException('the loop was not stopped');
});

it('keeps a token on a redirect within the host and drops it on a redirect to another host', function () {
    $http = (new Factory)->fake([
        'api.example/old' => Factory::response('', 302, ['Location' => 'https://api.example/new']),
        'api.example/new' => Factory::response('', 302, ['Location' => 'https://cdn.example/file']),
        'cdn.example/*' => Factory::response('ok', 200),
    ]);

    transportWith($http)->send(new Request('https://api.example/old', 'GET', ['Authorization' => 'Bearer ghp_x']));

    $sent = $http->recorded()->map(fn ($pair) => [$pair[0]->url(), $pair[0]->hasHeader('Authorization')])->all();

    expect($sent)->toBe([
        ['https://api.example/old', true],
        ['https://api.example/new', true],
        ['https://cdn.example/file', false],
    ]);
});

it('turns a 302 off a POST into a GET without the body, and keeps the method on a 307', function () {
    $http = (new Factory)->fake([
        'a.example/*' => Factory::response('', 302, ['Location' => 'https://b.example/']),
        'b.example/*' => Factory::response('', 307, ['Location' => 'https://c.example/']),
        'c.example/*' => Factory::response('ok', 200),
    ]);

    transportWith($http)->send(new Request('https://a.example/', 'POST', ['Content-Type' => 'application/json'], 5, '{"q":1}'));

    $sent = $http->recorded()->map(fn ($pair) => [$pair[0]->url(), $pair[0]->method(), $pair[0]->body()])->all();

    expect($sent)->toBe([
        ['https://a.example/', 'POST', '{"q":1}'],
        ['https://b.example/', 'GET', ''],
        ['https://c.example/', 'GET', ''],
    ]);
});

it('does not follow redirects on its own: the client is told not to', function () {
    $options = null;
    $http = (new Factory)->fake(function ($request, $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Factory::response('ok', 200);
    });

    transportWith($http, ['feed.example' => ['93.184.216.34']])->send(new Request('https://feed.example/alerts'));

    expect($options['allow_redirects'])->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['feed.example:443:93.184.216.34']);
});
