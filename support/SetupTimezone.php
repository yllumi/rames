<?php

declare(strict_types=1);

namespace support;

use Composer\IO\IOInterface;
use Symfony\Component\Console\Cursor;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Pemilihan timezone wizard setup: autocomplete karakter-per-karakter (stty) atau
 * pencarian kata kunci bernomor sebagai fallback.
 */
final class SetupTimezone
{
    // --- Timezone regions ---

    public const TIMEZONE_REGIONS = [
        'Asia'       => \DateTimeZone::ASIA,
        'Europe'     => \DateTimeZone::EUROPE,
        'America'    => \DateTimeZone::AMERICA,
        'Africa'     => \DateTimeZone::AFRICA,
        'Australia'  => \DateTimeZone::AUSTRALIA,
        'Pacific'    => \DateTimeZone::PACIFIC,
        'Atlantic'   => \DateTimeZone::ATLANTIC,
        'Indian'     => \DateTimeZone::INDIAN,
        'Antarctica' => \DateTimeZone::ANTARCTICA,
        'Arctic'     => \DateTimeZone::ARCTIC,
        'UTC'        => \DateTimeZone::UTC,
    ];

    // --- Locale => default timezone ---

    public const LOCALE_DEFAULT_TIMEZONES = [
        'zh_CN' => 'Asia/Shanghai',
        'zh_TW' => 'Asia/Taipei',
        'en'    => 'UTC',
        'ja'    => 'Asia/Tokyo',
        'ko'    => 'Asia/Seoul',
        'fr'    => 'Europe/Paris',
        'de'    => 'Europe/Berlin',
        'es'    => 'Europe/Madrid',
        'pt_BR' => 'America/Sao_Paulo',
        'ru'    => 'Europe/Moscow',
        'vi'    => 'Asia/Ho_Chi_Minh',
        'tr'    => 'Europe/Istanbul',
        'id'    => 'Asia/Jakarta',
        'th'    => 'Asia/Bangkok',
    ];

    /**
     * Timezone bawaan untuk sebuah locale (fallback UTC).
     */
    public static function defaultTimezoneFor(string $locale): string
    {
        return self::LOCALE_DEFAULT_TIMEZONES[$locale] ?? 'UTC';
    }

    public static function askTimezone(IOInterface $io, callable $msg, string $default): string
    {
        if (SetupMenu::supportsInteractive()) {
            return self::askTimezoneAutocomplete($msg, $default);
        }

        return self::askTimezoneSelect($io, $msg, $default);
    }

