<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\I18n\PanelText;
use PHPUnit\Framework\TestCase;

/**
 * Texts of the panel: every Italian text marked for translation ($t('…'), $th('…'), PanelText::t('…'),
 * PanelText::html('…')) has its English in src/I18n/lang/en/*.php with the same placeholders, and no English text is left
 * without its Italian. Texts that reach t() through a variable (labels in constants) are listed in DYNAMIC.
 */
final class PanelTextTest extends TestCase
{
    /** Calls in templates ($t, $th) and in code (PanelText::t, PanelText::html), with a single-quoted text. */
    private const CALL = ['templates' => '/\$th?\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', 'src' => '/PanelText::(?:t|html)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/'];

    /** @return list<string> Italian texts given to t() through a variable */
    private static function dynamic(): array
    {
        return array_merge(
            array_values(\Aktora\Core\PanelTheme::THEMES),
            array_values(\Aktora\Core\PanelTheme::APPEARANCES),
        );
    }

    /** @return array<string, string> Italian text => first file that uses it */
    private static function used(): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (self::CALL as $dir => $call) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!str_ends_with((string)$file, '.php')) {
                    continue;
                }
                preg_match_all($call, (string)file_get_contents((string)$file), $m);
                foreach ($m[1] as $raw) {
                    $it = str_replace(['\\\\', "\\'"], ['\\', "'"], $raw);
                    $found[$it] ??= substr((string)$file, strlen($root) + 1);
                }
            }
        }
        return $found;
    }

    /** @return array<string, string> Italian text => script that uses it (T('…') in the panel's JavaScript) */
    private static function usedInScripts(): array
    {
        $found = [];
        foreach (['admin.js', 'form-builder.js'] as $script) {
            preg_match_all('/\b[TS]\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/' . $script), $m);
            foreach ($m[1] as $raw) {
                $found[str_replace(['\\\\', "\\'"], ['\\', "'"], $raw)] ??= $script;
            }
        }
        return $found;
    }

    public function testEveryScriptTextHasItsEnglishInTheScriptDictionary(): void
    {
        $js = (array)require dirname(__DIR__, 2) . '/src/I18n/lang/en/js.php';
        $missing = [];
        foreach (self::usedInScripts() as $it => $script) {
            if (!isset($js[$it])) {
                $missing[] = "$script: $it";
            }
        }
        $this->assertSame([], $missing, 'Texts of the JavaScript without English in src/I18n/lang/en/js.php');
        $this->assertSame([], array_values(array_diff(array_keys($js), array_keys(self::usedInScripts()))), 'src/I18n/lang/en/js.php: texts no script uses');
    }

    public function testNumbersAndConfirmationWords(): void
    {
        PanelText::inLanguage('en', function (): void {
            $this->assertSame('1,234.5', PanelText::number(1234.5, 1));
            $this->assertSame('1.5 MB', PanelText::bytes(1572864));
        });
        PanelText::inLanguage('it', function (): void {
            $this->assertSame('1.234,5', PanelText::number(1234.5, 1));
            $this->assertTrue(PanelText::typed(' elimina ', 'ELIMINA'));
            $this->assertFalse(PanelText::typed('', 'ELIMINA'));
        });
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/\{[a-z\/][a-z0-9_]*\}/i', $text, $m);
        $list = $m[0];
        sort($list);
        return $list;
    }

    public function testEveryTextHasItsEnglish(): void
    {
        $en = PanelText::dict('en');
        $missing = [];
        foreach (self::used() as $it => $file) {
            if (!isset($en[$it])) {
                $missing[] = "$file: $it";
            }
        }
        foreach (self::dynamic() as $it) {
            if (!isset($en[$it])) {
                $missing[] = "(dynamic): $it";
            }
        }
        $this->assertSame([], $missing, 'Texts of the panel without English (src/I18n/lang/en/*.php)');
    }

    public function testTranslationsKeepThePlaceholdersAndAreNotEmpty(): void
    {
        $wrong = [];
        foreach (PanelText::dict('en') as $it => $tr) {
            if (trim($tr) === '' || self::placeholders($it) !== self::placeholders($tr)) {
                $wrong[] = "$it => $tr";
            }
        }
        $this->assertSame([], $wrong);
    }

    public function testNoTranslationIsLeftOver(): void
    {
        $used = array_merge(array_keys(self::used()), array_keys(self::usedInScripts()), self::dynamic());
        $left = array_values(array_diff(array_keys(PanelText::dict('en')), $used));
        $this->assertSame([], $left, 'English texts whose Italian no longer appears in the code');
    }

    public function testFilesDoNotDisagree(): void
    {
        $seen = [];
        $clash = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/I18n/lang/en/*.php') ?: [] as $file) {
            foreach ((array)require $file as $it => $tr) {
                if (isset($seen[$it]) && $seen[$it] !== $tr) {
                    $clash[] = basename($file) . ": $it";
                }
                $seen[$it] = $tr;
            }
        }
        $this->assertSame([], $clash, 'The same Italian text translated differently in two files');
    }

    public function testOnlySingleQuotedLiteralsAreTranslated(): void
    {
        // A text built at run time ($t("… $x")) cannot be found by these checks: placeholders instead.
        $root = dirname(__DIR__, 2);
        $bad = [];
        foreach (['templates', 'src'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (str_ends_with((string)$file, '.php') && preg_match($dir === 'templates' ? '/\$th?\(\s*"/' : '/PanelText::(?:t|html)\(\s*"/', (string)file_get_contents((string)$file)) === 1) {
                    $bad[] = substr((string)$file, strlen($root) + 1);
                }
            }
        }
        $this->assertSame([], $bad);
    }

    public function testLanguageAndPlaceholders(): void
    {
        PanelText::inLanguage('en', function (): void {
            $this->assertSame('Pages', PanelText::t('Pagine'));
            $this->assertSame('Testo senza traduzione', PanelText::t('Testo senza traduzione'));
            $this->assertSame('&lt;b&gt; <i>x</i>', PanelText::html('<b> {x}', ['x' => '<i>x</i>']));
        });
        PanelText::inLanguage('it', function (): void {
            $this->assertSame('Pagine', PanelText::t('Pagine'));
            $this->assertSame('Ciao Ada', PanelText::t('Ciao {n}', ['n' => 'Ada']));
        });
    }
}
