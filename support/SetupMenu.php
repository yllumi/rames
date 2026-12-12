<?php

declare(strict_types=1);

namespace support;

use Composer\IO\IOInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Terminal;

/**
 * Banner, navigasi menu interaktif (panah/Tab/teks), dan penanganan Ctrl+C wizard setup.
 *
 * Menyimpan mode terminal (stty) proses CLI agar bisa dipulihkan saat wizard diinterupsi;
 * bukan cache lintas-request — kelas ini hanya dipakai skrip composer.
 */
final class SetupMenu
{
    private const SETUP_TITLE = 'Webman Setup';

    // --- Signal handling state ---

    /** @var string|null Saved stty mode for terminal restoration on interrupt */
    private static ?string $sttyMode = null;

    /** @var string Current locale for interrupt message */
    private static string $locale = 'en';

    /**
     * Simpan locale aktif (dipakai label menu & pesan interupsi).
     */
    public static function setLocale(string $locale): void
    {
        self::$locale = $locale;
    }

    /**
     * Locale aktif wizard.
     */
    public static function locale(): string
    {
        return self::$locale;
    }

    /**
     * Masuk raw mode: simpan mode stty sebelumnya lalu matikan kanonik/echo.
     */
    public static function enterRawMode(): void
    {
        self::$sttyMode = shell_exec('stty -g');
        shell_exec('stty -icanon -echo');
    }

    /**
     * Pulihkan terminal ke mode stty tersimpan (aman dipanggil berkali-kali).
     */
    public static function restoreTerminal(): void
    {
        if (self::$sttyMode !== null) {
            shell_exec('stty ' . self::$sttyMode);
            self::$sttyMode = null;
        }
    }

    public static function renderTitle(): void
    {
        $output = new ConsoleOutput();
        $terminalWidth = (new Terminal())->getWidth();
        if ($terminalWidth <= 0) {
            $terminalWidth = 80;
        }

        $text = ' ' . self::SETUP_TITLE . ' ';
        $minBoxWidth = 44;
        $maxBoxWidth = min($terminalWidth, 96);
        $boxWidth = min($maxBoxWidth, max($minBoxWidth, mb_strwidth($text) + 10));

        $innerWidth = $boxWidth - 2;
        $textWidth = mb_strwidth($text);
        $pad = max(0, $innerWidth - $textWidth);
        $left = intdiv($pad, 2);
        $right = $pad - $left;
        $line2 = '│' . str_repeat(' ', $left) . $text . str_repeat(' ', $right) . '│';
        $line1 = '┌' . str_repeat('─', $innerWidth) . '┐';
        $line3 = '└' . str_repeat('─', $innerWidth) . '┘';

        $output->writeln('');
        $output->writeln('<fg=blue;options=bold>' . $line1 . '</>');
        $output->writeln('<fg=blue;options=bold>' . $line2 . '</>');
        $output->writeln('<fg=blue;options=bold>' . $line3 . '</>');
        $output->writeln('');
    }

    /**
     * Register Ctrl+C (SIGINT) handler to show a friendly message on interrupt.
     * Gracefully skipped when the required extensions are unavailable.
     */
    public static function registerInterruptHandler(): void
    {
        // Unix/Linux/Mac: pcntl extension with async signals for immediate delivery
        /*if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(\SIGINT, [self::class, 'handleInterrupt']);
            return;
        }*/

        // Windows: sapi ctrl handler (PHP >= 7.4)
        if (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(static function (int $event) {
                if ($event === \PHP_WINDOWS_EVENT_CTRL_C) {
                    self::handleInterrupt();
                }
            });
        }
    }

    /**
     * Handle Ctrl+C: restore terminal, show tip, then exit.
     */
    private static function handleInterrupt(): void
    {
        // Restore terminal if in raw mode
        if (self::$sttyMode !== null && function_exists('shell_exec')) {
            @shell_exec('stty ' . self::$sttyMode);
            self::$sttyMode = null;
        }

        $output = new ConsoleOutput();
        $output->writeln('');
        $output->writeln('<comment>' . (SetupMessages::interrupted(self::locale())) . '</comment>');
        exit(1);
    }