    /**
     * Option A: when stty is available, custom character-by-character autocomplete
     * (case-insensitive, substring match). Interaction: type to filter, hint on right;
     * ↑↓ change candidate, Tab accept, Enter confirm; empty input = use default.
     */
    private static function askTimezoneAutocomplete(callable $msg, string $default): string
    {
        $allTimezones = \DateTimeZone::listIdentifiers();
        $output = new ConsoleOutput();
        $cursor = new Cursor($output);

        $output->writeln('');
        $output->writeln('<fg=blue;options=bold>' . $msg('timezone_title', $default) . '</>');
        $output->writeln($msg('timezone_help'));
        $output->write('> ');

        SetupMenu::enterRawMode();

        // Auto-fill default timezone in the input area; user can edit it directly.
        $input = $default;
        $output->write($input);

        $ofs = 0;
        $matches = self::filterTimezones($allTimezones, $input);
        if (!empty($matches)) {
            $hint = $matches[$ofs % count($matches)];
            // Avoid duplicating hint when input already fully matches the only candidate.
            if (!(count($matches) === 1 && $hint === $input)) {
                $cursor->clearLineAfter();
                $cursor->savePosition();
                $output->write('  <fg=blue;options=bold>' . $hint . '</>');
                if (count($matches) > 1) {
                    $output->write('  <info>(' . count($matches) . ' matches, ↑↓)</info>');
                }
                $cursor->restorePosition();
            }
        }

        try {
            while (!feof(STDIN)) {
                $c = fread(STDIN, 1);

                if (false === $c || '' === $c) {
                    break;
                }

                // ── Backspace ──
                if ("\177" === $c || "\010" === $c) {
                    if ('' !== $input) {
                        $lastChar = mb_substr($input, -1);
                        $input = mb_substr($input, 0, -1);
                        $cursor->moveLeft(max(1, mb_strwidth($lastChar)));
                    }
                    $ofs = 0;

                    // ── Escape sequences (arrows) ──
                } elseif ("\033" === $c) {
                    $seq = fread(STDIN, 2);
                    if (isset($seq[1]) && !empty($matches)) {
                        if ('A' === $seq[1]) {
                            $ofs = ($ofs - 1 + count($matches)) % count($matches);
                        } elseif ('B' === $seq[1]) {
                            $ofs = ($ofs + 1) % count($matches);
                        }
                    }

                    // ── Tab: accept current match ──
                } elseif ("\t" === $c) {
                    if (isset($matches[$ofs])) {
                        self::replaceInput($output, $cursor, $input, $matches[$ofs]);
                        $input   = $matches[$ofs];
                        $matches = [];
                    }
                    $cursor->clearLineAfter();
                    continue;

                    // ── Enter: confirm ──
                } elseif ("\n" === $c || "\r" === $c) {
                    if (isset($matches[$ofs])) {
                        self::replaceInput($output, $cursor, $input, $matches[$ofs]);
                        $input = $matches[$ofs];
                    }
                    if ($input === '') {
                        $input = $default;
                    }
                    // Re-render user input with <comment> style
                    $cursor->moveToColumn(1);
                    $cursor->clearLine();
                    $output->write('> <info>' . $input . '</info>');
                    $output->writeln('');
                    break;

                    // ── Other control chars: ignore ──
                } elseif (ord($c) < 32) {
                    continue;

                    // ── Printable character ──
                } else {
                    if ("\x80" <= $c) {
                        $extra = ["\xC0" => 1, "\xD0" => 1, "\xE0" => 2, "\xF0" => 3];
                        $c .= fread(STDIN, $extra[$c & "\xF0"] ?? 0);
                    }
                    $output->write($c);
                    $input .= $c;
                    $ofs = 0;
                }

                // Update match list
                $matches = self::filterTimezones($allTimezones, $input);

                // Show autocomplete hint
                $cursor->clearLineAfter();
                if (!empty($matches)) {
                    $hint = $matches[$ofs % count($matches)];
                    $cursor->savePosition();
                    $output->write('  <fg=blue;options=bold>' . $hint . '</>');
                    if (count($matches) > 1) {
                        $output->write('  <info>(' . count($matches) . ' matches, ↑↓)</info>');
                    }
                    $cursor->restorePosition();
                }
            }
        } finally {
            SetupMenu::restoreTerminal();
        }

        $result = '' === $input ? $default : $input;

        if (!in_array($result, $allTimezones, true)) {
            $output->writeln('<comment>' . $msg('timezone_invalid', $default) . '</comment>');
            return $default;
        }

        return $result;
    }

    /**
     * Clear current input and replace with new text.
     */
    private static function replaceInput(ConsoleOutput $output, Cursor $cursor, string $oldInput, string $newInput): void
    {
        if ('' !== $oldInput) {
            $cursor->moveLeft(mb_strwidth($oldInput));
        }
        $cursor->clearLineAfter();
        $output->write($newInput);
    }

    /**
     * Case-insensitive substring match for timezones.
     */
    private static function filterTimezones(array $timezones, string $input): array
    {
        if ('' === $input) {
            return [];
        }
        $lower = mb_strtolower($input);
        return array_values(array_filter(
            $timezones,
            fn(string $tz) => str_contains(mb_strtolower($tz), $lower)
        ));
    }

    /**
     * Find an exact timezone match (case-insensitive).
     * Returns the correctly-cased system timezone name, or null if not found.
     */
    private static function findExactTimezone(array $allTimezones, string $input): ?string
    {
        $lower = mb_strtolower($input);
        foreach ($allTimezones as $tz) {
            if (mb_strtolower($tz) === $lower) {
                return $tz;
            }
        }
        return null;
    }

