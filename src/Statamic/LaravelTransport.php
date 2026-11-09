<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Statamic;

use Bpmore\Beacon\Fetch\OutboundUrl;
use Bpmore\Beacon\Fetch\Request;
use Bpmore\Beacon\Fetch\Response;
use Bpmore\Beacon\Fetch\Transport;
use Bpmore\Beacon\Fetch\TransportFailed;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Factory;
use Throwable;

/**
 * The core's transport, on Laravel's HTTP client. A non-2xx status is a
 * response and not an exception (the poller decides what it means), and
 * only a failure to get any answer at all is thrown.
 *
 * Redirects are followed by hand, not by the client. A feed URL moving is
 * ordinary, but a public host answering with a redirect to a private
 * address is the way past a check that only looked at the first URL, so
 * every hop goes through the same check and the socket is pinned to the
 * address that passed.
 */
final class LaravelTransport implements Transport
{
    public const MAX_REDIRECTS = 5;

    public function __construct(
        private readonly Factory $http,
        private readonly OutboundUrl $guard,
    ) {}

    public function send(Request $request): Response
    {
        $url = (string) new Uri($request->url);
        $method = $request->method;
        $headers = array_merge(['User-Agent' => 'statamic-beacon (+https://hada.farm)'], $request->headers);
        $body = $request->body;

        for ($hop = 0; ; $hop++) {
            $to = $this->guard->check($url);

            try {
                $pending = $this->http
                    ->withHeaders($headers)
                    ->timeout($request->timeout)
                    ->connectTimeout(min($request->timeout, 5))
                    ->withOptions([
                        'allow_redirects' => false,
                        'curl' => [CURLOPT_RESOLVE => [$to->pin()]],
                    ]);

                $response = $method === 'POST'
                    ? $pending->withBody($body ?? '', $headers['Content-Type'] ?? 'application/json')->post($url)
                    : $pending->send($method, $url);
            } catch (Throwable $e) {
                throw new TransportFailed($e->getMessage(), 0, $e);
            }

            $location = $response->header('Location');

            if (! in_array($response->status(), [301, 302, 303, 307, 308], true) || $location === '') {
                break;
            }

            if ($hop >= self::MAX_REDIRECTS) {
                throw new TransportFailed('Gave up after '.self::MAX_REDIRECTS." redirects, the last to `{$location}`.");
            }

            $next = (string) UriResolver::resolve(new Uri($url), new Uri($location));

            // 301, 302 and 303 become a GET with no body, as a browser does;
            // 307 and 308 keep the method.
            if (in_array($response->status(), [301, 302, 303], true)) {
                $method = 'GET';
                $body = null;
                unset($headers['Content-Type']);
            }

            // A token was given for one host. A redirect to another host did
            // not earn it, and sending it there would leak it to whoever
            // answers.
            if (strcasecmp((new Uri($next))->getHost(), $to->host) !== 0) {
                unset($headers['Authorization']);
            }

            $url = $next;
        }

        $flat = [];
        foreach ($response->headers() as $name => $values) {
            $flat[$name] = (string) ($values[0] ?? '');
        }

        return new Response($response->status(), $flat, $response->body());
    }
}
