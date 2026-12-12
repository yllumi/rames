<?php

declare(strict_types=1);

namespace support;

use Composer\IO\IOInterface;

/**
 * Pemilihan locale wizard setup beserta daftar label locale yang didukung.
 */
final class SetupLocale
{
    // --- Locale options (localized display names) ---

    public const LOCALE_LABELS = [
        'zh_CN' => '简体中文',
        'zh_TW' => '繁體中文',
        'en'    => 'English',
        'ja'    => '日本語',
        'ko'    => '한국어',
        'fr'    => 'Français',
        'de'    => 'Deutsch',
        'es'    => 'Español',
        'pt_BR' => 'Português (Brasil)',
        'ru'    => 'Русский',
        'vi'    => 'Tiếng Việt',
        'tr'    => 'Türkçe',
        'id'    => 'Bahasa Indonesia',
        'th'    => 'ไทย',
    ];

    /**
     * Nama tampilan locale (mis. `Bahasa Indonesia`).
     */
    public static function label(string $code): string
    {
        return self::LOCALE_LABELS[$code];
    }

    public static function askLocale(IOInterface $io): string
    {
        $locales = array_keys(self::LOCALE_LABELS);
        $items = [];
        foreach ($locales as $i => $code) {
            $items[] = ['tag' => (string) $i, 'label' => self::LOCALE_LABELS[$code] . " ($code)"];
        }

        $selected = SetupMenu::selectMenu(
            $io,
            '语言 / Language / 言語 / 언어',
            $items,
            0
        );

        return $locales[$selected];
    }
}
