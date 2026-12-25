<?php

declare(strict_types=1);

namespace MyBeast\Logs\Laravel\Transport;

use Closure;
use Illuminate\Support\Facades\Log;
use MyBeast\Logs\Laravel\Spool\Spool;
use Throwable;

/**
 * Sends the spool to the service, oldest first, a batch at a time; a batch leaves the spool only once the service
 * itself answered yes - never on the word of something in front of it (a redirect, a page: ServiceClient). The
 * scheduler runs it every few seconds (mybeast:logs-ship); right after a response or a job its process runs a short
 * round too when lines wait, at most every 2 seconds per server. While the service is failing such a round comes only
 * when nobody has tried for 90 seconds: where the scheduler runs that is never, so no request waits on a service that
 * is away, and where none runs a request now and then finds out that it is back.
 *
 * What the service will never take is not retried for ever: lines it refuses one by one are dropped, with one warning
 * a round for each reason; a body it refuses whole (422) is set aside in failed/. A batch that is too big (413) goes
 * again in halves. Lines refused because the project's month is used up are dropped too, and said once a month
 * (monthLimit()).
 */
final readonly class Shipper
{
    private const SOON_EVERY_SECONDS = 2;

    /** While the service is failing: how long nobody has tried before a request does. The slowest scheduler comes every 60. */
    private const AGAIN_AFTER_SECONDS = 90;

    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    /** Refused lines a warning names by their ids; it counts them all. */
    private const NAMED = 10;

    /** @param  Closure(string, string): string  $notice  makes the spool's own line ("the spool was full …") */
    public function __construct(
        private Spool $spool,
        private ?ServiceClient $client,
        private int $batchSize,
        private Closure $notice,
    ) {}

    public function on(): bool
    {
        return $this->client !== null;
    }

    /**
     * After a response, a job or a command: a short round, when one is due. Whoever wrote the lines - where no scheduler
     * runs, the last ones of a quiet app would wait for its next line otherwise, and a full spool takes none at all.
     */
    public function shipSoon(): void
    {
        if ($this->client === null || ! $this->spool->waits()) {
            return;
        }

        $state = $this->spool->state();
        $lastTry = (int) ($state['last_try'] ?? $this->spool->lockedAt());
        // A round without a note of it: a full disk keeps none, so nobody knows whether the service takes lines.
        $unknown = $state === [] && $lastTry > 0;
        $wait = $unknown || isset($state['failing_since']) ? self::AGAIN_AFTER_SECONDS : self::SOON_EVERY_SECONDS;

        // The distance, not the order: once a clock is set back, the last try lies in the future.
        if (abs(time() - $lastTry) < $wait) {
            return;
        }

        $this->ship(timeout: 2, connectTimeout: 1, maxBatches: 2);
    }

    public function ship(int $timeout = 10, int $connectTimeout = 3, int $maxBatches = 100): ShipResult
    {
        if ($this->client === null) {
            return new ShipResult(waitingBytes: $this->spool->waitingBytes());
        }

        $client = $this->client;

        return $this->spool->exclusively(function () use ($client, $timeout, $connectTimeout, $maxBatches): ShipResult {
            $state = $this->spool->state();
            $state['last_try'] = time();
            $this->spool->saveState($state);

            $sent = 0;
            $refused = 0;
            $why = [];
            $size = $this->batchSize;
            $error = null;

            for ($batches = 0; $batches < $maxBatches; $batches++) {
                $this->spool->rotate();
                $file = $this->spool->readyFiles()[0] ?? null;

                if ($file === null) {
                    break;
                }

                $read = $this->spool->read($file, $size, self::MAX_BATCH_BYTES);

                if ($read['lines'] === []) {
                    $this->spool->done($file);

                    continue;
                }

                try {
                    $answer = $client->send($read['lines'], $timeout, $connectTimeout);
                } catch (TransportFailed $e) {
                    if ($e->status === 413 && count($read['lines']) > 1) {
                        $size = max(1, intdiv(count($read['lines']), 2));

                        continue;
                    }

                    if (in_array($e->status, [400, 422], true)) {
                        $this->spool->quarantine($read['lines']);
                        $this->spool->advance($file, $read['offset']);
                        Log::warning('My Beast logs: the service refused a batch whole; it is kept in '.$this->spool->directory().'/failed', ['reason' => $e->getMessage()]);

                        continue;
                    }

                    $error = $e->getMessage();
                    break;
                }

                foreach ($this->monthLimit($answer) as $line) {
                    $reason = $line['reason'] ?? '';
                    $why[is_scalar($reason) ? (string) $reason : (string) json_encode($reason)][] = $line['id'] ?? null;
                }

                $sent += $answer['accepted'] + $answer['duplicates'];
                $refused += count($answer['refused']);
                $read['end'] ? $this->spool->done($file) : $this->spool->advance($file, $read['offset']);

                // A round may take minutes: with a batch gone there is room again, and nobody else can close the spool.
                $this->cap();
            }

            $this->sayRefused($why);
            $this->remember($error, $sent);
            $this->cap();

            return new ShipResult($sent, $refused, $this->spool->waitingBytes(), $error);
        }) ?? ShipResult::busy();
    }

    /**
     * One warning for each reason, not one for each line: after a long outage a whole spool can be older than its
     * environment keeps lines, and that would be a line in the host's log for every line the app wrote.
     *
     * @param  array<string, list<string|null>>  $why  the ids of the lines refused in this round, by the reason
     */
    private function sayRefused(array $why): void
    {
        foreach ($why as $reason => $ids) {
            Log::warning('My Beast logs: the service refused '.count($ids).' line(s); they were dropped', [
                'reason' => (string) $reason,
                'ids' => array_slice(array_values(array_filter($ids, 'is_string')), 0, self::NAMED),
            ]);
        }
    }

    /** Since when it fails and why - said once when it starts and once when it ends, not on every round. */
    private function remember(?string $error, int $sent): void
    {
        $state = $this->spool->state();
        // Again, now that it is over: a long round that ends in a failure was a try until this moment.
        $state['last_try'] = time();

        if ($error !== null && ! isset($state['failing_since'])) {
            Log::warning('My Beast logs: lines wait in the spool, the service did not take them', ['reason' => $error]);
            $state['failing_since'] = time();
        }

        if ($error === null && isset($state['failing_since'])) {
            Log::info('My Beast logs: the service takes lines again', ['waited_seconds' => time() - (int) $state['failing_since'], 'sent' => $sent]);
            unset($state['failing_since']);
        }

        $state['last_error'] = $error;
        $this->spool->saveState($state);
    }

    /**
     * Past the project's monthly limit (its package's) the service refuses the rest of the month's lines as
     * `monthly-limit`. They are dropped like any refused line - sent again they would be refused again until the 1st,
     * UTC - but said once a month, and once when the service takes lines again, not once each: that would be a
     * warning for every line the app writes.
     *
     * @param  array{accepted: int, duplicates: int, refused: list<array<string, mixed>>}  $answer
     * @return list<array<string, mixed>> the lines refused for a reason of their own
     */
    private function monthLimit(array $answer): array
    {
        $others = array_values(array_filter($answer['refused'], fn (array $line): bool => ($line['reason'] ?? null) !== 'monthly-limit'));
        $over = count($answer['refused']) - count($others);
        $state = $this->spool->state();
        $noted = $state['monthly_limit'] ?? null;

        if ($over > 0 && $noted !== gmdate('Y-m')) {
            $state['monthly_limit'] = gmdate('Y-m');
            $this->spool->saveState($state);
            Log::warning("My Beast logs: the project has used up this month's lines; the service drops the rest until the 1st (UTC).", ['dropped' => $over]);
        } elseif ($over === 0 && $answer['accepted'] + $answer['duplicates'] > 0 && $noted !== null) {
            unset($state['monthly_limit']);
            $this->spool->saveState($state);
            Log::info('My Beast logs: the service takes lines again.');
        }

        return $others;
    }

    /** Over the cap new lines are not kept; back under it, a line says from when to when. */
    private function cap(): void
    {
        $since = $this->spool->checkCap();

        if ($since === null) {
            return;
        }

        try {
            $this->spool->append(($this->notice)(
                'warning',
                'My Beast logs: the spool was full from '.date('Y-m-d H:i:s', $since).' to '.date('Y-m-d H:i:s').' (its cap is reached while the service is away): lines written then were not kept.',
            ));
        } catch (Throwable) {
            // Saying so must not break a round.
        }
    }
}