    /**
     * Check if terminal supports interactive features (arrow keys, ANSI colors).
     */
    public static function supportsInteractive(): bool
    {
        return function_exists('shell_exec') && Terminal::hasSttyAvailable();
    }

    /**
     * Display a selection menu with arrow key navigation (if supported) or text input fallback.
     *
     * @param IOInterface $io   Composer IO
     * @param string      $title Menu title
     * @param array       $items Indexed array of ['tag' => string, 'label' => string]
     * @param int         $default Default selected index (0-based)
     * @return int Selected index
     */
    public static function selectMenu(IOInterface $io, string $title, array $items, int $default = 0): int
    {
        // Append localized "default" hint to avoid ambiguity
        // (Template should contain a single %s placeholder for the default tag.)
        $defaultHintTemplate = null;
        if (isset(SetupMessages::MESSAGES[self::locale()]['default_choice'])) {
            $defaultHintTemplate = SetupMessages::MESSAGES[self::locale()]['default_choice'];
        }

        $defaultTag = $items[$default]['tag'] ?? '';
        if ($defaultHintTemplate && $defaultTag !== '') {
            $title .= sprintf($defaultHintTemplate, $defaultTag);
        } elseif ($defaultTag !== '') {
            // Fallback for early menus (e.g. locale selection) before locale is chosen.
            $title .= sprintf(' (default %s)', $defaultTag);
        }

        if (self::supportsInteractive()) {
            return self::arrowKeySelect($title, $items, $default);
        }

        return self::fallbackSelect($io, $title, $items, $default);
    }

    /**
     * Display a yes/no confirmation as a selection menu.
     *
     * @param IOInterface $io    Composer IO
     * @param string      $title Menu title
     * @param bool        $default Default value (true = yes)
     * @return bool User's choice
     */
    public static function confirmMenu(IOInterface $io, string $title, bool $default = true): bool
    {
        $locale = self::locale();
        $yes = SetupMessages::MESSAGES[$locale]['yes'] ?? SetupMessages::MESSAGES['en']['yes'] ?? 'yes';
        $no = SetupMessages::MESSAGES[$locale]['no'] ?? SetupMessages::MESSAGES['en']['no'] ?? 'no';
        $items = $default
            ? [['tag' => 'Y', 'label' => $yes], ['tag' => 'n', 'label' => $no]]
            : [['tag' => 'y', 'label' => $yes], ['tag' => 'N', 'label' => $no]];
        $defaultIndex = $default ? 0 : 1;

        return self::selectMenu($io, $title, $items, $defaultIndex) === 0;
    }

