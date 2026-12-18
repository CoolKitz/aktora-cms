<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\Core\Migrator;
use Aktora\I18n\PanelText;

/**
 * An update package: a zip holding only the code of Aktora. Every entry is checked before anything is written:
 * only the code folders below, no "..", no absolute paths, no symbolic links, nothing for config/ or storage/,
 * bounded sizes. The version written in src/Core/App.php must be the one the signed list announced.
 */
final class Package
{
    /** What an update replaces, relative to the installation root. Everything else (config, storage, files the
     *  site owner added to public/) is left alone. */
    public const ITEMS = [
        'bin', 'migrations', 'src', 'templates', 'vendor', 'public/assets',
        'public/index.php', 'public/.htaccess', '.htaccess', 'composer.json', 'composer.lock',
    ];
    /** Notices of third-party software: THIRD-PARTY-NOTICES.md of the repository, inside a folder every version takes. */
    public const NOTICES = 'public/assets/THIRD-PARTY-NOTICES.md';
    private const REQUIRED = ['src/Core/App.php', 'vendor/autoload.php', 'public/index.php', 'public/.htaccess', '.htaccess', 'migrations/', 'templates/'];
    private const MAX_ENTRIES = 30000;
    private const MAX_FILE = 64 * 1048576;
    private const MAX_TOTAL = 400 * 1048576;

