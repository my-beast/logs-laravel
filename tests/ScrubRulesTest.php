<?php

declare(strict_types=1);

namespace MyBeast\Logs\Laravel\Tests;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use LogicException;
use Monolog\LogRecord;
use MyBeast\Logs\Laravel\Facades\Logs;
use MyBeast\Logs\Laravel\LogsServiceProvider;
use MyBeast\Logs\Laravel\Scrubbing\Scrubber;
use MyBeast\Logs\Laravel\Scrubbing\ScrubRules;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;

/**
 * An app's own scrub rules and patterns, and above all one that fails: every line is kept, nothing leaves as it was, and
 * the app's other channel says why, once.
 */
final class ScrubRulesTest extends TestCase
{
    /** Finds nothing in it, but gives up on the way: preg_replace() says null. */
    private const GIVES_UP = '/(?:\D+|<\d+>)*[!?]/';

    private string $file;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // The app's own log file beside it, as LOG_STACK=single,mybeast has it.
        $this->file = $this->spool.'.log';
        $app['config']->set('logging.channels.single', ['driver' => 'single', 'path' => $this->file, 'replace_placeholders' => true]);
        $app['config']->set('logging.channels.stack.channels', ['single', 'mybeast']);
        $app['config']->set('mybeast-logs.ship_after_response', false);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Scrubber::forget();
        parent::tearDown();
    }

    /** @return array<string, array{Closure, string}> */
    public static function thatFail(): array
    {
        return [
            'throws' => [fn (string $text): string => throw new RuntimeException("Cannot read \"{$text}\""), 'RuntimeException at '.__FILE__.':'],
            // PHP writes a zero byte into the name of such a class, and a log with one is no text to grep any more.
            'throws one without a name' => [fn (string $text): string => throw new class('Which one?') extends RuntimeException {}, 'RuntimeException@anonymous at '.__FILE__.':'],
            'warns' => [fn (string $text): string => $text.$text[5000], 'ErrorException at '.__FILE__.':'],
            'gives null' => [fn (string $text): ?string => null, 'it gave null, not a string.'],
            'forgets to return' => [function (string $text) {
                str_replace('Virtanen', '[name]', $text);
            }, 'it gave null, not a string.'],
            'gives a list' => [fn (string $text): array => [$text], 'it gave array, not a string.'],
            'its type says string' => [fn (string $text): string => preg_replace(self::GIVES_UP, '', 'foobar foobar foobar'), 'TypeError at '.__FILE__.':'],
            'its pattern gives up' => [fn (string $text) => preg_replace(self::GIVES_UP, '', 'foobar foobar foobar'), 'it gave null, not a string (Backtrack limit exhausted).'],
        ];
    }

    #[DataProvider('thatFail')]
    public function test_every_line_is_kept_and_nothing_leaves_as_it_was(Closure $rule, string $why): void
    {
        Logs::scrubUsing($rule);
        Route::get('/charges/{charge}', function (): string {
            Log::warning('Charging Virtanen', ['who' => 'Virtanen', 'lines' => 3, 'exception' => new RuntimeException('Virtanen has no card')]);
            Log::info('Charged Virtanen');

            return 'fine';
        });

        $this->get('/charges/7')->assertOk()->assertSee('fine');

        $lines = $this->spooled();
        $this->assertSame([ScrubRules::FAILED, ScrubRules::FAILED], array_column($lines, 'message'));
        $this->assertSame(['warning', 'info'], array_column($lines, 'level'));
        $this->assertSame([ScrubRules::FAILED, 3], [$lines[0]['context'][ScrubRules::FAILED], $lines[0]['context'][ScrubRules::FAILED.' 2']]);
        $this->assertSame([RuntimeException::class, ScrubRules::FAILED], [$lines[0]['context']['exception']['class'], $lines[0]['context']['exception']['message']]);
        $this->assertStringNotContainsString('Virtanen', (string) json_encode($lines));
        $this->assertSame([], Fixtures::violations(['lines' => $lines], 'log-batch.schema.json'));

        // Two lines, ten texts: said once, with the rule's own place and the reason, and nothing of the text.
        $this->assertCount(1, $this->said());
        $this->assertStringContainsString('(Logs::scrubUsing() at '.__FILE__.':', $this->said()[0]);
        $this->assertStringContainsString('): '.$why, $this->said()[0]);
        $this->assertStringNotContainsString('Cannot read', $this->said()[0]);
        $this->assertStringContainsString('Charging Virtanen', (string) file_get_contents($this->file), 'The app\'s own file has it whole');
    }

    public function test_a_pattern_that_gives_up_leaves_the_marker_not_an_empty_line(): void
    {
        Scrubber::usePatterns(['/\bCUST-\d+\b/' => '[customer]', 'not a pattern' => 'x', self::GIVES_UP => '']);

        Log::info('CUST-1 is foobar foobar foobar', ['step' => 'CUST-2']);

        [$line] = $this->spooled();
        $this->assertSame([ScrubRules::FAILED, ['step' => '[customer]']], [$line['message'], $line['context']]);
        $this->assertCount(1, $this->said());
        $this->assertStringContainsString("a scrub rule of this app failed (pattern 3 of config('mybeast-logs.scrub')): it gave null, not a string (Backtrack limit exhausted).", $this->said()[0]);
    }

    public function test_a_rule_is_shown_what_the_patterns_left(): void
    {
        Logs::scrubUsing(fn (string $text): string => str_replace('[customer]', 'a customer', $text));
        Scrubber::usePatterns(['/\bCUST-\d+\b/' => '[customer]']);

        Log::info('CUST-1 wrote from anna@example.fi');

        $this->assertSame('a customer wrote from [email]', $this->spooled()[0]['message']);
    }

    public function test_a_broken_character_is_no_reason_to_fail(): void
    {
        // A name cut in the middle of its last letter, as substr() leaves it.
        $cut = 'Sent to Virtanen, Anna Hyvärinen and '.substr('Mä', 0, 2);
        Logs::scrubUsing(fn (string $text): string => preg_replace('/\bvirtanen\b/iu', '[name]', $text));
        Log::info($cut);

        Scrubber::forget();
        Scrubber::usePatterns(['/\bvirtanen\b/iu' => '[name]']);
        Log::info($cut);

        // Cut by the rule before.
        Scrubber::forget();
        Logs::scrubUsing(fn (string $text): string => substr($text, 0, 15));
        Logs::scrubUsing(fn (string $text): string => preg_replace('/aino/iu', '[name]', $text));
        Log::info('Paid by Aino Väli-Mäkelä');

        $this->assertSame(['Sent to [name], Anna Hyvärinen and M?', 'Sent to [name], Anna Hyvärinen and M?', 'Paid by [name] V?'], array_column($this->spooled(), 'message'));
        $this->assertSame([], $this->said());
    }

    public function test_a_rule_may_give_a_stringable(): void
    {
        Logs::scrubUsing(fn (string $text) => str($text)->replace('Virtanen', '[name]'));

        Log::info('Tenant Virtanen missing');

        $this->assertSame(['Tenant [name] missing'], array_column($this->spooled(), 'message'));
        $this->assertSame([], $this->said());
    }

    public function test_one_that_fails_among_others_is_enough_for_the_marker_and_the_next_text_is_read_again(): void
    {
        Scrubber::usePatterns(['/Virtanen/' => '[name]']);
        Logs::scrubUsing(fn (string $text): string => str_contains($text, 'Oy') ? throw new RuntimeException('Which one?') : $text);
        Logs::scrubUsing(fn (string $text): string => str_replace('Korhonen', '[name]', $text));

        foreach (['Virtanen and Korhonen', 'Virtanen Oy and Korhonen', 'Korhonen and Virtanen'] as $message) {
            Log::info($message);
        }

        $this->assertSame(['[name] and [name]', ScrubRules::FAILED, '[name] and [name]'], array_column($this->spooled(), 'message'));
    }

    public function test_a_rule_that_logs_ends_and_what_it_wrote_is_kept(): void
    {
        $asked = 0;
        Logs::scrubUsing(function (string $text) use (&$asked): string {
            $asked++;
            Log::debug('Looked for Virtanen in '.strlen($text).' characters');

            return str_replace('Virtanen', '[name]', $text);
        });

        Log::info('Charging Virtanen');

        // Its own line is asked about once more, and what it writes then would be the next.
        $this->assertSame(['Looked for [name] in 17 characters', 'Charging [name]'], array_column($this->spooled(), 'message'));
        $this->assertSame(2, $asked);
        $this->assertSame([], $this->said());
    }

    public function test_a_rule_that_reports_an_error_itself_has_failed_whatever_it_answers(): void
    {
        $asked = 0;
        // rescue() reports what it caught and gives the text back as it was. That report is a line too.
        Logs::scrubUsing(function (string $text) use (&$asked): string {
            $asked++;

            return rescue(fn (): string => throw new LogicException('Nobody knows Virtanen'), $text);
        });

        foreach (range(1, 5) as $n) {
            Log::info("Charging Virtanen, line {$n}", ['who' => 'Virtanen']);
        }

        $this->assertSame(1, $asked);
        $lines = $this->spooled();
        $this->assertSame(['error', 'info', 'info', 'info', 'info', 'info'], array_column($lines, 'level'));
        $this->assertSame([ScrubRules::FAILED], array_values(array_unique(array_column($lines, 'message'))));
        $this->assertSame(LogicException::class, $lines[0]['context']['exception']['class']);
        $this->assertStringNotContainsString('Virtanen', (string) json_encode($lines));
        $this->assertCount(1, $this->said());
        $this->assertStringContainsString('it reported an error itself', $this->said()[0]);
    }

    public function test_a_rule_that_fails_on_its_own_line_is_told_of_as_well(): void
    {
        Logs::scrubUsing(function (string $text): string {
            if (str_contains($text, 'aside')) {
                throw new RuntimeException('Not this one');
            }
            Log::debug('Put aside');

            return str_replace('Virtanen', '[name]', $text);
        });

        Log::info('Charging Virtanen');

        $this->assertSame([ScrubRules::FAILED, 'Charging [name]'], array_column($this->spooled(), 'message'));
        $this->assertSaidThoughALineStandsInsideAnother();
    }

    public function test_one_that_fails_in_a_line_written_while_another_is_written_is_told_of_as_well(): void
    {
        $this->startsAnew();
        Log::getLogger()->pushProcessor(function (LogRecord $record): LogRecord {
            $record->message === 'Put aside' || Log::debug('Put aside');

            return $record;
        });

        Log::info('Charging Virtanen');

        $this->assertSame([ScrubRules::FAILED, ScrubRules::FAILED], array_column($this->spooled(), 'message'));
        $this->assertSaidThoughALineStandsInsideAnother();
    }

    public function test_the_app_s_file_says_so_also_where_it_takes_errors_alone(): void
    {
        config(['logging.channels.single.level' => 'error']);
        $this->startsAnew();

        Log::info('Charging Virtanen');

        $this->assertCount(1, $this->said());
        $this->assertStringContainsString('.ERROR: My Beast logs: a scrub rule of this app failed', $this->said()[0]);
    }

    public function test_a_rule_that_waits_for_something_that_is_away_is_asked_once_not_at_every_line(): void
    {
        $asked = 0;
        Logs::scrubUsing(function (string $text) use (&$asked): string {
            $asked++;
            usleep(120_000);

            throw new RuntimeException('The cache is away');
        });

        foreach (range(1, 20) as $n) {
            Log::info("Line {$n} for Virtanen", ['who' => 'Virtanen']);
        }

        $this->assertSame(1, $asked);
        $this->assertSame(array_fill(0, 20, ScrubRules::FAILED), array_column($this->spooled(), 'message'));
    }

    public function test_a_secret_stays_at_home_though_the_rule_fails_on_its_name(): void
    {
        Logs::scrubUsing(fn (string $text): string => str_contains($text, 'password') ? throw new RuntimeException('Which one?') : $text);

        Log::info('Signing in', ['password' => 'hunter2', 'old_password' => ['hunter1'], 'who' => 'u1']);

        $this->assertSame([ScrubRules::FAILED => '[redacted]', ScrubRules::FAILED.' 2' => '[redacted]', 'who' => 'u1'], $this->spooled()[0]['context']);
    }

    public function test_a_secret_is_one_by_what_is_left_of_its_name(): void
    {
        Logs::scrubUsing(fn (string $text): string => strtr($text, ['pin' => 'secret', 'token' => 'word']));

        // The first is somebody's address, no secret's name; the next is one to the rule, the last without it.
        Log::info('Asked', ['secretary@example.fi' => 'taken', 'pin' => '1234', 'token' => 'abc', 'who' => 'u1']);

        $this->assertSame(['[email]' => 'taken', 'secret' => '[redacted]', 'word' => '[redacted]', 'who' => 'u1'], $this->spooled()[0]['context']);
    }

    public function test_names_that_read_the_same_once_scrubbed_are_as_many_facts_still(): void
    {
        Log::info('Sent', ['anna@example.fi' => 'taken', 'matti@example.fi' => 'refused', 'eeva@example.fi' => 'taken', 'list' => ['a', 'b']]);

        $this->assertSame(['[email]' => 'taken', '[email] 2' => 'refused', '[email] 3' => 'taken', 'list' => ['a', 'b']], $this->spooled()[0]['context']);
    }

    public function test_an_exception_stays_in_a_context_that_is_cut_though_the_rule_fails(): void
    {
        Logs::scrubUsing(fn (string $text): string => str_contains($text, 'word') ? $text : throw new RuntimeException('Which one?'));

        Log::info('Big', ['blob' => array_fill(0, 100, str_repeat('word ', 300)), 'exception' => new LogicException('Virtanen')]);

        $context = $this->spooled()[0]['context'];
        $this->assertStringContainsString('a line carries 16 KB', $context['_cut']);
        $this->assertSame([LogicException::class, ScrubRules::FAILED], [$context['exception']['class'], $context['exception']['message']]);
    }

    /** @return array<string, array{Closure}> */
    public static function withAnAtSign(): array
    {
        return [
            // PHP has Laravel's handler off meanwhile.
            'a deprecation that Laravel hands on' => [fn () => @trigger_error('Virtanen\'s old method', E_USER_DEPRECATED)],
            'a call of the app\'s own' => [fn () => @Log::info('Charging Virtanen')],
        ];
    }

    #[DataProvider('withAnAtSign')]
    public function test_a_warning_is_a_failure_also_below_an_at_sign(Closure $logs): void
    {
        config(['logging.deprecations' => ['channel' => 'stack', 'trace' => false]]);
        // A list that cannot be read is a warning nobody hears of there, and the rule would go on without it.
        Logs::scrubUsing(fn (string $text): string => str_replace(file('/nowhere/names.txt') ?: [], '[name]', $text));
        [$level, $handler] = [error_reporting(), self::handler()];

        $logs();

        $this->assertSame([ScrubRules::FAILED], array_column($this->spooled(), 'message'));
        $this->assertStringContainsString('ErrorException at '.__FILE__, $this->said()[0]);
        $this->assertSame([$level, $handler], [error_reporting(), self::handler()]);
    }

    public function test_a_rule_that_minds_its_own_warnings_is_left_to_it(): void
    {
        Logs::scrubUsing(fn (string $text): string => str_replace(@file('/nowhere/names.txt') ?: ['Virtanen'], '[name]', $text));

        Log::info('Charging Virtanen');
        @Log::info('Charged Virtanen');

        $this->assertSame(['Charging [name]', 'Charged [name]'], array_column($this->spooled(), 'message'));
        $this->assertSame([], $this->said());
    }

    public function test_the_log_says_it_once_an_hour(): void
    {
        $this->startsAnew();
        Log::info('Charging Virtanen');
        Log::info('Charging Virtanen');
        $this->assertCount(1, $this->said());

        // Another process within the hour - what this one remembers is gone - says nothing: the file beside the spool does.
        $this->startsAnew();
        Log::info('Sent again');
        $this->assertCount(1, $this->said());

        $this->anHourGoesBy();
        $this->startsAnew();
        Log::info('Sent again');
        $this->assertCount(2, $this->said());

        // A worker that lives on.
        $this->anHourGoesBy();
        Log::info('Sent again');
        $this->assertCount(2, $this->said(), 'It said so itself just now');
        (new ReflectionProperty(ScrubRules::class, 'toldAt'))->setValue(null, microtime(true) - 3700);
        Log::info('Sent again');
        $this->assertCount(3, $this->said());
        $this->assertCount(6, $this->spooled(), 'Every line is kept all the same');
    }

    public function test_where_no_file_can_be_kept_beside_the_spool_nothing_is_said_or_every_page_would(): void
    {
        config(['mybeast-logs.spool_path' => __FILE__.'/spool']);

        foreach (range(1, 3) as $page) {
            $this->startsAnew();
            Log::info("Page {$page} for Virtanen");
        }

        $this->assertSame([], $this->said());
        $this->assertStringContainsString('Page 3 for Virtanen', (string) file_get_contents($this->file));
    }

    public function test_a_log_that_fails_as_well_breaks_nothing(): void
    {
        // No folder to write it in: Monolog throws at the line.
        config(['logging.channels.gone' => ['driver' => 'single', 'path' => '/dev/null/laravel.log'], 'logging.default' => 'gone']);
        $this->startsAnew();

        Log::channel('mybeast')->info('Charging Virtanen');

        $this->assertSame([ScrubRules::FAILED], array_column($this->spooled(), 'message'));
    }

    /** Through the app's own logger Monolog would have taken it for a loop, and nothing would say why for an hour. */
    private function assertSaidThoughALineStandsInsideAnother(): void
    {
        $this->assertCount(1, $this->said());
        $this->assertStringNotContainsString('infinite logging loop', (string) file_get_contents($this->file));
    }

    private static function handler(): mixed
    {
        $handler = set_error_handler(null);
        restore_error_handler();

        return $handler;
    }

    /** @return list<string> the SDK's own lines in the app's log file */
    private function said(): array
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->file)), fn (string $line): bool => str_contains($line, 'My Beast logs:')));
    }

    /** For the file beside the spool, that is. PHP 8.2 goes by what it read of it before, though touch() came after. */
    private function anHourGoesBy(): void
    {
        touch($this->spool.'/.said-scrub-rule', time() - 3700);
        clearstatcache();
    }

    /** As a new process of the app: its rule given again, nothing remembered. */
    private function startsAnew(): void
    {
        (new LogsServiceProvider($this->app))->register();
        Logs::scrubUsing(fn (string $text): string => throw new RuntimeException('Nobody answered'));
    }
}
