<?php

declare(strict_types=1);

namespace support;

use Composer\Console\Application as ComposerApplication;
use Composer\IO\IOInterface;
use Composer\Script\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * Pemilihan komponen opsional wizard setup: tanya-jawab paket, tulis ulang config,
 * lalu jalankan `composer require`/`remove` in-process.
 */
final class SetupComponents
{
    // --- Optional component package names ---

    public const PACKAGE_CONSOLE           = 'webman/console';
    public const PACKAGE_DATABASE          = 'webman/database';
    public const PACKAGE_THINK_ORM         = 'webman/think-orm';
    public const PACKAGE_REDIS             = 'webman/redis';
    public const PACKAGE_ILLUMINATE_EVENTS = 'illuminate/events';
    public const PACKAGE_ILLUMINATE_PAGINATION = 'illuminate/pagination';
    public const PACKAGE_SYMFONY_VAR_DUMPER     = 'symfony/var-dumper';
    public const PACKAGE_VALIDATION             = 'webman/validation';
    public const PACKAGE_BLADE                  = 'webman/blade';
    public const PACKAGE_TWIG                   = 'twig/twig';
    public const PACKAGE_THINK_TEMPLATE         = 'topthink/think-template';

    public static function askComponents(IOInterface $io, callable $msg): array
    {
        $packages = [];
        $addPackage = static function (string $package) use (&$packages, $io, $msg): void {
            if (in_array($package, $packages, true)) {
                return;
            }
            $packages[] = $package;
            $io->write($msg('adding_package', '<info>' . $package . '</info>'));
        };

        // Console (default: yes)
        if (SetupMenu::confirmMenu($io, $msg('console_question'), true)) {
            $addPackage(self::PACKAGE_CONSOLE);
        }

        // Database
        $dbItems = [
            ['tag' => '0', 'label' => $msg('db_none')],
            ['tag' => '1', 'label' => 'webman/database'],
            ['tag' => '2', 'label' => 'webman/think-orm'],
            ['tag' => '3', 'label' => 'webman/database && webman/think-orm'],
        ];
        $dbChoice = SetupMenu::selectMenu($io, $msg('db_question'), $dbItems, 0);
        if ($dbChoice === 1) {
            $addPackage(self::PACKAGE_DATABASE);
        } elseif ($dbChoice === 2) {
            $addPackage(self::PACKAGE_THINK_ORM);
        } elseif ($dbChoice === 3) {
            $addPackage(self::PACKAGE_DATABASE);
            $addPackage(self::PACKAGE_THINK_ORM);
        }

        // If webman/database is selected, add required dependencies automatically
        if (in_array(self::PACKAGE_DATABASE, $packages, true)) {
            $addPackage(self::PACKAGE_ILLUMINATE_PAGINATION);
            $addPackage(self::PACKAGE_ILLUMINATE_EVENTS);
            $addPackage(self::PACKAGE_SYMFONY_VAR_DUMPER);
        }

        // Redis (default: no)
        if (SetupMenu::confirmMenu($io, $msg('redis_question'), false)) {
            $addPackage(self::PACKAGE_REDIS);
            $addPackage(self::PACKAGE_ILLUMINATE_EVENTS);
        }

        // Validation (default: no)
        if (SetupMenu::confirmMenu($io, $msg('validation_question'), false)) {
            $addPackage(self::PACKAGE_VALIDATION);
        }

        // Template engine
        $tplItems = [
            ['tag' => '0', 'label' => $msg('template_none')],
            ['tag' => '1', 'label' => 'webman/blade'],
            ['tag' => '2', 'label' => 'twig/twig'],
            ['tag' => '3', 'label' => 'topthink/think-template'],
        ];
        $tplChoice = SetupMenu::selectMenu($io, $msg('template_question'), $tplItems, 0);
        if ($tplChoice === 1) {
            $addPackage(self::PACKAGE_BLADE);
        } elseif ($tplChoice === 2) {
            $addPackage(self::PACKAGE_TWIG);
        } elseif ($tplChoice === 3) {
            $addPackage(self::PACKAGE_THINK_TEMPLATE);
        }

        return $packages;
    }

