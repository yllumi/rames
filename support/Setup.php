<?php

declare(strict_types=1);

namespace support;

use Composer\IO\IOInterface;
use Composer\Script\Event;

/**
 * Wizard `composer setup-webman`: orkestrasi pemilihan locale, timezone, dan komponen opsional,
 * lalu menulis ulang config serta menjalankan `composer require`/`remove`.
 *
 * Interaksi terminal ada di `SetupMenu`, data locale di `SetupLocale`, data & pencarian timezone
 * di `SetupTimezone`, tanya-jawab komponen di `SetupComponents`, dan seluruh teks di `SetupMessages`.
 * Kelas ini hanya berisi alur agar urutan tanya-jawab tetap mudah dibaca.
 */
class Setup
{
    // ═══════════════════════════════════════════════════════════════
    // Entry
    // ═══════════════════════════════════════════════════════════════

    public static function run(Event $event): void
    {
        $io = $event->getIO();

        // Non-interactive mode: use English for skip message
        if (!$io->isInteractive()) {
            $io->write('<comment>' . SetupMessages::MESSAGES['en']['skip'] . '</comment>');
            return;
        }

        try {
            self::doRun($event, $io);
        } catch (\Throwable $e) {
            $io->writeError('');
            $io->writeError('<error>Setup wizard error: ' . $e->getMessage() . '</error>');
            $io->writeError('<comment>Run "composer setup-webman" to retry.</comment>');
        }
    }

    private static function doRun(Event $event, IOInterface $io): void
    {
        $io->write('');

        // Register Ctrl+C handler
        SetupMenu::registerInterruptHandler();

        // Banner title (must be before locale selection)
        SetupMenu::renderTitle();

        // 1. Locale selection
        $locale = SetupLocale::askLocale($io);
        SetupMenu::setLocale($locale);
        $defaultTimezone = SetupTimezone::defaultTimezoneFor($locale);
        $msg = SetupMessages::messageFactory($locale);

        // Write locale config (update when not default)
        if ($locale !== 'zh_CN') {
            SetupComponents::updateConfig($event, 'config/translation.php', "'locale'", $locale);
        }

        $io->write('');
        $io->write('');

        // 2. Timezone selection (default by locale)
        $timezone = SetupTimezone::askTimezone($io, $msg, $defaultTimezone);
        if ($timezone !== 'Asia/Shanghai') {
            SetupComponents::updateConfig($event, 'config/app.php', "'default_timezone'", $timezone);
        }

        // 3. Optional components
        $packages = SetupComponents::askComponents($io, $msg);

        // 4. Remove unselected components
        $removePackages = SetupComponents::askRemoveComponents($event, $packages, $io, $msg);

        // 5. Summary
        $io->write('');
        $io->write('─────────────────────────────────────');
        $io->write('<info>' . $msg('summary_locale', SetupLocale::label($locale)) . '</info>');
        $io->write('<info>' . $msg('summary_timezone', $timezone) . '</info>');

        // Remove unselected packages first to avoid dependency conflicts
        if ($removePackages !== []) {
            $io->write('');
            $io->write('<info>' . $msg('removing') . '</info>');

            $secondaryPackages = [
                SetupComponents::PACKAGE_ILLUMINATE_EVENTS,
                SetupComponents::PACKAGE_ILLUMINATE_PAGINATION,
                SetupComponents::PACKAGE_SYMFONY_VAR_DUMPER,
            ];
            $displayRemovePackages = array_diff($removePackages, $secondaryPackages);
            foreach ($displayRemovePackages as $pkg) {
                $io->write('  - ' . $pkg);
            }
            $io->write('');
            SetupComponents::runComposerRemove($removePackages, $io, $msg);
        }

        // Then install selected packages
        if ($packages !== []) {
            $io->write('');
            $io->write('<info>' . $msg('installing') . '</info> ' . implode(', ', $packages));
            $io->write('');
            SetupComponents::runComposerRequire($packages, $io, $msg);
        } elseif ($removePackages === []) {
            $io->write('<info>' . $msg('no_components') . '</info>');
        }
    }
}
