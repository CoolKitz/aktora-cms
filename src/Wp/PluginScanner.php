<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\I18n\PanelText;

/**
 * Token-level analysis + rewriting of plugin source. Default deny:
 *  - direct calls to internal functions not allowed by Policy are rewritten to aktora_blocked() (HARD ones also block activation);
 *  - calls Policy routes to safer code are rewritten to the aktora_* implementation;
 *  - every call whose target is computed at runtime ($f(), (expr)(), 'name'(), $a[k](), new $c, $c::m()) goes through
 *    aktora_callable()/aktora_class(), which apply the same policy to the resolved target;
 *  - constructs that cannot be neutralised by rewriting (eval, backticks, forbidden internal classes, Aktora internals,
 *    closure rebinding, opaque call chains) are reported as blocking and the file is never executed.
 * The same analysis runs when a plugin is scanned and every time a file is prepared for execution.
 */
final class PluginScanner
{
    private const NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    private const SKIP_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    /** Tokens after which "(" starts a grouping, not a call on a computed value. */
    private const CONTROL = [
        T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_CATCH, T_DECLARE, T_FUNCTION, T_FN, T_USE, T_ARRAY, T_LIST,
        T_ISSET, T_EMPTY, T_UNSET, T_EXIT, T_EVAL, T_MATCH, T_PRINT, T_ECHO, T_RETURN, T_NEW, T_CLONE, T_YIELD, T_STATIC,
        T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_INSTANCEOF, T_CASE, T_THROW, T_AND_EQUAL,
    ];
    private const WARN_PATTERNS = [
        '/\$\$[a-zA-Z_]/' => ['variable-variables', 'Variabili variabili ($$x): comportamento non analizzabile staticamente.'],
        '/\bbase64_decode\s*\(/i' => ['base64', 'Uso di base64_decode: spesso usato per offuscare codice.'],
        '/\b(gzinflate|gzuncompress|str_rot13|gzdecode)\s*\(/i' => ['obfuscation', 'Funzioni tipiche di codice offuscato.'],
        '/\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES)\b/' => ['superglobals', 'Accesso diretto alle superglobali: verificare la sanitizzazione.'],
        '/\$_SESSION\b|\$GLOBALS\s*\[\s*[\'"]_SESSION|\bsession_[a-z_]+\s*\(/i' => ['session', 'Il plugin usa la sessione PHP: mentre gira il suo codice la sessione di chi visita è vuota e quello che ci scrive non viene salvato, quindi può non funzionare come su WordPress.'],
        '/\b(?:FROM|INTO|UPDATE|JOIN|TABLE(?:\s+IF\s+(?:NOT\s+)?EXISTS)?)\s+`?(?:wp|aeg)_[A-Za-z0-9_]+/i' => ['table-prefix', ('Nome di tabella scritto a mano con "wp_" o "aeg_": in ' . \Aktora\Core\Brand::NAME . ' le tabelle dei plugin hanno il prefisso $wpdb->prefix (aktora_wp_ in un\'installazione normale) e questa query verrà rifiutata.')],
    ];

    /** @var list<array{line:int,type:string,message:string}> */
    private array $blocked = [];
    /** @var list<array{line:int,type:string,message:string}> */
    private array $warnings = [];
    /** @var array<string,int> */
    private array $replaced = [];

