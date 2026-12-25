<?php

declare(strict_types=1);

namespace MyBeast\Logs\Laravel\Scrubbing;

use Closure;
use ErrorException;
use ReflectionFunction;
use Stringable;
use Throwable;

/**
 * What the host itself takes out of a text, after the built-in patterns: its patterns (config('mybeast-logs.scrub')),
 * then its rules (Logs::scrubUsing). One that fails costs no line: the text it was asked about leaves as FAILED, never
 * as it was, and the app's other channels say which one it was and why.
 *
 * mybeast/errors-laravel does the same with its own (Capture\ScrubRules): an app gives both the same rule.
 */
final class ScrubRules
{
    public const FAILED = '[scrub-rule-failed]';

    /** One that takes so long to fail waits for something that is away ... (seconds) */
    private const SLOW = 0.1;

    /** ... and is not asked again for so long, or each text of each line would wait for it once more. */
    private const REST = 10.0;

    private const WARNINGS = E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE;

    /** All that is still reported under "@". */
    private const SILENCED = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** @var array<string, Closure(string): ?string> by what the log calls them */
    private static array $patterns = [];

    /** @var list<Closure(string): string> */
    private static array $rules = [];

    /** @var (Closure(string): void)|null writes to the app's log */
    private static ?Closure $tell = null;

    /** Rules at work now: one that logs is asked about its own line meanwhile. */
    private static int $depth = 0;

    /** The rule at work has reported an error itself. */
    private static bool $reported = false;

    private static float $restsUntil = 0.0;

    private static float $toldAt = 0.0;

    /** @param  array<string, string>  $patterns  regex => replacement; one that does not compile is left out */
    public static function usePatterns(array $patterns): void
    {
        self::$patterns = [];
        $number = 0;

        foreach ($patterns as $pattern => $replacement) {
            $number++;

            if (is_string($pattern) && is_string($replacement) && @preg_match($pattern, '') !== false) {
                // By its place in the list: a pattern may hold the very name it takes out.
                self::$patterns["pattern {$number} of config('mybeast-logs.scrub')"] = static fn (string $text): ?string => preg_replace($pattern, $replacement, $text);
            }
        }
    }

    /** @param  Closure(string): string  $rule */
    public static function add(Closure $rule): void
    {
        self::$rules[] = $rule;
    }

    /** @param  (Closure(string): void)|null  $tell  writes to the app's log */
    public static function forget(?Closure $tell = null): void
    {
        self::$patterns = self::$rules = [];
        self::$tell = $tell;
        self::$restsUntil = self::$toldAt = 0.0;
    }

    /** Whether one is asked about a line that it wrote itself: what it writes now would be the next such line, without end. */
    public static function askedOfItself(): bool
    {
        return self::$depth > 1;
    }

    /**
     * An error is being reported. A rule that reports one itself, as rescue() does, has failed, whatever it answers:
     * asked about each text of that error's line too, it would report as many more.
     */
    public static function errorReported(): void
    {
        if (self::$depth > 0) {
            self::$reported = true;
            self::$restsUntil = microtime(true) + self::REST;
        }
    }

    public static function ask(string $text): string
    {
        if (self::$patterns === [] && self::$rules === []) {
            return $text;
        }

        $began = microtime(true);

        if (self::$depth > 1 || $began < self::$restsUntil) {
            return self::FAILED;
        }

        if (self::$depth++ === 0) {
            self::$reported = false;
        }

        $why = null;

        try {
            foreach ([...self::$patterns, ...self::$rules] as $name => $rule) {
                // A broken character reads as "?": a pattern with /u finds nothing in such a text and gives null for all of it.
                $said = self::run($rule, mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8'));

                if (self::$reported || (! is_string($said) && ! $said instanceof Stringable)) {
                    $why = self::$reported ? 'it reported an error itself' : 'it gave '.get_debug_type($said).', not a string'
                        .(preg_last_error() === PREG_NO_ERROR ? '' : ' ('.preg_last_error_msg().')');

                    break;
                }

                $text = (string) $said;
            }
        } catch (Throwable $e) {
            $why = get_debug_type($e).' at '.$e->getFile().':'.$e->getLine().' (its message may quote the text, so it is not repeated here)';
        } finally {
            self::$depth--;
        }

        if ($why === null) {
            return $text;
        }

        $now = microtime(true);

        if ($now - $began > self::SLOW) {
            self::$restsUntil = $now + self::REST;
        }

        if ($now - self::$toldAt > 3600) {
            self::$toldAt = $now;
            self::tell(is_string($name) ? $name : $rule, $why);
        }

        return self::FAILED;
    }

    /**
     * As any code of the app's runs: Laravel makes an exception of a warning. But not of one below an "@", and what the
     * app calls with one may well be logged; and while Laravel hands a deprecation on, PHP has its handler off. A rule
     * that could not read its list of names would go on without it there, and leave the text as it was.
     */
    private static function run(Closure $rule, string $text): mixed
    {
        $reporting = error_reporting();
        $alone = set_error_handler(static fn (int $level, string $message, string $file, int $line): bool => (error_reporting() & $level) === 0
            || throw new ErrorException($message, 0, $level, $file, $line), self::WARNINGS) === null;

        if (! $alone) {
            restore_error_handler();
        }

        if (($reporting & ~self::SILENCED) === 0) {
            error_reporting($reporting | self::WARNINGS);
        }

        try {
            return $rule($text);
        } finally {
            error_reporting($reporting);

            if ($alone) {
                restore_error_handler();
            }
        }
    }

    /** Nothing else says why FAILED stands in a line. */
    private static function tell(string|Closure $which, string $why): void
    {
        try {
            if ($which instanceof Closure) {
                $written = new ReflectionFunction($which);
                $which = 'Logs::scrubUsing() at '.($written->getFileName() === false ? $written->getName().'()' : $written->getFileName().':'.$written->getStartLine());
            }

            (self::$tell)?->__invoke("a scrub rule of this app failed ({$which}): {$why}. What it was asked about leaves as ".self::FAILED.'.');
        } catch (Throwable) {
            // Saying so breaks nothing either, where the log cannot be written.
        }
    }
}