    /**
     * Update a config value like 'key' => 'old_value' in the given file.
     */
    public static function updateConfig(Event $event, string $relativePath, string $key, string $newValue): void
    {
        $root = dirname($event->getComposer()->getConfig()->get('vendor-dir'));
        $file = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!is_readable($file)) {
            return;
        }
        $content = file_get_contents($file);
        if ($content === false) {
            return;
        }
        $pattern = '/' . preg_quote($key, '/') . "\s*=>\s*'[^']*'/";
        $replacement = $key . " => '" . $newValue . "'";
        $newContent = preg_replace($pattern, $replacement, $content);
        if ($newContent !== null && $newContent !== $content) {
            file_put_contents($file, $newContent);
        }
    }

    public static function runComposerRequire(array $packages, IOInterface $io, callable $msg): void
    {
        $io->write('<comment>' . $msg('running') . '</comment> composer require ' . implode(' ', $packages));
        $io->write('');

        $code = self::runComposerCommand('require', $packages);

        if ($code !== 0) {
            $io->writeError('<error>' . $msg('error_install', implode(' ', $packages)) . '</error>');
        } else {
            $io->write('<info>' . $msg('done') . '</info>');
        }
    }

    public static function askRemoveComponents(Event $event, array $selectedPackages, IOInterface $io, callable $msg): array
    {
        $requires = $event->getComposer()->getPackage()->getRequires();
        $allOptionalPackages = [
            self::PACKAGE_CONSOLE,
            self::PACKAGE_DATABASE,
            self::PACKAGE_THINK_ORM,
            self::PACKAGE_REDIS,
            self::PACKAGE_ILLUMINATE_EVENTS,
            self::PACKAGE_ILLUMINATE_PAGINATION,
            self::PACKAGE_SYMFONY_VAR_DUMPER,
            self::PACKAGE_VALIDATION,
            self::PACKAGE_BLADE,
            self::PACKAGE_TWIG,
            self::PACKAGE_THINK_TEMPLATE,
        ];

        $secondaryPackages = [
            self::PACKAGE_ILLUMINATE_EVENTS,
            self::PACKAGE_ILLUMINATE_PAGINATION,
            self::PACKAGE_SYMFONY_VAR_DUMPER,
        ];

        $installedOptionalPackages = [];
        foreach ($allOptionalPackages as $pkg) {
            if (isset($requires[$pkg])) {
                $installedOptionalPackages[] = $pkg;
            }
        }

        $allPackagesToRemove = array_diff($installedOptionalPackages, $selectedPackages);

        if (count($allPackagesToRemove) === 0) {
            return [];
        }

        $displayPackagesToRemove = array_diff($allPackagesToRemove, $secondaryPackages);

        if (count($displayPackagesToRemove) === 0) {
            return $allPackagesToRemove;
        }

        $pkgListStr = "";
        foreach ($displayPackagesToRemove as $pkg) {
            $pkgListStr .= "\n  - {$pkg}";
        }
        $pkgListStr .= "\n";

        $title = '<comment>' . $msg('remove_package_question', '') . '</comment>' . $pkgListStr;
        if (SetupMenu::confirmMenu($io, $title, false)) {
            return $allPackagesToRemove;
        }

        return [];
    }

    public static function runComposerRemove(array $packages, IOInterface $io, callable $msg): void
    {
        $io->write('<comment>' . $msg('running') . '</comment> composer remove ' . implode(' ', $packages));
        $io->write('');

        $code = self::runComposerCommand('remove', $packages);

        if ($code !== 0) {
            $io->writeError('<error>' . $msg('error_remove', implode(' ', $packages)) . '</error>');
        } else {
            $io->write('<info>' . $msg('done_remove') . '</info>');
        }
    }

    /**
     * Run a Composer command (require/remove) in-process via Composer's Application API.
     * No shell execution functions needed — works even when passthru/exec/shell_exec are disabled.
     */
    private static function runComposerCommand(string $command, array $packages): int
    {
        try {
            // Already inside a user-initiated Composer session — suppress duplicate root/superuser warnings
            $_SERVER['COMPOSER_ALLOW_SUPERUSER'] = '1';
            if (function_exists('putenv')) {
                putenv('COMPOSER_ALLOW_SUPERUSER=1');
            }

            $application = new ComposerApplication();
            $application->setAutoExit(false);

            return $application->run(
                new ArrayInput([
                    'command'  => $command,
                    'packages' => $packages,
                    '--no-interaction' => true,
                    '--update-with-all-dependencies' => true,
                ]),
                new ConsoleOutput()
            );
        } catch (\Throwable) {
            return 1;
        }
    }
}
