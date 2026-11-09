<?php

declare(strict_types=1);

use Bpmore\Beacon\Beacon;
use Bpmore\Beacon\Fetch\HostResolver;
use Bpmore\Beacon\Settings;
use Bpmore\Beacon\Tests\FakeResolver;
use Illuminate\Support\Facades\Http;
use Statamic\Facades\Addon;

/**
 * The guard wired in: the settings screen refuses an address it would
 * never fetch, the scheduler refuses a redirect it was not told about,
 * and the config file, not the screen, holds the override.
 */

beforeEach(function () {
    \Illuminate\Support\Facades\File::delete(resource_path('addons/statamic-beacon.yaml'));
});

afterEach(function () {
    \Illuminate\Support\Facades\File::delete(resource_path('addons/statamic-beacon.yaml'));
});

/** Press Save on the screen with one source block, as the browser would. */
function submitSource(array $block): \Illuminate\Testing\TestResponse
{
    return test()->actingAs(superUser())->patchJson(
        cp_route('addons.settings.update', Addon::get(Settings::PACKAGE)->slug()),
        ['sources' => [array_merge(['enabled' => true], $block)]],
    );
}

it('refuses to save a source address on a private or local network and says why under the field', function (string $type, string $url, string $reason) {
    $response = submitSource(['type' => $type, 'url' => $url, 'key' => 'x']);

    $response->assertStatus(422)->assertJsonValidationErrors(['sources.0.url']);

    // The error is keyed by the field's dotted path, as one key.
    expect($response->json('errors')['sources.0.url'][0])->toContain($reason)
        ->and(app(Settings::class)->saved())->toBeFalse('the refused screen was saved anyway');
})->with([
    'wordpress, metadata' => ['wordpress', 'http://169.254.169.254/latest/meta-data/', 'link-local'],
    'json, loopback' => ['http', 'http://127.0.0.1:8080/alerts.json', 'loopback'],
    'feed, private' => ['feed', 'https://192.168.1.10/feed.xml', 'private network'],
    'cap, v6 loopback' => ['cap', 'http://[::1]/alerts', 'loopback'],
    'gist, localhost' => ['gist', 'http://localhost/raw/alerts.json', 'this server'],
]);

it('refuses a name that resolves to the private network, with the address in the message', function () {
    app()->instance(HostResolver::class, new FakeResolver(['alerts.intranet' => ['10.0.0.5']]));

    $response = submitSource(['type' => 'http', 'url' => 'https://alerts.intranet/alerts.json', 'key' => 'x']);

    $response->assertStatus(422);
    expect($response->json('errors')['sources.0.url'][0])->toContain('10.0.0.5');
});

it('saves a public address, and a name that does not resolve right now', function () {
    submitSource(['type' => 'wordpress', 'url' => 'https://public-api.wordpress.com/rest/v1.1/sites/12345678/posts/?number=20', 'key' => 'wordpress'])
        ->assertOk();

    expect(app(Settings::class)->saved())->toBeTrue();

    // A DNS blip at save time is the fetch's problem, not the form's.
    app()->instance(HostResolver::class, new FakeResolver([], unknownResolves: false));

    submitSource(['type' => 'feed', 'url' => 'https://nowhere.example/feed.xml', 'key' => 'feed'])->assertOk();
});

it('refuses, at fetch time, a public source that redirects to a private address, and records why', function () {
    config()->set('statamic-beacon.sources', [['driver' => 'http', 'key' => 'feed', 'url' => 'https://feed.example/alerts']]);
    config()->set('statamic-beacon.audience', 'campus');
    alertsCollection();
    bannerPage();

    Http::fake([
        'feed.example/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        '*' => Http::response(wpFeed([wpPost(['urgent-campus'], ['title' => 'From the metadata service'])])),
    ]);

    app(Beacon::class)->tick();

    Http::assertSentCount(1);

    $status = app(Beacon::class)->status();
    expect($status['sources'][0]['last_error'])->toContain('Refused to fetch')
        ->and($status['sources'][0]['last_error'])->toContain('169.254.169.254');

    $html = $this->get('/home')->assertOk()->getContent();
    expect(str_contains($html, 'From the metadata service'))->toBeFalse('the redirected body reached the page');
});

it('refuses, at fetch time, a source the config file points at a private address', function () {
    config()->set('statamic-beacon.sources', [['driver' => 'http', 'key' => 'inside', 'url' => 'http://10.0.0.5/alerts.json']]);
    Http::fake(['*' => Http::response(wpFeed([wpPost(['urgent-campus'])]))]);

    app(Beacon::class)->tick();

    Http::assertNothingSent();
    expect(app(Beacon::class)->status()['sources'][0]['last_error'])->toContain('private network');
});

it('fetches from the private network when the config file allows it, and the screen accepts the address', function () {
    config()->set('statamic-beacon.outbound.allow_private_hosts', true);
    config()->set('statamic-beacon.sources', [['driver' => 'http', 'key' => 'inside', 'url' => 'http://10.0.0.5/alerts.json']]);
    config()->set('statamic-beacon.audience', 'campus');
    alertsCollection();
    bannerPage();
    Http::fake(['10.0.0.5/*' => Http::response(wpFeed([wpPost(['urgent-campus'], ['title' => 'From inside'])]))]);

    app(Beacon::class)->tick();

    expect($this->get('/home')->assertOk()->getContent())->toContain('From inside');

    submitSource(['type' => 'http', 'url' => 'http://10.0.0.5/alerts.json', 'key' => 'inside'])->assertOk();
});

it('exempts a host named in the config file and no other', function () {
    config()->set('statamic-beacon.outbound.allow_hosts', ['alerts.intranet']);
    app()->instance(HostResolver::class, new FakeResolver(['alerts.intranet' => ['10.0.0.5'], 'other.intranet' => ['10.0.0.6']]));

    submitSource(['type' => 'http', 'url' => 'https://alerts.intranet/alerts.json', 'key' => 'a'])->assertOk();
    submitSource(['type' => 'http', 'url' => 'https://other.intranet/alerts.json', 'key' => 'b'])->assertStatus(422);
});

it('keeps the override out of the settings screen, and puts the check on every address field', function () {
    $fields = Addon::get(Settings::PACKAGE)->settingsBlueprint()->fields()->all();

    expect($fields->has('allow_private_hosts'))->toBeFalse()
        ->and($fields->has('allow_hosts'))->toBeFalse()
        ->and(array_key_exists('outbound', Settings::MAP))->toBeFalse();

    $sets = \Statamic\Facades\YAML::file(__DIR__.'/../../resources/blueprints/settings.yaml')->parse()['tabs']['sources']['sections'][0]['fields'][0]['field']['sets']['main']['sets'];
    $checked = [];

    foreach ($sets as $type => $set) {
        foreach ($set['fields'] as $field) {
            if ($field['handle'] === 'url') {
                expect(in_array('beacon_public_url', $field['field']['validate'] ?? [], true))->toBeTrue("the `{$type}` block's address is not checked");
                $checked[] = $type;
            }
        }
    }

    expect($checked)->toBe(['wordpress', 'http', 'feed', 'cap', 'gist']);
});