    /**
     * Search timezones by keyword (substring) and similarity.
     * Returns combined results: substring matches first, then similarity matches (>=50%).
     *
     * @param string[] $allTimezones All valid timezone identifiers
     * @param string   $keyword      User input to search for
     * @param int      $limit        Maximum number of results
     * @return string[] Matched timezone identifiers
     */
    private static function searchTimezones(array $allTimezones, string $keyword, int $limit = 15): array
    {
        // 1. Substring matches (higher priority)
        $substringMatches = self::filterTimezones($allTimezones, $keyword);
        if (count($substringMatches) >= $limit) {
            return array_slice($substringMatches, 0, $limit);
        }

        // 2. Similarity matches for remaining slots (normalized: strip _ and /)
        $substringSet = array_flip($substringMatches);
        $normalizedKeyword = str_replace(['_', '/'], ' ', mb_strtolower($keyword));
        $similarityMatches = [];

        foreach ($allTimezones as $tz) {
            if (isset($substringSet[$tz])) {
                continue;
            }
            $parts = explode('/', $tz);
            $city = str_replace('_', ' ', mb_strtolower(end($parts)));
            $normalizedTz = str_replace(['_', '/'], ' ', mb_strtolower($tz));

            similar_text($normalizedKeyword, $city, $cityPercent);
            similar_text($normalizedKeyword, $normalizedTz, $fullPercent);

            $bestPercent = max($cityPercent, $fullPercent);
            if ($bestPercent >= 50.0) {
                $similarityMatches[] = ['tz' => $tz, 'score' => $bestPercent];
            }
        }

        usort($similarityMatches, fn(array $a, array $b) => $b['score'] <=> $a['score']);

        $results = $substringMatches;
        foreach ($similarityMatches as $item) {
            $results[] = $item['tz'];
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    /**
     * Option B: when stty is not available (e.g. Windows), keyword search with numbered list.
     * Flow: enter timezone/keyword → exact match uses it directly; otherwise show
     * numbered results (substring + similarity) → pick by number or refine keyword.
     */
    private static function askTimezoneSelect(IOInterface $io, callable $msg, string $default): string
    {
        $allTimezones = \DateTimeZone::listIdentifiers();

        $io->write('');
        $io->write('<fg=blue;options=bold>' . $msg('timezone_title', $default) . '</>');
        $io->write($msg('timezone_input_prompt'));

        /** @var string[]|null Currently displayed search result list */
        $currentList = null;

        while (true) {
            $io->write('> ', false);
            $line = fgets(STDIN);
            if ($line === false) {
                return $default;
            }
            $answer = trim($line);

            // Empty input → use default
            if ($answer === '') {
                $io->write('> <info>' . $default . '</info>');
                return $default;
            }

            // If a numbered list is displayed and input is a pure number
            if ($currentList !== null && ctype_digit($answer)) {
                $idx = (int) $answer;
                if (isset($currentList[$idx])) {
                    $io->write('> <info>' . $currentList[$idx] . '</info>');
                    return $currentList[$idx];
                }
                $io->write('<comment>' . $msg('timezone_invalid_index') . '</comment>');
                continue;
            }

            // Exact case-insensitive match → return the correctly-cased system value
            $exact = self::findExactTimezone($allTimezones, $answer);
            if ($exact !== null) {
                $io->write('> <info>' . $exact . '</info>');
                return $exact;
            }

            // Keyword + similarity search
            $results = self::searchTimezones($allTimezones, $answer);

            if (empty($results)) {
                $io->write('<comment>' . $msg('timezone_no_match') . '</comment>');
                $currentList = null;
                continue;
            }

            // Single result → use it directly
            if (count($results) === 1) {
                $io->write('> <info>' . $results[0] . '</info>');
                return $results[0];
            }

            // Display numbered list
            $currentList = $results;
            $padWidth = strlen((string) (count($results) - 1));
            foreach ($results as $i => $tz) {
                $io->write('  [' . str_pad((string) $i, $padWidth) . '] ' . $tz);
            }
            $io->write($msg('timezone_pick_prompt'));
        }
    }
}
