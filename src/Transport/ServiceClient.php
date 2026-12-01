<?php

declare(strict_types=1);

namespace MyBeast\Logs\Laravel\Transport;

use Illuminate\Support\Facades\Http;
use Throwable;

/** The host server talking to the service with its server secret (MYBEAST_LOGS_SECRET). */
final readonly class ServiceClient
{
    public function __construct(
        private string $url,
        private string $secret,
    ) {}

    /**
     * One batch to POST /v1/logs, gzip. The lines are JSON already (as the spool keeps them): the body is put together,
     * not encoded again. The service answers per line: refused ones are named and never sent again.
     *
     * Only the service's own answer counts. A redirect is never followed - where it leads is not the service - and
     * every answer of the door is JSON, its refusals too: a page is something in front of it (a gate, a captive
     * portal, a host's "moved" page, a proxy's own error), which neither took the lines nor refused them. Such an
     * answer is no answer (status 0), so the lines wait. A web server's own 413 alone is taken at its word: its
     * limit holds whoever words it, and the batch goes again in halves.
     *
     * @param  list<string>  $lines
     * @return array{accepted: int, duplicates: int, refused: list<array{id: ?string, reason: string}>}
     */
    public function send(array $lines, int $timeout, int $connectTimeout): array
    {
        $body = (string) gzencode('{"lines":['.implode(',', $lines).']}', 6);

        try {
            $response = Http::withToken($this->secret)
                ->acceptJson()
                ->withoutRedirecting()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->withHeaders(['Content-Encoding' => 'gzip'])
                ->withBody($body, 'application/json')
                ->post($this->url.'/v1/logs');
        } catch (Throwable $e) {
            throw new TransportFailed('The service could not be reached: '.$e->getMessage(), 0, $e);
        }

        $answer = $response->json();

        if (! is_array($answer) && $response->status() !== 413) {
            throw new TransportFailed('The answer was not the service\'s ('.$response->status().' '.mb_substr((string) $response->header('Content-Type'), 0, 60).'): '.mb_substr($response->body(), 0, 120));
        }

        if (! $response->successful()) {
            throw new TransportFailed('The service answered '.$response->status().': '.mb_substr($response->body(), 0, 300), $response->status());
        }

        // A yes says how many lines it took. JSON of some other thing took none.
        if (! is_int($answer['accepted'] ?? null)) {
            throw new TransportFailed('The service did not say what it took: '.mb_substr($response->body(), 0, 200));
        }

        return [
            'accepted' => $answer['accepted'],
            'duplicates' => (int) ($answer['duplicates'] ?? 0),
            'refused' => array_values(array_filter((array) ($answer['refused'] ?? []), 'is_array')),
        ];
    }
}