    /**
     * @return array{files:int, blocked:list<array{file:string,line:int,type:string,message:string}>, warnings:list<array{file:string,line:int,type:string,message:string}>, replaced:array<string,int>, permissions:list<string>, hosts:list<string>}
     */
    public function scan(string $dir): array
    {
        $result = ['files' => 0, 'blocked' => [], 'warnings' => [], 'replaced' => [], 'permissions' => [], 'hosts' => []];
        foreach (self::codeFiles($dir) as $file) {
            $code = (string)file_get_contents($file);
            $rel = substr($file, strlen(rtrim($dir, '/')) + 1);
            $php = self::hasPhpExtension($file);
            if (strlen($code) > 2_000_000) {
                if ($php) {
                    $result['files']++;
                    $result['blocked'][] = ['file' => $rel, 'line' => 0, 'type' => 'size', 'message' => PanelText::t('File troppo grande.')];
                }
                continue;
            }
            $a = $this->analyze($code, $file);
            // A font, image or text file can contain "<?" by chance. If it does not even parse as PHP it is not code:
            // it is never executed (an include of any file always runs its rewritten copy, which refuses it).
            if (!$php && (($a['blocked'] !== [] && array_diff(array_column($a['blocked'], 'type'), ['parse']) === []) || !self::hasOpenTag($code))) {
                continue; // also "<?xml" in an SVG: plain text for PHP
            }
            $result['files']++;
            foreach ($a['blocked'] as $b) {
                $result['blocked'][] = ['file' => $rel] + $b;
            }
            foreach ($a['warnings'] as $w) {
                $result['warnings'][] = ['file' => $rel] + $w;
            }
            foreach ($a['replaced'] as $fn => $n) {
                $result['replaced'][$fn] = ($result['replaced'][$fn] ?? 0) + $n;
            }
            $asks = Permissions::analyze($code);
            $result['permissions'] = array_merge($result['permissions'], $asks['permissions']);
            $result['hosts'] = array_merge($result['hosts'], $asks['hosts']);
            foreach (self::WARN_PATTERNS as $re => [$type, $msg]) {
                if (preg_match_all($re, $code, $m, PREG_OFFSET_CAPTURE) > 0) {
                    foreach (array_slice($m[0], 0, 3) as [, $offset]) {
                        $result['warnings'][] = ['file' => $rel, 'line' => substr_count($code, "\n", 0, $offset) + 1, 'type' => $type, 'message' => self::patternMessage($type, $msg)];
                    }
                }
            }
        }
        $result['blocked'] = array_values(array_unique($result['blocked'], SORT_REGULAR));
        $result['warnings'] = array_values(array_unique($result['warnings'], SORT_REGULAR));
        $result['permissions'] = Permissions::normalize($result['permissions']);
        $hosts = array_values(array_unique($result['hosts']));
        sort($hosts);
        $result['hosts'] = array_slice($hosts, 0, Permissions::MAX_HOSTS);
        return $result;
    }

    /** Returns sandboxed source, or throws if the code contains constructs that cannot be neutralised. */
    public function transform(string $code, ?string $sourcePath = null): string
    {
        $a = $this->analyze($code, $sourcePath);
        if ($a['blocked'] !== []) {
            $first = $a['blocked'][0];
            throw new BlockedCall(PanelText::t('Codice non consentito (riga {line}): {message}', ['line' => $first['line'], 'message' => $first['message']]));
        }
        return $a['code'];
    }

