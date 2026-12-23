<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Audit\AuditLog;
use Aktora\I18n\PanelText;
use PHPUnit\Framework\TestCase;

/**
 * Every action code written to the audit log by src/ has a readable label in AuditLog::label(): a code without one
 * would show up raw in the audit log and on the dashboard.
 */
final class AuditLabelTest extends TestCase
{
    /**
     * Calls that carry an action code, and the position of the code among their arguments: ->record() of the audit
     * log, ->audit() of the controllers, and the helpers that pass the code on.
     */
    private const CALLS = ['record' => 1, 'audit' => 1, 'auditVisitor' => 1, 'afterSave' => 2, 'act' => 2, 'deliver' => 4];

    private const COMPARE = [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL];

    /** @return array<string, string> code => first file:line that records it */
    private static function codes(): array
    {
        $root = dirname(__DIR__, 2);
        $codes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = (string)$file;
            if (!str_ends_with($path, '.php') && !str_ends_with($path, '.php.txt')) {
                continue;
            }
            $tokens = array_values(array_filter(
                token_get_all((string)file_get_contents($path)),
                static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));
            $n = count($tokens);
            for ($i = 1; $i < $n - 1; $i++) {
                $t = $tokens[$i];
                $prev = $tokens[$i - 1];
                if (
                    !is_array($t) || $t[0] !== T_STRING || !isset(self::CALLS[$t[1]]) || $tokens[$i + 1] !== '('
                    || !is_array($prev) || !in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
                ) {
                    continue;
                }
                // The tokens of the argument at the code's position.
                $want = self::CALLS[$t[1]];
                $depth = 0;
                $arg = 0;
                $found = [];
                for ($k = $i + 1; $k < $n; $k++) {
                    $s = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                    if (in_array($s, ['(', '[', '{'], true)) {
                        $depth++;
                        if ($depth === 1) {
                            continue;
                        }
                    } elseif (in_array($s, [')', ']', '}'], true)) {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                    } elseif ($depth === 1 && $s === ',') {
                        $arg++;
                        continue;
                    }
                    if ($arg === $want) {
                        $found[] = $k;
                    }
                }
                foreach ($found as $k) {
                    $tok = $tokens[$k];
                    if (!is_array($tok) || $tok[0] !== T_CONSTANT_ENCAPSED_STRING || $tok[1][0] !== "'") {
                        continue;
                    }
                    // Only the codes themselves: not a value compared in a condition, nor an array key.
                    $before = $tokens[$k - 1];
                    $after = $tokens[$k + 1] ?? null;
                    if (
                        $before === '[' || (is_array($before) && in_array($before[0], self::COMPARE, true))
                        || (is_array($after) && in_array($after[0], self::COMPARE, true))
                    ) {
                        continue;
                    }
                    $code = substr($tok[1], 1, -1);
                    if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)*$/', $code) === 1) {
                        $codes[$code] ??= substr($path, strlen($root) + 1) . ':' . $tok[2];
                    }
                }
            }
        }
        // The tools an AI assistant calls are logged as "mcp." + the tool's name.
        $tools = (new \ReflectionClass(\Aktora\Mcp\Tools::class))->getConstant('REQUIRED');
        foreach (array_keys(is_array($tools) ? $tools : []) as $tool) {
            $codes['mcp.' . $tool] ??= 'src/Mcp/Tools.php';
        }
        return $codes;
    }

    public function testEveryRecordedActionHasALabel(): void
    {
        $codes = self::codes();
        $this->assertGreaterThan(100, count($codes), 'The search for action codes in src/ found too few: the test itself is broken');
        $missing = [];
        foreach ($codes as $code => $where) {
            if (AuditLog::label($code) === $code) {
                $missing[] = "$where: $code";
            }
        }
        $this->assertSame([], $missing, 'Action codes of the audit log without a label in AuditLog::label()');
    }

    public function testUnknownCodesAreShownAsTheyAre(): void
    {
        $this->assertSame('myplugin.something', AuditLog::label('myplugin.something'));
        PanelText::inLanguage('it', function (): void {
            $this->assertSame('Pagina creata', AuditLog::label('page.create'));
        });
        PanelText::inLanguage('en', function (): void {
            $this->assertSame('Page created', AuditLog::label('page.create'));
        });
    }
}
