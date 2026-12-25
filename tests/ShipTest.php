<?php

declare(strict_types=1);

namespace MyBeast\Logs\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use MyBeast\Logs\Laravel\Facades\Logs;
use MyBeast\Logs\Laravel\Spool\Spool;
use MyBeast\Logs\Laravel\Transport\Shipper;

/** From the spool to the service: in order, in batches, nothing lost while it is away and nothing sent twice. */
final class ShipTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // These tests send by hand: no short round after each artisan call.
        $app['config']->set('mybeast-logs.ship_after_response', false);
    }

    public function test_lines_go_in_batches_gzip_with_the_secret_and_leave_the_spool(): void
    {
        config(['mybeast-logs.batch_size' => 500]);
        $this->app->forgetInstance(Shipper::class);
        Http::fake(['logs.example.test/*' => fn (Request $request) => Http::response(['accepted' => count(self::sentLines($request)), 'duplicates' => 0, 'refused' => []], 202)]);

        for ($i = 1; $i <= 1200; $i++) {
            Log::info("line {$i}");
        }

        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 1200 line(s).')->assertSuccessful();

        $sent = Http::recorded()->map(fn (array $pair): array => self::sentLines($pair[0]));
        $this->assertSame([500, 500, 200], $sent->map(fn (array $lines): int => count($lines))->all());
        $this->assertSame(array_map(fn (int $i): string => "line {$i}", range(1, 1200)), $sent->flatten(1)->pluck('message')->all());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://logs.example.test/v1/logs'
            && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
            && $request->hasHeader('Content-Encoding', 'gzip'));
        $this->assertSame([], Fixtures::violations(['lines' => self::sentLines(Http::recorded()->first()[0])], 'log-batch.schema.json'));
        $this->assertSame([], $this->spooled());
    }

    public function test_while_the_service_is_away_nothing_is_lost_and_nothing_comes_twice(): void
    {
        $up = false;
        $stored = [];
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$up, &$stored) {
            if (! $up) {
                throw new ConnectionException('Connection refused');
            }

            $lines = self::sentLines($request);
            $stored = [...$stored, ...array_column($lines, 'message')];

            return Http::response(['accepted' => count($lines), 'duplicates' => 0, 'refused' => []], 202);
        }]);
        // The app writes through the real channel; the SDK's own words go to the spy.
        $channel = Log::channel('mybeast');
        Log::spy();

        // Down: every round fails, the lines wait, and more keep coming.
        for ($round = 1; $round <= 3; $round++) {
            foreach (range(1, 10) as $i) {
                $channel->info("round {$round} line {$i}");
            }

            $this->artisan('mybeast:logs-ship')->expectsOutputToContain('The rest waits')->assertFailed();
        }

        $this->assertCount(30, $this->spooled());
        // A long outage leaves one file waiting and the journal, not a file per round.
        $this->assertCount(1, glob($this->spool.'/ready/*.ndjson'));
        $this->assertNotNull(Logs::spool()->state()['failing_since'] ?? null);
        // Said once when it started failing, not on every round.
        Log::shouldHaveReceived('warning')->with('My Beast logs: lines wait in the spool, the service did not take them', \Mockery::any())->once();

        // Up again: everything, in the order written, once.
        $up = true;
        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 30 line(s).')->assertSuccessful();

        $expected = [];
        foreach (range(1, 3) as $round) {
            foreach (range(1, 10) as $i) {
                $expected[] = "round {$round} line {$i}";
            }
        }
        $this->assertSame($expected, $stored);
        $this->assertSame([], $this->spooled());
        $this->assertArrayNotHasKey('failing_since', Logs::spool()->state());
        Log::shouldHaveReceived('info')->with('My Beast logs: the service takes lines again', \Mockery::any())->once();
    }

    public function test_a_batch_cut_short_by_a_failure_goes_on_where_it_stopped(): void
    {
        config(['mybeast-logs.batch_size' => 2]);
        $this->app->forgetInstance(Shipper::class);
        $calls = 0;
        $stored = [];
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$calls, &$stored) {
            if (++$calls === 2) {
                return Http::response('upstream away', 503);
            }

            $stored = [...$stored, ...array_column(self::sentLines($request), 'message')];

            return Http::response(['accepted' => 2, 'duplicates' => 0, 'refused' => []], 202);
        }]);

        foreach (['a', 'b', 'c', 'd', 'e'] as $message) {
            Log::info($message);
        }

        $this->artisan('mybeast:logs-ship')->assertFailed();
        $this->assertSame(['a', 'b'], $stored);
        $this->assertSame(['c', 'd', 'e'], array_column($this->spooled(), 'message'));

        $this->artisan('mybeast:logs-ship')->assertSuccessful();
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], $stored);
    }

    public function test_a_revoked_secret_keeps_the_lines(): void
    {
        Http::fake(['logs.example.test/*' => Http::response(['message' => 'unauthenticated'], 401)]);

        Log::info('kept');
        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('answered 401')->assertFailed();

        $this->assertSame(['kept'], array_column($this->spooled(), 'message'));
    }

    public function test_an_answer_that_is_not_the_service_s_takes_nothing(): void
    {
        $answer = null;
        $followed = [];
        Http::fake(['logs.example.test/*' => function (Request $request, array $options) use (&$answer, &$followed) {
            $followed[] = $options['allow_redirects'] ?? 'followed';

            return $answer();
        }]);

        Log::info('kept');

        foreach ([
            // A gate in front of the service sends a stranger elsewhere; where that leads answers 200 to anything.
            'a redirect' => [fn () => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/']), 'was not the service\'s (302'],
            // A page that answers in the service's stead: a captive portal, a host's "moved" page.
            'a page in its stead' => [fn () => Http::response('<html>Welcome</html>', 200, ['Content-Type' => 'text/html']), 'was not the service\'s (200 text/html'],
            // JSON of some other thing.
            'a yes of something else' => [fn () => Http::response(['status' => 'ok'], 200), 'did not say what it took'],
        ] as $case => [$answer, $why]) {
            $this->artisan('mybeast:logs-ship')->expectsOutputToContain($why)->assertFailed();
            $this->assertSame(['kept'], array_column($this->spooled(), 'message'), "The line was lost to {$case}.");
        }

        $this->assertSame([], glob($this->spool.'/failed/*.ndjson'));

        // The service itself answers: the line goes, once.
        $answer = fn () => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202);
        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 1 line(s).')->assertSuccessful();
        $this->assertSame([], $this->spooled());
        $this->assertSame([false, false, false, false], $followed, 'A redirect is never followed: where it leads is not the service.');
    }

    public function test_a_refusal_that_is_not_the_service_s_sets_nothing_aside(): void
    {
        // The door refuses a body whole in JSON (422). A page with such a status is something in front of it: a
        // proxy's own "400 Bad Request" (plain HTTP sent to an HTTPS port), a firewall's 422. The lines are fine.
        $answers = [
            Http::response('<html><h1>400 Bad Request</h1>The plain HTTP request was sent to HTTPS port</html>', 400, ['Content-Type' => 'text/html']),
            Http::response('<html>Unprocessable</html>', 422, ['Content-Type' => 'text/html']),
            Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202),
        ];
        Http::fake(['logs.example.test/*' => function () use (&$answers) {
            return array_shift($answers);
        }]);

        Log::info('kept');

        foreach ([400, 422] as $status) {
            $this->artisan('mybeast:logs-ship')->expectsOutputToContain("was not the service's ({$status}")->assertFailed();
            $this->assertSame(['kept'], array_column($this->spooled(), 'message'), "A page with a {$status} set the line aside.");
            $this->assertSame([], glob($this->spool.'/failed/*.ndjson'));
        }

        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 1 line(s).')->assertSuccessful();
        $this->assertSame([], $this->spooled());
    }

    public function test_too_big_goes_again_in_halves(): void
    {
        $sizes = [];
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$sizes) {
            $sizes[] = $count = count(self::sentLines($request));

            return $count > 100
                ? Http::response(['message' => 'Too many lines in one upload'], 413)
                : Http::response(['accepted' => $count, 'duplicates' => 0, 'refused' => []], 202);
        }]);

        for ($i = 0; $i < 300; $i++) {
            Log::info("line {$i}");
        }

        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 300 line(s).')->assertSuccessful();
        $this->assertSame([300, 150, 75, 75, 75, 75], $sizes);
    }

    public function test_a_web_server_s_own_too_big_is_halved_too(): void
    {
        // The limit of the web server in front of the service is a limit all the same, in a page of its own words.
        $sizes = [];
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$sizes) {
            $sizes[] = $count = count(self::sentLines($request));

            return $count > 100
                ? Http::response('<html><h1>413 Request Entity Too Large</h1></html>', 413, ['Content-Type' => 'text/html'])
                : Http::response(['accepted' => $count, 'duplicates' => 0, 'refused' => []], 202);
        }]);

        for ($i = 0; $i < 300; $i++) {
            Log::info("line {$i}");
        }

        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 300 line(s).')->assertSuccessful();
        $this->assertSame([300, 150, 75, 75, 75, 75], $sizes);
    }

    public function test_a_body_refused_whole_is_set_aside_and_the_rest_goes_on(): void
    {
        config(['mybeast-logs.batch_size' => 1]);
        $this->app->forgetInstance(Shipper::class);
        Http::fake(['logs.example.test/*' => function (Request $request) {
            return self::sentLines($request)[0]['message'] === 'poison'
                ? Http::response(['message' => 'Not JSON.'], 422)
                : Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202);
        }]);

        Log::info('poison');
        Log::info('fine');

        $this->artisan('mybeast:logs-ship')->assertSuccessful();
        $this->assertSame([], $this->spooled());
        $failed = glob($this->spool.'/failed/*.ndjson');
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('"poison"', (string) file_get_contents($failed[0]));
        Http::assertSentCount(2);
    }

    public function test_lines_the_service_refuses_one_by_one_are_not_sent_again(): void
    {
        Http::fake(['logs.example.test/*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => [['id' => 'x', 'reason' => 'at: older than the 14 days this environment keeps lines']]], 202)]);
        $channel = Log::channel('mybeast');
        Log::spy();

        $channel->info('one');
        $channel->info('two');

        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('The service refused 1.')->assertSuccessful();
        $this->assertSame([], $this->spooled());
        Log::shouldHaveReceived('warning')->with('My Beast logs: the service refused 1 line(s); they were dropped', ['reason' => 'at: older than the 14 days this environment keeps lines', 'ids' => ['x']])->once();
    }

    public function test_a_whole_spool_that_is_too_old_is_one_warning_not_one_a_line(): void
    {
        // Two weeks without the service: what waited is older than its environment keeps lines - all but the newest.
        $old = 'at: older than the 14 days this environment keeps lines';
        Http::fake(['logs.example.test/*' => function (Request $request) use ($old) {
            $refused = [];

            foreach (self::sentLines($request) as $line) {
                if ($line['message'] !== 'new') {
                    // A reason that is no text is none of today's service: it must not stop the sending of one to come.
                    $refused[] = ['id' => $line['id'], 'reason' => ['old' => $old, 'odd' => 'level', 'later' => ['code' => 'age']][$line['message']]];
                }
            }

            return Http::response(['accepted' => count(self::sentLines($request)) - count($refused), 'duplicates' => 0, 'refused' => $refused], 202);
        }]);

        $ids = [];
        for ($i = 0; $i < 1200; $i++) {
            Logs::spool()->append((string) json_encode(['id' => $ids[] = "line-{$i}", 'message' => 'old']));
        }
        Logs::spool()->append((string) json_encode(['id' => 'odd-1', 'message' => 'odd']));
        Logs::spool()->append((string) json_encode(['id' => 'later-1', 'message' => 'later']));
        Logs::spool()->append((string) json_encode(['id' => 'new-1', 'message' => 'new']));
        Log::spy();

        $this->artisan('mybeast:logs-ship')->expectsOutputToContain('Sent 1 line(s). The service refused 1202.')->assertSuccessful();

        Http::assertSentCount(3);
        $this->assertSame([], $this->spooled());
        Log::shouldHaveReceived('warning')->times(3);
        Log::shouldHaveReceived('warning')->with('My Beast logs: the service refused 1200 line(s); they were dropped', ['reason' => $old, 'ids' => array_slice($ids, 0, 10)])->once();
        Log::shouldHaveReceived('warning')->with('My Beast logs: the service refused 1 line(s); they were dropped', ['reason' => 'level', 'ids' => ['odd-1']])->once();
        Log::shouldHaveReceived('warning')->with('My Beast logs: the service refused 1 line(s); they were dropped', ['reason' => '{"code":"age"}', 'ids' => ['later-1']])->once();
    }

    public function test_past_the_months_limit_lines_are_dropped_and_said_once_a_month(): void
    {
        $answers = [
            ['accepted' => 0, 'duplicates' => 0, 'refused' => [['id' => 'a', 'reason' => 'monthly-limit'], ['id' => 'b', 'reason' => 'monthly-limit']]],
            ['accepted' => 0, 'duplicates' => 0, 'refused' => [['id' => 'c', 'reason' => 'monthly-limit'], ['id' => 'd', 'reason' => 'level']]],
            ['accepted' => 1, 'duplicates' => 0, 'refused' => []],
        ];
        Http::fake(['logs.example.test/*' => function () use (&$answers) {
            return Http::response(array_shift($answers), 202);
        }]);
        $channel = Log::channel('mybeast');
        Log::spy();

        $channel->info('one');
        $channel->info('two');
        Logs::ship();
        $channel->info('three');
        $channel->info('four');
        Logs::ship();

        // Dropped, not kept: the service would refuse them again until the 1st. Said once, not once a line; a line
        // refused for a reason of its own still has its warning.
        $this->assertSame([], $this->spooled());
        Log::shouldHaveReceived('warning')->with("My Beast logs: the project has used up this month's lines; the service drops the rest until the 1st (UTC).", ['dropped' => 2])->once();
        Log::shouldHaveReceived('warning')->with('My Beast logs: the service refused 1 line(s); they were dropped', ['reason' => 'level', 'ids' => ['d']])->once();
        Log::shouldHaveReceived('warning')->twice();

        $channel->info('five');
        Logs::ship();
        Log::shouldHaveReceived('info')->with('My Beast logs: the service takes lines again.')->once();
        $this->assertArrayNotHasKey('monthly_limit', app(Spool::class)->state());
    }

    public function test_a_full_spool_keeps_no_more_and_says_so_when_there_is_room(): void
    {
        config(['mybeast-logs.spool_max_mb' => 1]);
        $this->app->forgetInstance(Spool::class);
        $this->app->forgetInstance(Shipper::class);
        $this->app->forgetInstance('log');
        $up = false;
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$up) {
            if (! $up) {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(['accepted' => count(self::sentLines($request)), 'duplicates' => 0, 'refused' => []], 202);
        }]);

        $text = str_repeat('a few words ', 100);
        for ($i = 0; $i < 1000; $i++) {
            Log::info("{$i} {$text}");
        }

        $this->artisan('mybeast:logs-ship')->assertFailed();
        $this->assertNotNull(Logs::spool()->fullSince());
        $waiting = count($this->spooled());

        Log::info('not kept: the spool is full');
        $this->assertCount($waiting, $this->spooled());

        $up = true;
        $this->artisan('mybeast:logs-ship')->assertSuccessful();
        $this->assertNull(Logs::spool()->fullSince());

        // The next round carries the line that says what was not kept.
        $this->artisan('mybeast:logs-ship')->assertSuccessful();
        $last = self::sentLines(Http::recorded()->last()[0]);
        $this->assertSame('mybeast-logs', $last[0]['channel']);
        $this->assertStringContainsString('the spool was full from', $last[0]['message']);
    }

    public function test_without_a_scheduler_the_lines_go_again_once_the_service_is_back(): void
    {
        [$up, $calls, $stored] = [false, 0, []];
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$up, &$calls, &$stored) {
            $calls++;

            if (! $up) {
                throw new ConnectionException('Connection refused');
            }

            $stored = [...$stored, ...array_column($lines = self::sentLines($request), 'message')];

            return Http::response(['accepted' => count($lines), 'duplicates' => 0, 'refused' => []], 202);
        }]);
        $channel = Log::channel('mybeast');
        Log::spy();

        // Nobody runs mybeast:logs-ship here: a request's own short round is all there is, and one of them fails.
        $channel->info('one');
        app(Shipper::class)->shipSoon();
        $this->assertSame(1, $calls);

        // The service is back a moment later. Nobody knows, and for 90 seconds no request tries: it could be the one
        // that waits on a service that is away.
        $up = true;
        $channel->info('two');
        $this->lastTried(secondsAgo: 80);
        app(Shipper::class)->shipSoon();
        $this->assertSame(1, $calls);
        $this->assertCount(2, $this->spooled());

        // Then one does, and everything goes, in order.
        $this->lastTried(secondsAgo: 90);
        app(Shipper::class)->shipSoon();
        $this->assertSame(['one', 'two'], $stored);
        $this->assertSame([], $this->spooled());
        $this->assertArrayNotHasKey('failing_since', Logs::spool()->state());
        Log::shouldHaveReceived('info')->with('My Beast logs: the service takes lines again', \Mockery::any())->once();

        // And from here on every two seconds again.
        $channel->info('three');
        $this->lastTried(secondsAgo: 2);
        app(Shipper::class)->shipSoon();
        $this->assertSame(['one', 'two', 'three'], $stored);
    }

    public function test_while_the_service_stays_away_one_request_in_90_seconds_tries_for_two_at_most(): void
    {
        $timeouts = [];
        Http::fake(['logs.example.test/*' => function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = [$options['timeout'], $options['connect_timeout']];

            throw new ConnectionException('Connection timed out');
        }]);
        $channel = Log::channel('mybeast');
        Log::spy();

        for ($quiet = 1; $quiet <= 3; $quiet++) {
            for ($request = 1; $request <= 20; $request++) {
                $channel->info("request {$quiet}-{$request}");
                app(Shipper::class)->shipSoon();
            }

            $this->lastTried(secondsAgo: 90);
        }

        $this->assertSame([[2, 1], [2, 1], [2, 1]], $timeouts);
        $this->assertCount(60, $this->spooled());
        Log::shouldHaveReceived('warning')->with('My Beast logs: lines wait in the spool, the service did not take them', \Mockery::any())->once();
    }

    public function test_where_the_scheduler_tries_a_request_does_not(): void
    {
        Http::fake(['logs.example.test/*' => Http::response(['message' => 'upstream away'], 503)]);

        Log::info('one');
        $this->artisan('mybeast:logs-ship')->assertFailed();

        // Every 10 seconds as it comes, every 60 at the slowest - and a round starts a moment late now and then.
        foreach ([10, 60, 65] as $secondsAgo) {
            $this->lastTried($secondsAgo);
            Log::info('two');
            app(Shipper::class)->shipSoon();
        }

        Http::assertSentCount(1);
    }

    public function test_a_long_round_that_fails_at_its_end_was_a_try_until_then(): void
    {
        Http::fake(['logs.example.test/*' => function () {
            // Many batches went before this one: the round began two minutes ago.
            $this->lastTried(secondsAgo: 120);

            return Http::response(['message' => 'upstream away'], 503);
        }]);

        Log::info('one');
        $this->artisan('mybeast:logs-ship')->assertFailed();
        app(Shipper::class)->shipSoon();

        Http::assertSentCount(1);
    }

    public function test_on_a_full_disk_too_one_request_in_90_seconds_tries(): void
    {
        $calls = 0;
        Http::fake(['logs.example.test/*' => function () use (&$calls) {
            $calls++;

            throw new ConnectionException('Connection timed out');
        }]);
        Log::channel('mybeast')->info('one');
        Log::spy();
        // Not a byte is left for the notes in state.json. The lock's own time still changes.
        mkdir($this->spool.'/state.json');

        for ($request = 1; $request <= 20; $request++) {
            app(Shipper::class)->shipSoon();
        }
        touch($this->spool.'/ship.lock', time() - 80);
        app(Shipper::class)->shipSoon();
        $this->assertSame(1, $calls);

        touch($this->spool.'/ship.lock', time() - 90);
        app(Shipper::class)->shipSoon();
        app(Shipper::class)->shipSoon();
        $this->assertSame(2, $calls);
    }

    public function test_a_clock_set_back_does_not_stop_the_sending(): void
    {
        Http::fake(['logs.example.test/*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);

        Log::info('one');
        $this->lastTried(secondsAgo: -86_400);
        app(Shipper::class)->shipSoon();

        $this->assertSame([], $this->spooled());
    }

    public function test_a_request_that_logs_nothing_sends_what_others_left(): void
    {
        Http::fake(['logs.example.test/*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202)]);

        Log::info('the last line before a quiet night');
        $this->nextRequest();
        app(Shipper::class)->shipSoon();
        $this->assertSame([], $this->spooled());

        // Nothing waits any more: no call, and no round either.
        $this->lastTried(secondsAgo: 90);
        app(Shipper::class)->shipSoon();
        Http::assertSentCount(1);
        $this->assertLessThanOrEqual(time() - 90, Logs::spool()->state()['last_try']);
    }

    public function test_without_a_scheduler_the_spool_keeps_to_its_cap_and_empties_again(): void
    {
        $up = false;
        $this->smallSpool(function (Request $request) use (&$up) {
            if (! $up) {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(['accepted' => count(self::sentLines($request)), 'duplicates' => 0, 'refused' => []], 202);
        });

        // 2.4 MB of lines for a spool of 1 MB; a request's short round is all that ever runs.
        $this->write(2000, fn () => app(Shipper::class)->shipSoon());

        $this->assertNotNull(Logs::spool()->fullSince());
        $this->assertLessThan(1.2 * 1024 * 1024, Logs::spool()->waitingBytes());

        // The service is back. A full spool takes no line, so no request has written one: it goes all the same.
        $up = true;
        $this->nextRequest();
        $this->lastTried(secondsAgo: 90);
        app(Shipper::class)->shipSoon();
        $this->assertNull(Logs::spool()->fullSince());
        $this->assertStringContainsString('the spool was full from', $this->spooled()[count($this->spooled()) - 1]['message']);

        $this->nextRequest();
        Log::info('kept again');
        $this->lastTried(secondsAgo: 2);
        app(Shipper::class)->shipSoon();
        $this->assertSame([], $this->spooled());
        $this->assertSame('kept again', self::sentLines(Http::recorded()->last()[0])[count(self::sentLines(Http::recorded()->last()[0])) - 1]['message']);
    }

    public function test_a_long_round_makes_room_with_every_batch_and_no_writer_closes_it_meanwhile(): void
    {
        $kept = [];
        $this->smallSpool(function (Request $request) use (&$kept) {
            if (count($kept) < 2) {
                // Another process writes two lines while this round sends - at the moment when the note of how much of
                // the file has gone is being written: to it all of the file still waits.
                $file = Logs::spool()->readyFiles()[0];
                $note = @file_get_contents($file.'.offset');
                file_put_contents($file.'.offset', '');
                $other = new Spool(Logs::spool()->directory(), 1024 * 1024);
                $kept[] = [$other->append('{"message":"meanwhile"}'), $other->append('{"message":"meanwhile"}')];
                file_put_contents($file.'.offset', (string) $note);
            }

            return Http::response(['accepted' => count(self::sentLines($request)), 'duplicates' => 0, 'refused' => []], 202);
        });
        config(['mybeast-logs.batch_size' => 50]);
        $this->nextRequest();
        $this->write(200, kilobytes: 12);
        $this->assertNotNull(Logs::spool()->fullSince());

        $this->artisan('mybeast:logs-ship')->assertSuccessful();

        // Full before the first batch; after it there is room, and nobody says otherwise.
        $this->assertSame([[false, false], [true, true]], $kept);
        $this->assertNull(Logs::spool()->fullSince());
        $this->assertSame([], $this->spooled());
    }

    public function test_a_long_round_keeps_to_the_cap_as_well(): void
    {
        // The app writes twice what goes with a batch: 0.6 MB leave, 1.2 MB come.
        $this->smallSpool(function (Request $request) {
            $this->write(100, kilobytes: 12);

            return Http::response(['accepted' => count(self::sentLines($request)), 'duplicates' => 0, 'refused' => []], 202);
        });
        config(['mybeast-logs.batch_size' => 50]);
        $this->nextRequest();
        $this->write(50, kilobytes: 12);

        app(Shipper::class)->ship(maxBatches: 8);

        $this->assertLessThan(2.4 * 1024 * 1024, Logs::spool()->waitingBytes());
    }

    public function test_a_full_disk_does_not_send_the_same_lines_again_and_again(): void
    {
        $sent = [];
        Http::fake(['logs.example.test/*' => function (Request $request) use (&$sent) {
            $sent = [...$sent, ...array_column($lines = self::sentLines($request), 'message')];

            return Http::response(['accepted' => count($lines), 'duplicates' => 0, 'refused' => []], 202);
        }]);
        config(['mybeast-logs.batch_size' => 2]);
        $this->nextRequest();
        foreach (['one', 'two', 'three', 'four', 'five'] as $message) {
            Log::info($message);
        }
        // No place for the note of how far a round got in a file.
        Logs::spool()->rotate();
        mkdir(Logs::spool()->readyFiles()[0].'.offset');

        $this->artisan('mybeast:logs-ship')->assertSuccessful();

        $this->assertSame(['one', 'two', 'three', 'four', 'five'], $sent);
        $this->assertSame([], Logs::spool()->readyFiles());
    }

    public function test_a_full_spool_whose_files_were_deleted_by_hand_opens_again(): void
    {
        Http::fake();
        Log::info('one');
        file_put_contents($this->spool.'/.full', (string) (time() - 3600));
        unlink($this->spool.'/current.ndjson');

        app(Shipper::class)->shipSoon();

        $this->assertNull(Logs::spool()->fullSince());
        Http::assertNothingSent();
    }

    public function test_the_spool_keeps_to_its_cap_where_nobody_sends_at_all(): void
    {
        // MYBEAST_LOGS_SHIP_AFTER_RESPONSE=false and a scheduler that died, or one command that runs for weeks.
        $this->smallSpool(fn () => Http::response(['accepted' => 1, 'duplicates' => 0, 'refused' => []], 202));

        $this->write(2000);

        $this->assertNotNull(Logs::spool()->fullSince());
        $this->assertLessThan(1.2 * 1024 * 1024, Logs::spool()->waitingBytes());
        Http::assertNothingSent();
    }

    /** So many lines, straight into the spool: what the channel makes of a line is not the matter here. */
    private function write(int $lines, ?\Closure $afterEach = null, float $kilobytes = 1.2): void
    {
        for ($i = 0; $i < $lines; $i++) {
            Logs::spool()->append((string) json_encode(['message' => $i.' '.str_repeat('a few word', (int) ($kilobytes * 100))]));
            $afterEach === null || $afterEach();
        }
    }

    /** A spool of 1 MB (spool_max_mb) and what the service answers. */
    private function smallSpool(\Closure $service): void
    {
        config(['mybeast-logs.spool_max_mb' => 1]);
        $this->nextRequest();
        Http::fake(['logs.example.test/*' => $service]);
    }

    /** The next request is another process under PHP-FPM: it has written nothing yet. */
    private function nextRequest(): void
    {
        $this->app->forgetInstance(Spool::class);
        $this->app->forgetInstance(Shipper::class);
        $this->app->forgetInstance('log');
        Log::clearResolvedInstances();
    }

    /** The SDK goes by the server's clock: the last round moves back in its notes. */
    private function lastTried(int $secondsAgo): void
    {
        $spool = Logs::spool();
        $spool->saveState(['last_try' => time() - $secondsAgo] + $spool->state());
    }

    public function test_one_sender_at_a_time(): void
    {
        Http::fake();
        Log::info('waits for the one that sends');

        $result = Logs::spool()->exclusively(fn () => Logs::ship());

        $this->assertTrue($result->busy);
        Http::assertNothingSent();
    }
}