    /**
     * @return array{code:string, blocked:list<array{line:int,type:string,message:string}>, warnings:list<array{line:int,type:string,message:string}>, replaced:array<string,int>}
     */
    public function analyze(string $code, ?string $sourcePath = null): array
    {
        $this->blocked = [];
        $this->warnings = [];
        $this->replaced = [];
        try {
            $tokens = token_get_all($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            return ['code' => $code, 'blocked' => [['line' => $e->getLine(), 'type' => 'parse', 'message' => PanelText::t('Errore di sintassi: {error}', ['error' => $e->getMessage()])]], 'warnings' => [], 'replaced' => []];
        }
        $n = count($tokens);
        $pairs = self::pairs($tokens);
        $before = array_fill(0, $n, '');
        $after = array_fill(0, $n, '');
        $replace = [];
        $namespace = '';
        $braceKinds = [];
        $line = 1;

        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (is_array($t)) {
                $line = $t[2];
            }
            $id = is_array($t) ? $t[0] : $t;
            $text = is_array($t) ? $t[1] : $t;

            // Brace kinds, to recognise ${expr}() and ->{expr}().
            if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $p = self::prev($tokens, $i);
                $pt = $p === null ? null : (is_array($tokens[$p]) ? $tokens[$p][0] : $tokens[$p]);
                $braceKinds[] = ($id === T_DOLLAR_OPEN_CURLY_BRACES || $pt === '$' || $pt === T_OBJECT_OPERATOR || $pt === T_NULLSAFE_OBJECT_OPERATOR || $pt === T_DOUBLE_COLON) ? 'dynamic' : 'block';
            } elseif ($text === '}') {
                $kind = array_pop($braceKinds);
                $nx = self::next($tokens, $i);
                if ($kind === 'dynamic' && $nx !== null && $tokens[$nx] === '(') {
                    $this->block($line, 'dynamic-call', PanelText::t('Chiamata tramite nome calcolato (${...}() o ->{...}()) non supportata.'));
                }
            }

            if ($id === T_EXIT) {
                // exit/die would end the whole request (Aktora' headers and its own work included): the plugin
                // only ends its own part, as an exception Aktora catches.
                $nx = self::next($tokens, $i);
                $replace[$i] = '\\aktora_exit' . ($nx !== null && $tokens[$nx] === '(' ? '' : '()');
                continue;
            }
            if ($id === T_EVAL) {
                $this->block($line, 'eval', PanelText::t('eval() non è consentito.'));
                continue;
            }
            if ($text === '`') {
                $this->block($line, 'backticks', PanelText::t('Operatore backtick (esecuzione di comandi) non consentito.'));
                continue;
            }
            if ($id === T_DIR && $sourcePath !== null) {
                $replace[$i] = var_export(dirname($sourcePath), true);
                continue;
            }
            if ($id === T_FILE && $sourcePath !== null) {
                $replace[$i] = var_export($sourcePath, true);
                continue;
            }
            if (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                $this->wrapInclude($tokens, $i, $pairs, $before, $after);
                continue;
            }
            if ($id === T_NAMESPACE) {
                $nx = self::next($tokens, $i);
                if ($nx !== null && is_array($tokens[$nx]) && in_array($tokens[$nx][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                    $namespace = $tokens[$nx][1];
                    if (self::isAktoraName($namespace)) {
                        $this->block($line, 'aktora-internal', PanelText::t('Il namespace {brand} è riservato.', ['brand' => \Aktora\Core\Brand::NAME]));
                    }
                }
                continue;
            }
            if ($id === T_USE) {
                $this->checkUseFunction($tokens, $i, $line);
                continue;
            }
            if ($id === T_NEW) {
                $this->checkNew($tokens, $i, $pairs, $before, $after, $line);
                continue;
            }
            if ($id === T_VARIABLE) {
                $this->checkVariableCall($tokens, $i, $before, $after);
                continue;
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $nx = self::next($tokens, $i);
                if ($nx !== null && $tokens[$nx] === '(') {
                    $before[$i] .= '\\aktora_callable(';
                    $after[$i] .= ')';
                    $this->warn($line, 'dynamic-call', PanelText::t('Chiamata tramite stringa: verrà controllata a runtime.'));
                }
                continue;
            }
            if ($text === '(') {
                $this->checkComputedCall($tokens, $i, $pairs, $before, $line);
                continue;
            }
            if (in_array($id, self::NAME_TOKENS, true)) {
                $res = $this->checkName($tokens, $i, $pairs, $namespace, $line);
                if ($res !== null) {
                    $replace[$i] = $res[0];
                }
            }
        }

        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            $out .= $before[$i] . ($replace[$i] ?? (is_array($t) ? $t[1] : $t)) . $after[$i];
        }
        return ['code' => $out, 'blocked' => $this->blocked, 'warnings' => $this->warnings, 'replaced' => $this->replaced];
    }