    /**
     * Interactive select with arrow key navigation, manual input and ANSI reverse-video highlighting.
     * Input area and option list highlighting are bidirectionally linked.
     * Requires stty (Unix-like terminals).
     */
    private static function arrowKeySelect(string $title, array $items, int $default): int
    {
        $output = new ConsoleOutput();
        $count = count($items);
        $selected = $default;

        $maxTagWidth = max(array_map(fn(array $item) => mb_strlen($item['tag']), $items));
        $defaultTag = $items[$default]['tag'];
        $input = $defaultTag;

        // Print title and initial options
        $output->writeln('');
        $output->writeln('<fg=blue;options=bold>' . $title . '</>');
        self::drawMenuItems($output, $items, $selected, $maxTagWidth);
        $output->write('> ' . $input);

        // Enter raw mode
        self::enterRawMode();

        try {
            while (!feof(STDIN)) {
                $c = fread(STDIN, 1);

                if (false === $c || '' === $c) {
                    break;
                }

                // ── Backspace ──
                if ("\177" === $c || "\010" === $c) {
                    if ('' !== $input) {
                        $input = mb_substr($input, 0, -1);
                    }
                    $selected = self::findItemByTag($items, $input);
                    $output->write("\033[{$count}A");
                    self::drawMenuItems($output, $items, $selected, $maxTagWidth);
                    $output->write("\033[2K\r> " . $input);
                    continue;
                }

                // ── Escape sequences (arrow keys) ──
                if ("\033" === $c) {
                    $seq = fread(STDIN, 2);
                    if (isset($seq[1])) {
                        $changed = false;
                        if ('A' === $seq[1]) { // Up
                            $selected = ($selected <= 0 ? $count : $selected) - 1;
                            $changed = true;
                        } elseif ('B' === $seq[1]) { // Down
                            $selected = ($selected + 1) % $count;
                            $changed = true;
                        }
                        if ($changed) {
                            // Sync input with selected item's tag
                            $input = $items[$selected]['tag'];
                            $output->write("\033[{$count}A");
                            self::drawMenuItems($output, $items, $selected, $maxTagWidth);
                            $output->write("\033[2K\r> " . $input);
                        }
                    }
                    continue;
                }

                // ── Enter: confirm selection ──
                if ("\n" === $c || "\r" === $c) {
                    if ($selected < 0) {
                        $selected = $default;
                    }
                    $output->write("\033[2K\r> <info>" . $items[$selected]['tag'] . ' ' . $items[$selected]['label'] . '</info>');
                    $output->writeln('');
                    break;
                }

                // ── Ignore other control characters ──
                if (ord($c) < 32) {
                    continue;
                }

                // ── Printable character (with UTF-8 multi-byte support) ──
                if ("\x80" <= $c) {
                    $extra = ["\xC0" => 1, "\xD0" => 1, "\xE0" => 2, "\xF0" => 3];
                    $c .= fread(STDIN, $extra[$c & "\xF0"] ?? 0);
                }
                $input .= $c;
                $selected = self::findItemByTag($items, $input);
                $output->write("\033[{$count}A");
                self::drawMenuItems($output, $items, $selected, $maxTagWidth);
                $output->write("\033[2K\r> " . $input);
            }
        } finally {
            self::restoreTerminal();
        }

        return $selected < 0 ? $default : $selected;
    }

    /**
     * Fallback select for terminals without stty support. Uses plain text input.
     */
    private static function fallbackSelect(IOInterface $io, string $title, array $items, int $default): int
    {
        $maxTagWidth = max(array_map(fn(array $item) => mb_strlen($item['tag']), $items));
        $defaultTag = $items[$default]['tag'];

        $io->write('');
        $io->write('<fg=blue;options=bold>' . $title . '</>');
        foreach ($items as $item) {
            $tag = str_pad($item['tag'], $maxTagWidth);
            $io->write("  [$tag] " . $item['label']);
        }

        while (true) {
            $io->write('> ', false);
            $line = fgets(STDIN);
            if ($line === false) {
                return $default;
            }
            $answer = trim($line);

            if ($answer === '') {
                $io->write('> <info>' . $items[$default]['tag'] . ' ' . $items[$default]['label'] . '</info>');
                return $default;
            }

            // Match by tag (case-insensitive)
            foreach ($items as $i => $item) {
                if (strcasecmp($item['tag'], $answer) === 0) {
                    $io->write('> <info>' . $items[$i]['tag'] . ' ' . $items[$i]['label'] . '</info>');
                    return $i;
                }
            }
        }
    }

    /**
     * Render menu items with optional ANSI reverse-video highlighting for the selected item.
     * When $selected is -1, no item is highlighted.
     */
    private static function drawMenuItems(ConsoleOutput $output, array $items, int $selected, int $maxTagWidth): void
    {
        foreach ($items as $i => $item) {
            $tag = str_pad($item['tag'], $maxTagWidth);
            $line = "  [$tag] " . $item['label'];
            if ($i === $selected) {
                $output->writeln("\033[2K\r\033[7m" . $line . "\033[0m");
            } else {
                $output->writeln("\033[2K\r" . $line);
            }
        }
    }

    /**
     * Find item index by tag (case-insensitive exact match).
     * Returns -1 if no match found or input is empty.
     */
    private static function findItemByTag(array $items, string $input): int
    {
        if ($input === '') {
            return -1;
        }
        foreach ($items as $i => $item) {
            if (strcasecmp($item['tag'], $input) === 0) {
                return $i;
            }
        }
        return -1;
    }
}