    /** Checks the zip and returns the number of files; throws UpdateException on anything unexpected. */
    public static function check(string $zipPath, string $expectedVersion): int
    {
        $zip = self::open($zipPath);
        try {
            $n = $zip->numFiles;
            if ($n < 1 || $n > self::MAX_ENTRIES) {
                throw new UpdateException(PanelText::t('Il pacchetto ha un numero di file non plausibile.'));
            }
            $budget = self::MAX_TOTAL;
            $files = 0;
            $seen = [];
            for ($i = 0; $i < $n; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new UpdateException(PanelText::t('Il pacchetto è danneggiato.'));
                }
                $name = (string)$stat['name'];
                if (!self::allowedPath($name)) {
                    throw new UpdateException(PanelText::t('Il pacchetto contiene un percorso non ammesso: {name}', ['name' => self::printable($name)]));
                }
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                    throw new UpdateException(PanelText::t('Il pacchetto contiene un collegamento simbolico: {name}', ['name' => self::printable($name)]));
                }
                if (isset($seen[strtolower($name)])) {
                    throw new UpdateException(PanelText::t('Il pacchetto contiene un file ripetuto: {name}', ['name' => self::printable($name)]));
                }
                $seen[strtolower($name)] = true;
                if (!str_ends_with($name, '/')) {
                    $files++;
                    $size = (int)$stat['size'];
                    $budget -= $size;
                    if ($budget < 0) {
                        throw new UpdateException(PanelText::t('Il pacchetto scompattato sarebbe troppo grande.'));
                    }
                    if ($size > self::MAX_FILE) {
                        throw new UpdateException(PanelText::t('Il pacchetto contiene un file troppo grande: {name}', ['name' => self::printable($name)]));
                    }
                }
            }
            foreach (self::REQUIRED as $req) {
                $lower = strtolower($req);
                $found = str_ends_with($lower, '/')
                    ? array_filter(array_keys($seen), static fn(string $k): bool => str_starts_with($k, $lower)) !== []
                    : isset($seen[$lower]);
                if (!$found) {
                    throw new UpdateException(PanelText::t('Il pacchetto è incompleto: manca {file}', ['file' => $req]));
                }
            }
            $app = $zip->getFromName('src/Core/App.php', 2 * 1048576);
            if (!is_string($app) || preg_match("/^[ \t]*public const VERSION = '([0-9.]+)';/m", $app, $m) !== 1 || $m[1] !== $expectedVersion) {
                throw new UpdateException(PanelText::t('Il pacchetto non contiene la versione {version}.', ['version' => $expectedVersion]));
            }
            return $files;
        } finally {
            $zip->close();
        }
    }

    /**
     * Tables created by the migrations inside the package (read, not run): the ones a way back may drop.
     * @return list<string>
     */
    public static function declaredTables(string $zipPath): array
    {
        $zip = self::open($zipPath);
        try {
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if (preg_match('#^migrations/[^/]+\.php$#', $name) === 1) {
                    $names = array_merge($names, Migrator::tablesInSource((string)$zip->getFromIndex($i, 2 * 1048576)));
                }
            }
            return array_values(array_unique($names));
        } finally {
            $zip->close();
        }
    }

    /** Writes the checked package into $dir (which must not exist yet), streaming and counting every byte. */
    public static function extract(string $zipPath, string $dir): void
    {
        if (file_exists($dir) || !@mkdir($dir, 0755, true)) {
            throw new UpdateException(PanelText::t('Impossibile preparare la cartella temporanea dell\'aggiornamento.'));
        }
        $zip = self::open($zipPath);
        try {
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string)$zip->getNameIndex($i);
                if (!self::allowedPath($name)) {
                    throw new UpdateException(PanelText::t('Il pacchetto contiene un percorso non ammesso.'));
                }
                $target = $dir . '/' . $name;
                if (str_ends_with($name, '/')) {
                    if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                        throw new UpdateException(PanelText::t('Impossibile creare una cartella dell\'aggiornamento.'));
                    }
                    continue;
                }
                $parent = dirname($target);
                if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
                    throw new UpdateException(PanelText::t('Impossibile creare una cartella dell\'aggiornamento.'));
                }
                $in = $zip->getStream($name);
                $out = @fopen($target, 'xb');
                if ($in === false || $out === false) {
                    throw new UpdateException(PanelText::t('Impossibile scrivere i file dell\'aggiornamento.'));
                }
                try {
                    $written = 0;
                    while (!feof($in)) {
                        $chunk = (string)fread($in, 65536);
                        $written += strlen($chunk);
                        $total += strlen($chunk);
                        if ($written > self::MAX_FILE || $total > self::MAX_TOTAL) {
                            throw new UpdateException(PanelText::t('Il pacchetto scompattato sarebbe troppo grande.'));
                        }
                        if (fwrite($out, $chunk) !== strlen($chunk)) {
                            throw new UpdateException(PanelText::t('Spazio insufficiente per scompattare l\'aggiornamento.'));
                        }
                    }
                } finally {
                    fclose($in);
                    fclose($out);
                }
                @chmod($target, 0644);
            }
        } finally {
            $zip->close();
        }
    }

    /** Only paths inside the replaced items, written plainly. */
    public static function allowedPath(string $name): bool
    {
        if ($name === '' || strlen($name) > 400 || preg_match('/[\x00-\x1f\\\\:]/', $name) === 1 || str_starts_with($name, '/')) {
            return false;
        }
        $parts = explode('/', rtrim($name, '/'));
        foreach ($parts as $p) {
            if ($p === '' || $p === '.' || $p === '..') {
                return false;
            }
        }
        $clean = rtrim($name, '/');
        foreach (self::ITEMS as $item) {
            if ($clean === $item || str_starts_with($clean, $item . '/')) {
                return true;
            }
        }
        // Parent folders of the items ("public/") may appear as directory entries.
        return str_ends_with($name, '/') && $clean === 'public';
    }

    private static function open(string $zipPath): \ZipArchive
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UpdateException(PanelText::t('Su questo server manca l\'estensione PHP "zip": l\'aggiornamento automatico non è disponibile.'));
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new UpdateException(PanelText::t('Il pacchetto non è un archivio zip valido.'));
        }
        return $zip;
    }

    private static function printable(string $name): string
    {
        return mb_substr((string)preg_replace('/[^\x20-\x7e]/', '?', $name), 0, 120);
    }
}