    /**
     * @param list<mixed> $tokens
     * @param array<int,int> $pairs
     * @return array{0:string, 1:?int}|null replacement text for token $i and optional last index to blank out
     */
    private function checkName(array $tokens, int $i, array $pairs, string $namespace, int $line): ?array
    {
        $t = $tokens[$i];
        $name = $t[1];
        $p = self::prev($tokens, $i);
        $prevId = $p === null ? null : (is_array($tokens[$p]) ? $tokens[$p][0] : $tokens[$p]);
        $nx = self::next($tokens, $i);
        $isCall = $nx !== null && $tokens[$nx] === '(';
        $lower = strtolower($name);

        if (in_array($prevId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
            if ($isCall && in_array($lower, Policy::FORBIDDEN_METHODS, true)) {
                $this->block($line, 'closure-rebind', PanelText::t('Il metodo {name}() (ricollegamento di closure) non è consentito.', ['name' => $name]));
            }
            return null;
        }
        if ($prevId === '&') {
            $pp = self::prev($tokens, (int)$p);
            $prevId = $pp === null ? null : (is_array($tokens[$pp]) ? $tokens[$pp][0] : $tokens[$pp]);
        }
        if (in_array($prevId, [T_FUNCTION, T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_GOTO, T_FN], true)) {
            if ($prevId === T_FUNCTION && str_starts_with($lower, 'aktora_')) {
                $this->block($line, 'aktora-internal', PanelText::t('Le funzioni aktora_* sono riservate.'));
            }
            return null;
        }
        if (in_array($lower, ['true', 'false', 'null', 'self', 'parent', 'static', 'namespace'], true)) {
            return null;
        }
        if (self::isAktoraName($name)) {
            $this->block($line, 'aktora-internal', PanelText::t('Accesso alle classi interne di {brand} non consentito.', ['brand' => \Aktora\Core\Brand::NAME]));
            return null;
        }

        if ($isCall && $prevId !== T_NEW) {
            $global = match ($t[0]) {
                T_STRING => $lower,
                T_NAME_FULLY_QUALIFIED => substr_count($name, '\\') === 1 ? ltrim($lower, '\\') : null,
                T_NAME_RELATIVE => $namespace === '' ? substr($lower, 10) : null,
                default => null,
            };
            if ($global === null) {
                $fq = ltrim($t[0] === T_NAME_QUALIFIED && $namespace !== '' ? $namespace . '\\' . $name : $name, '\\');
                if (Policy::isInternalFunction($fq) && !Policy::functionAllowed($fq)) {
                    return $this->blockedCall($tokens, $i, $pairs, strtolower($fq), $line);
                }
                return null;
            }
            if (str_starts_with($global, 'aktora_')) {
                $this->block($line, 'aktora-internal', PanelText::t('Le funzioni aktora_* sono riservate.'));
                return null;
            }
            if (isset(Policy::REPLACED[$global])) {
                $this->replaced[$global] = ($this->replaced[$global] ?? 0) + 1;
                return ['\\' . Policy::REPLACED[$global], null];
            }
            if (Policy::isInternalFunction($global) && !Policy::functionAllowed($global)) {
                return $this->blockedCall($tokens, $i, $pairs, $global, $line);
            }
            return null;
        }

        // Anything else is a class/interface/constant reference: forbidden internal classes cannot appear at all
        // (new, extends, static calls, use imports, catch, type hints...).
        $short = substr(strrchr('\\' . $name, '\\') ?: $name, 1);
        if (Policy::classForbidden($name) || ($t[0] === T_STRING && Policy::classForbidden($short))) {
            $this->block($line, 'internal-class', PanelText::t('La classe interna {name} non è disponibile ai plugin.', ['name' => $name]));
        }
        return null;
    }

    /**
     * @param list<mixed> $tokens
     * @param array<int,int> $pairs
     * @return array{0:string, 1:?int}
     */
    private function blockedCall(array $tokens, int $i, array $pairs, string $fn, int $line): array
    {
        if (in_array($fn, Policy::HARD, true)) {
            $this->block($line, 'blocked-function', PanelText::t('Chiamata a {fn}() non consentita.', ['fn' => $fn]));
        } else {
            $this->warn($line, 'unavailable-function', PanelText::t('{fn}() non è disponibile nella sandbox: la chiamata genererà un errore.', ['fn' => $fn]));
        }
        // `\aktora_blocked('fn')(args)`: the outer call throws before its arguments are evaluated.
        return ['\\aktora_blocked(' . var_export($fn, true) . ')', null];
    }

    /**
     * @param list<mixed> $tokens
     * @param array<int,string> $before
     * @param array<int,string> $after
     */
    private function checkVariableCall(array $tokens, int $i, array &$before, array &$after): void
    {
        $p = self::prev($tokens, $i);
        $prevId = $p === null ? null : (is_array($tokens[$p]) ? $tokens[$p][0] : $tokens[$p]);
        $nx = self::next($tokens, $i);
        if ($nx === null || $prevId === T_NEW) {
            return; // `new $x` is handled by checkNew()
        }
        if (in_array($prevId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
            if ($tokens[$nx] === '(') {
                // $o->$m(...): the method name is vetted at runtime (no call/bind/bindTo on closures, etc.).
                $before[$i] .= '{\\aktora_method_name(';
                $after[$i] .= ')}';
                $this->warn((int)$tokens[$i][2], 'dynamic-call', PanelText::t('Metodo con nome calcolato: verrà controllato a runtime.'));
            }
            return;
        }
        if ($prevId === T_DOUBLE_COLON) {
            if ($tokens[$nx] === '(') {
                $this->block((int)$tokens[$i][2], 'dynamic-call', PanelText::t('Metodo statico con nome calcolato (X::$m()) non supportato: usa call_user_func([X::class, $m]).'));
            }
            return;
        }
        $wraps = $tokens[$nx] === '(' || (is_array($tokens[$nx]) && $tokens[$nx][0] === T_DOUBLE_COLON);
        if ($wraps && $prevId === '$') {
            // $$f(...): the name is a variable variable, the wrapper cannot go around it (same as ${...}()).
            $this->block((int)$tokens[$i][2], 'dynamic-call', PanelText::t('Chiamata tramite variabile variabile ($$f()) non supportata: usa call_user_func($f).'));
            return;
        }
        if ($wraps && $prevId === T_CURLY_OPEN) {
            // "{$f()}" cannot be rewritten inside string interpolation.
            $this->block((int)$tokens[$i][2], 'interpolated-call', PanelText::t('Chiamata dinamica dentro una stringa interpolata non supportata.'));
            return;
        }
        if ($tokens[$nx] === '(') {
            $before[$i] .= '\\aktora_callable(';
            $after[$i] .= ')';
            $this->warn((int)$tokens[$i][2], 'dynamic-call', PanelText::t('Chiamata tramite variabile: il bersaglio verrà controllato a runtime.'));
        } elseif (is_array($tokens[$nx]) && $tokens[$nx][0] === T_DOUBLE_COLON) {
            $before[$i] .= '\\aktora_class(';
            $after[$i] .= ')';
        }
    }

    /**
     * @param list<mixed> $tokens
     * @param array<int,int> $pairs
     * @param array<int,string> $before
     * @param array<int,string> $after
     */
    private function checkNew(array $tokens, int $i, array $pairs, array &$before, array &$after, int $line): void
    {
        $nx = self::next($tokens, $i);
        if ($nx === null) {
            return;
        }
        $tk = $tokens[$nx];
        if ($tk === '(') {
            $close = $pairs[$nx] ?? null;
            if ($close !== null) {
                $after[$nx] .= '\\aktora_class(';
                $before[$close] = ')' . $before[$close];
            }
            return;
        }
        if (is_array($tk) && $tk[0] === T_VARIABLE) {
            $nn = self::next($tokens, $nx);
            if ($nn !== null && (is_array($tokens[$nn]) && in_array($tokens[$nn][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true) || $tokens[$nn] === '[' || $tokens[$nn] === '{')) {
                $this->block($line, 'dynamic-new', PanelText::t('Istanza di classe con nome calcolato complesso non supportata: usa una variabile semplice.'));
                return;
            }
            $before[$nx] .= '(\\aktora_class(';
            $after[$nx] .= '))';
        }
    }

    /**
     * "(" preceded by something whose value is called: wrap it in aktora_callable() or refuse.
     * @param list<mixed> $tokens
     * @param array<int,int> $pairs
     * @param array<int,string> $before
     */
    private function checkComputedCall(array $tokens, int $i, array $pairs, array &$before, int $line): void
    {
        $p = self::prev($tokens, $i);
        if ($p === null) {
            return;
        }
        $pt = $tokens[$p];
        $pid = is_array($pt) ? $pt[0] : $pt;
        if ($pid === ')') {
            $open = array_search($p, $pairs, true);
            if (!is_int($open)) {
                return;
            }
            $q = self::prev($tokens, $open);
            $qid = $q === null ? null : (is_array($tokens[$q]) ? $tokens[$q][0] : $tokens[$q]);
            if ($qid !== null && in_array($qid, self::CONTROL, true)) {
                return;
            }
            if ($qid !== null && (in_array($qid, self::NAME_TOKENS, true) || in_array($qid, [T_VARIABLE, ')', ']', '}', '"', T_END_HEREDOC, T_CONSTANT_ENCAPSED_STRING, T_CLASS], true))) {
                if ($qid === T_CLASS) {
                    return; // new class(...) {...}
                }
                $this->block($line, 'chained-call', PanelText::t('Chiamata sul risultato di un\'altra chiamata (f()()) non supportata: assegnalo prima a una variabile.'));
                return;
            }
            $before[$open] .= '\\aktora_callable';
            $this->warn($line, 'dynamic-call', PanelText::t('Chiamata su espressione calcolata: verrà controllata a runtime.'));
            return;
        }
        if ($pid === ']') {
            $start = $this->chainStart($tokens, $p, $pairs);
            if ($start === null) {
                $this->block($line, 'chained-call', PanelText::t('Chiamata su elemento di array/proprietà calcolata non supportata: assegnalo prima a una variabile.'));
                return;
            }
            $before[$start] = '\\aktora_callable(' . $before[$start];
            $before[$i] = ')' . $before[$i];
            $this->warn($line, 'dynamic-call', PanelText::t('Chiamata su elemento di array: verrà controllata a runtime.'));
            return;
        }
        if ($pid === '"' || $pid === T_END_HEREDOC) {
            $this->block($line, 'chained-call', PanelText::t('Chiamata su stringa interpolata non supportata.'));
        }
    }

    /**
     * Start of a `$var([...] | ->prop | ::$prop)*[...]` chain ending at $end, or null if not a simple chain.
     * @param list<mixed> $tokens
     * @param array<int,int> $pairs
     */
    private function chainStart(array $tokens, int $end, array $pairs): ?int
    {
        $k = $end;
        for ($guard = 0; $guard < 50; $guard++) {
            $tk = $tokens[$k];
            if ($tk === ']') {
                $open = array_search($k, $pairs, true);
                if (!is_int($open)) {
                    return null;
                }
                $k = self::prev($tokens, $open);
                if ($k === null) {
                    return null;
                }
                continue;
            }
            if (is_array($tk) && $tk[0] === T_STRING) {
                $p = self::prev($tokens, $k);
                if ($p !== null && is_array($tokens[$p]) && in_array($tokens[$p][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                    $k = self::prev($tokens, $p);
                    if ($k === null) {
                        return null;
                    }
                    continue;
                }
                return null;
            }
            if (is_array($tk) && $tk[0] === T_VARIABLE) {
                $p = self::prev($tokens, $k);
                if ($p !== null && is_array($tokens[$p]) && in_array($tokens[$p][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                    return null; // $obj->$dyn[...] — too ambiguous
                }
                if ($p !== null && is_array($tokens[$p]) && $tokens[$p][0] === T_DOUBLE_COLON) {
                    $c = self::prev($tokens, $p);
                    return $c !== null && is_array($tokens[$c]) && in_array($tokens[$c][0], self::NAME_TOKENS, true) ? $c : null;
                }
                return $k;
            }
            return null;
        }
        return null;
    }

    /** @param list<mixed> $tokens */
    private function checkUseFunction(array $tokens, int $i, int $line): void
    {
        $nx = self::next($tokens, $i);
        if ($nx === null || !is_array($tokens[$nx]) || $tokens[$nx][0] !== T_FUNCTION) {
            return;
        }
        for ($k = $nx + 1, $n = count($tokens); $k < $n && $tokens[$k] !== ';'; $k++) {
            if (is_array($tokens[$k]) && in_array($tokens[$k][0], self::NAME_TOKENS, true)) {
                $p = self::prev($tokens, $k);
                if ($p !== null && is_array($tokens[$p]) && $tokens[$p][0] === T_AS) {
                    continue; // alias name
                }
                $fn = strtolower(ltrim($tokens[$k][1], '\\'));
                if (str_starts_with($fn, 'aktora_') || (Policy::isInternalFunction($fn) && (!Policy::functionAllowed($fn) || isset(Policy::REPLACED[$fn])))) {
                    $this->block($line, 'use-function', PanelText::t('Importazione della funzione interna {fn} non consentita.', ['fn' => $fn]));
                }
            }
        }
    }

    /**
     * include/require EXPR → include \aktora_path(EXPR): same include semantics, but the target is confined to the
     * plugin folder and served from its sandboxed copy.
     * @param list<mixed> $tokens
     * @param array<int,int> $pairs
     * @param array<int,string> $before
     * @param array<int,string> $after
     */
    private function wrapInclude(array $tokens, int $i, array $pairs, array &$before, array &$after): void
    {
        $n = count($tokens);
        $start = self::next($tokens, $i);
        if ($start === null) {
            return;
        }
        $end = $start;
        for ($k = $start; $k < $n; $k++) {
            $tk = $tokens[$k];
            if (isset($pairs[$k])) {
                $k = $pairs[$k];
                $end = $k;
                continue;
            }
            if ($tk === ';' || $tk === ',' || $tk === ')' || $tk === ']' || $tk === '}' || (is_array($tk) && $tk[0] === T_CLOSE_TAG)) {
                break;
            }
            if (!(is_array($tk) && in_array($tk[0], self::SKIP_TOKENS, true))) {
                $end = $k;
            }
        }
        $gap = isset($tokens[$i + 1]) && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_WHITESPACE ? '' : ' ';
        $before[$start] = $gap . '\\aktora_path(' . $before[$start];
        $after[$end] .= ')';
    }

    /**
     * Matching ( ) and [ ] indexes (open → close).
     * @param list<mixed> $tokens
     * @return array<int,int>
     */
    private static function pairs(array $tokens): array
    {
        $pairs = [];
        $stack = [];
        foreach ($tokens as $i => $t) {
            if ($t === '(' || $t === '[') {
                $stack[] = $i;
            } elseif ($t === ')' || $t === ']') {
                $open = array_pop($stack);
                if ($open !== null) {
                    $pairs[$open] = $i;
                }
            }
        }
        return $pairs;
    }

    private static function isAktoraName(string $name): bool
    {
        $n = strtolower(ltrim($name, '\\'));
        if (str_starts_with($n, 'namespace\\')) {
            $n = substr($n, 10);
        }
        return $n === 'aktora' || str_starts_with($n, 'aktora\\');
    }

    /** The message of a WARN_PATTERNS entry in the language of the panel. */
    private static function patternMessage(string $type, string $message): string
    {
        return match ($type) {
            'variable-variables' => PanelText::t('Variabili variabili ($$x): comportamento non analizzabile staticamente.'),
            'base64' => PanelText::t('Uso di base64_decode: spesso usato per offuscare codice.'),
            'obfuscation' => PanelText::t('Funzioni tipiche di codice offuscato.'),
            'superglobals' => PanelText::t('Accesso diretto alle superglobali: verificare la sanitizzazione.'),
            'session' => PanelText::t('Il plugin usa la sessione PHP: mentre gira il suo codice la sessione di chi visita è vuota e quello che ci scrive non viene salvato, quindi può non funzionare come su WordPress.'),
            'table-prefix' => PanelText::t('Nome di tabella scritto a mano con "wp_" o "aeg_": in {brand} le tabelle dei plugin hanno il prefisso $wpdb->prefix (aktora_wp_ in un\'installazione normale) e questa query verrà rifiutata.', ['brand' => \Aktora\Core\Brand::NAME]),
            default => $message,
        };
    }

    private function block(int $line, string $type, string $message): void
    {
        $this->blocked[] = ['line' => $line, 'type' => $type, 'message' => $message];
    }

    private function warn(int $line, string $type, string $message): void
    {
        if (count(array_filter($this->warnings, fn($w) => $w['type'] === $type)) < 5) {
            $this->warnings[] = ['line' => $line, 'type' => $type, 'message' => $message];
        }
    }

    /** @param list<mixed> $tokens */
    private static function prev(array $tokens, int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], self::SKIP_TOKENS, true)) {
                continue;
            }
            return $j;
        }
        return null;
    }

    /** @param list<mixed> $tokens */
    private static function next(array $tokens, int $i): ?int
    {
        for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
            if (is_array($tokens[$j]) && in_array($tokens[$j][0], self::SKIP_TOKENS, true)) {
                continue;
            }
            return $j;
        }
        return null;
    }

    private static function hasOpenTag(string $code): bool
    {
        try {
            foreach (\PhpToken::tokenize($code) as $t) {
                if ($t->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) {
                    return true;
                }
            }
        } catch (\Throwable) {
            return true; // let the analysis report it
        }
        return false;
    }

    private static function hasPhpExtension(string $path): bool
    {
        return preg_match('/\.(php\d?|phtml|inc|phar)$/i', $path) === 1;
    }

    /**
     * Every file in the plugin that could be executed: PHP extensions plus any other file containing a PHP open tag.
     * @return list<string>
     */
    public static function codeFiles(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f instanceof \SplFileInfo || !$f->isFile() || $f->isLink()) {
                continue;
            }
            $path = $f->getPathname();
            if (self::hasPhpExtension($f->getFilename())) {
                $files[] = $path;
                continue;
            }
            $head = (string)@file_get_contents($path, false, null, 0, 1_000_000);
            if (str_contains($head, '<?')) {
                $files[] = $path;
            }
        }
        sort($files);
        return $files;
    }

    /** @return list<string> every regular file (for integrity hashing) */
    public static function allFiles(string $dir): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f instanceof \SplFileInfo && $f->isFile()) {
                $files[] = $f->getPathname();
            }
        }
        sort($files);
        return $files;
    }
}
