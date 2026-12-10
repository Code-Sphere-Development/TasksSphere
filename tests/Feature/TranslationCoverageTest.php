<?php

use Illuminate\Support\Arr;
use Symfony\Component\Finder\Finder;

/*
 * Haelt die Uebersetzungskonvention ein (wie in AccountSphere): englische
 * Texte sind die Keys, lang/de.json enthaelt die deutschen Texte. Jeder
 * literale Key in app/ und resources/views braucht eine deutsche
 * Uebersetzung, und de.json sammelt keine Keys, die niemand mehr nutzt.
 */

/**
 * Keys, die Framework und Pakete zur Laufzeit nachschlagen und die deshalb
 * nie als Literal im eigenen Code stehen.
 *
 * @return list<string>
 */
function runtimeTranslationKeys(): array
{
    return [
        // code-sphere/oauth, CodeSphereAuthController
        'Invalid OAuth state.',
        'Authentication failed.',
        'Authentication failed. Please try again.',
        'Could not fetch user profile.',
        'Your account type is not allowed for this application.',
        // Standard-Fehlerseiten (Illuminate/Foundation/Exceptions/views)
        'Unauthorized',
        'Payment Required',
        'Forbidden',
        'Not Found',
        'Page Expired',
        'Too Many Requests',
        'Server Error',
        'Service Unavailable',
    ];
}

/**
 * Sammelt jeden literalen JSON-Key, der an __(), @lang(), trans_choice()
 * oder Lang::get() in app/ und resources/views uebergeben wird.
 *
 * @return array<string, list<string>> Key => Dateien, die ihn nutzen
 */
function literalTranslationKeys(): array
{
    $pattern = '/(?:\b__|@lang|\btrans_choice|Lang::get)\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/s';

    $files = Finder::create()
        ->files()
        ->name('*.php')
        ->in([base_path('app'), resource_path('views')]);

    $keys = [];

    foreach ($files as $file) {
        preg_match_all($pattern, $file->getContents(), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $key = isset($match[2]) && $match[2] !== ''
                ? stripcslashes($match[2])
                : str_replace(["\\'", '\\\\'], ["'", '\\'], $match[1]);

            // Punkt-Keys wie 'auth.failed' liegen in lang/*/auth.php.
            if (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $key)) {
                continue;
            }

            $keys[$key][] = $file->getRelativePathname();
        }
    }

    return $keys;
}

/**
 * @return array<string, string>
 */
function germanTranslations(): array
{
    return json_decode(file_get_contents(lang_path('de.json')), true, flags: JSON_THROW_ON_ERROR);
}

test('every translation key used in code has a German translation', function () {
    $german = germanTranslations();
    $keys = array_merge(literalTranslationKeys(), array_fill_keys(runtimeTranslationKeys(), ['runtime']));

    expect($keys)->not->toBeEmpty();

    $missing = collect($keys)
        ->filter(fn ($files, $key) => ! isset($german[$key]) || trim($german[$key]) === '')
        ->map(fn ($files, $key) => $key.'  ('.implode(', ', array_unique($files)).')')
        ->values()
        ->all();

    expect($missing)->toBe([], "Missing or empty German translations in lang/de.json:\n".implode("\n", $missing));
});

test('lang/de.json contains no unused keys', function () {
    $used = array_merge(array_keys(literalTranslationKeys()), runtimeTranslationKeys());

    $unused = array_values(array_diff(array_keys(germanTranslations()), $used));

    expect($unused)->toBe([], "Unused keys in lang/de.json:\n".implode("\n", $unused));
});

test('translation keys are English', function () {
    // Deutsche Keys waren die alte Konvention; Umlaute verraten sie.
    $german = array_values(array_filter(
        array_keys(literalTranslationKeys()),
        fn (string $key) => preg_match('/[äöüÄÖÜß]/u', $key),
    ));

    expect($german)->toBe([]);
});

test('German translations keep the placeholders of their key', function () {
    $mismatches = [];

    foreach (germanTranslations() as $key => $value) {
        preg_match_all('/:([a-zA-Z_]+)/', $key, $keyPlaceholders);
        preg_match_all('/:([a-zA-Z_]+)/', $value, $valuePlaceholders);

        $expected = array_unique($keyPlaceholders[1]);
        $actual = array_unique($valuePlaceholders[1]);
        sort($expected);
        sort($actual);

        if ($expected !== $actual) {
            $mismatches[] = $key;
        }
    }

    expect($mismatches)->toBe([]);
});

test('German PHP language files define the same keys as the English ones', function (string $file) {
    // Attributnamen sind app-spezifisch und nur auf Deutsch noetig.
    $keys = fn (string $locale) => array_values(array_filter(
        array_keys(Arr::dot(require lang_path("{$locale}/{$file}.php"))),
        fn (string $key) => ! str_starts_with($key, 'attributes'),
    ));

    $english = $keys('en');
    $german = $keys('de');

    expect(array_values(array_diff($english, $german)))->toBe([])
        ->and(array_values(array_diff($german, $english)))->toBe([]);
})->with(['auth', 'pagination', 'passwords', 'validation']);
