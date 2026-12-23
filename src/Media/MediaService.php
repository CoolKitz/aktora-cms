<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Media;

final class MediaService
{
    private const MAX_PIXELS = 25_000_000;

    /** @var array<string, list<string>> extension => allowed sniffed mimes */
    private const ALLOWED = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        // iPhone photos: converted to JPEG on arrival (Imagick with HEIC support), never stored as HEIC.
        'heic' => ['image/heic', 'image/heif'],
        'heif' => ['image/heic', 'image/heif'],
        'pdf' => ['application/pdf'],
        'mp4' => ['video/mp4'],
        'webm' => ['video/webm'],
        'mp3' => ['audio/mpeg'],
        'ogg' => ['audio/ogg', 'application/ogg'],
        'wav' => ['audio/wav', 'audio/x-wav'],
        'woff' => ['font/woff', 'application/font-woff', 'application/octet-stream'],
        'woff2' => ['font/woff2', 'application/octet-stream'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain'],
        'json' => ['application/json', 'text/plain'],
    ];

    private const CANONICAL_MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'heic' => 'image/jpeg', 'heif' => 'image/jpeg', 'pdf' => 'application/pdf', 'mp4' => 'video/mp4',
        'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'txt' => 'text/plain', 'csv' => 'text/csv',
        'json' => 'application/json',
    ];

    public const DEFAULT_MAX_DIMENSION = 2560;
    public const DEFAULT_QUALITY = 88;

    /**
     * @param int $maxDimension longest side of a stored image (larger ones are scaled down); 0 = no limit
     * @param int $quality JPEG/WebP quality used when re-encoding
     */
    public function __construct(
        private MediaRepository $repo,
        private string $storageDir,
        private int $maxBytes,
        private int $maxDimension = self::DEFAULT_MAX_DIMENSION,
        private int $quality = self::DEFAULT_QUALITY,
        private string $variantsDir = '',
    ) {
    }

    /** The reduced copies of file $id (MediaVariants) go with it: nothing derived is left behind. */
    private function forgetVariants(int $id): void
    {
        if ($this->variantsDir !== '' && $id > 0) {
            \Aktora\Update\CodeSwap::rrmdir($this->variantsDir . '/' . $id);
        }
    }

    /**
     * The largest file PHP itself lets through on this server (upload_max_filesize, and post_max_size with room for
     * the rest of the form), with the setting that decides it; null when PHP sets no limit. A file over it never
     * reaches Aktora: the panel must show this, not only the limit in config.
     * @return array{bytes:int, setting:string, value:string}|null
     */
    public static function serverUploadLimit(): ?array
    {
        $best = null;
        foreach (['upload_max_filesize' => 0, 'post_max_size' => 65536] as $name => $room) {
            $value = trim((string)ini_get($name));
            $bytes = self::iniBytes($value);
            if ($bytes > 0 && ($best === null || $bytes - $room < $best['bytes'])) {
                $best = ['bytes' => max(1, $bytes - $room), 'setting' => $name, 'value' => $value];
            }
        }
        return $best;
    }

    /** "8M", "512K", "1G" or plain bytes, as php.ini writes sizes; 0 = no limit. */
    public static function iniBytes(string $value): int
    {
        if (preg_match('/^(\d+)\s*([KMG]?)B?$/i', trim($value), $m) !== 1) {
            return 0;
        }
        return (int)$m[1] * match (strtoupper($m[2])) {
            'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1
        };
    }

    /**
     * Whether this server can turn HEIC/HEIF photos into JPEG (Imagick built with libheif).
     * @psalm-suppress UndefinedClass Imagick is an optional extension, checked for at run time
     */
    public static function heicSupported(): bool
    {
        if (!class_exists(\Imagick::class)) {
            return false;
        }
        try {
            return \Imagick::queryFormats('HEIC') !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    public static function allowedExtensions(): array
    {
        return array_keys(self::ALLOWED);
    }

    /**
     * @param array{name?:mixed,type?:mixed,tmp_name?:mixed,error?:mixed,size?:mixed} $file
     * @return array{id:int}|array{error:string}
     */
    public function store(array $file, ?int $userId, string $visibility = 'public', ?int $originalSize = null): array
    {
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $limit = self::serverUploadLimit();
            return ['error' => match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => $limit !== null
                    ? \Aktora\I18n\PanelText::t('File troppo grande per questo server (PHP accetta al massimo {value}, impostazione {setting}).', ['value' => $limit['value'], 'setting' => $limit['setting']])
                    : \Aktora\I18n\PanelText::t('File troppo grande per questo server.'),
                UPLOAD_ERR_NO_FILE => \Aktora\I18n\PanelText::t('Nessun file selezionato.'),
                default => \Aktora\I18n\PanelText::t('Errore di caricamento.'),
            }];
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp))) {
            return ['error' => \Aktora\I18n\PanelText::t('File non valido.')];
        }
        return $this->storeFile($tmp, (string)($file['name'] ?? 'file'), true, $userId, $visibility, $originalSize);
    }

    /**
     * Same checks as an upload, for content received in memory (e.g. base64 through the MCP endpoint).
     * @return array{id:int}|array{error:string}
     */
    public function storeBytes(string $bytes, string $originalName, ?int $userId, string $visibility = 'public'): array
    {
        if ($bytes === '' || strlen($bytes) > $this->maxBytes) {
            return ['error' => \Aktora\I18n\PanelText::t('Dimensione non consentita (max {n} MB).', ['n' => (int)round($this->maxBytes / 1048576)])];
        }
        // Inside the media folder (never served: it does not match absolutePath()), not the system temp dir that
        // open_basedir often hides on shared hosting.
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0750, true);
        }
        $tmp = @tempnam($this->storageDir, 'up-');
        if ($tmp === false || file_put_contents($tmp, $bytes) === false) {
            return ['error' => \Aktora\I18n\PanelText::t('Salvataggio fallito.')];
        }
        try {
            return $this->storeFile($tmp, $originalName, false, $userId, $visibility);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array{id:int}|array{error:string} */
    /**
     * @param int|null $originalSize the size before a conversion done elsewhere (a HEIC photo the browser turned into JPEG)
     * @return array{id:int}|array{error:string}
     */
    private function storeFile(string $tmp, string $original, bool $uploaded, ?int $userId, string $visibility, ?int $originalSize = null): array
    {
        $size = (int)filesize($tmp);
        if ($size <= 0 || $size > $this->maxBytes) {
            return ['error' => \Aktora\I18n\PanelText::t('Dimensione non consentita (max {n} MB).', ['n' => (int)round($this->maxBytes / 1048576)])];
        }

        $original = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $original) ?? 'file', 0, 255);
        $rawExt = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $ext = self::allowedExtension($rawExt);
        if ($ext === null) {
            return ['error' => $rawExt !== '' ? \Aktora\I18n\PanelText::t('Tipo di file non consentito ({ext}).', ['ext' => $rawExt]) : \Aktora\I18n\PanelText::t('Tipo di file non consentito (nessuna estensione).')];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $sniffed = (string)$finfo->file($tmp);
        if (!in_array($sniffed, self::ALLOWED[$ext], true)) {
            return ['error' => \Aktora\I18n\PanelText::t('Il contenuto del file non corrisponde all\'estensione.')];
        }
        if (in_array($ext, ['txt', 'csv', 'json'], true) && $this->looksLikeMarkup($tmp)) {
            return ['error' => \Aktora\I18n\PanelText::t('Il file di testo contiene markup non consentito.')];
        }
        if (($ext === 'woff' || $ext === 'woff2') && !$this->hasMagic($tmp, $ext === 'woff' ? 'wOFF' : 'wOF2')) {
            return ['error' => \Aktora\I18n\PanelText::t('Il file non è un font WOFF valido.')];
        }

        $width = null;
        $height = null;
        $content = null;
        if ($ext === 'heic' || $ext === 'heif') {
            $converted = $this->heicToJpeg($tmp);
            if (isset($converted['error'])) {
                return ['error' => $converted['error']];
            }
            [$content, $width, $height] = [$converted['content'], $converted['width'], $converted['height']];
            $ext = 'jpg';
            $original = (pathinfo($original, PATHINFO_FILENAME) ?: 'foto') . '.jpg';
        } elseif (str_starts_with($sniffed, 'image/')) {
            $info = @getimagesize($tmp);
            if ($info === false) {
                return ['error' => \Aktora\I18n\PanelText::t('Immagine non valida.')];
            }
            $width = $info[0];
            $height = $info[1];
            // Decompression bomb guard: GD allocates outside memory_limit, so a 1 MB PNG can claim gigabytes.
            if ($width * $height > self::MAX_PIXELS) {
                return ['error' => \Aktora\I18n\PanelText::t('Immagine troppo grande (max {n} megapixel).', ['n' => intdiv(self::MAX_PIXELS, 1_000_000)])];
            }
            // GIF and AVIF are stored as they are: never decoded, nothing to fit in memory.
            if ($ext !== 'gif' && $ext !== 'avif') {
                $orientation = ($ext === 'jpg' || $ext === 'jpeg') ? self::orientation($tmp) : 1;
                // A fatal "memory exhausted" would leave temp files behind: GD needs ~5 bytes per pixel for the
                // decoded image, as much again only if it has to be rotated, plus the scaled copy, plus the file.
                if (!self::fitsInMemory($this->memoryNeeded($width, $height, $orientation) + $size * 3)) {
                    return ['error' => \Aktora\I18n\PanelText::t('Immagine troppo grande per la memoria del server: riducine le dimensioni.')];
                }
                self::moreTime();
                $encoded = $this->reencodeImage($tmp, $ext, $orientation);
                if ($encoded === null) {
                    return ['error' => \Aktora\I18n\PanelText::t('Impossibile elaborare l\'immagine.')];
                }
                [$content, $width, $height] = $encoded;
            }
        }

        $dir = gmdate('Y') . '/' . gmdate('m');
        $targetDir = $this->storageDir . '/' . $dir;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true)) {
            return ['error' => \Aktora\I18n\PanelText::t('Cartella media non scrivibile.')];
        }
        $filename = $dir . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $target = $this->storageDir . '/' . $filename;

        if ($content !== null) {
            if (@file_put_contents($target, $content, LOCK_EX) === false) {
                return ['error' => \Aktora\I18n\PanelText::t('Salvataggio fallito.')];
            }
        } elseif (!($uploaded && PHP_SAPI !== 'cli' ? @move_uploaded_file($tmp, $target) : @copy($tmp, $target))) {
            return ['error' => \Aktora\I18n\PanelText::t('Salvataggio fallito.')];
        }
        @chmod($target, 0640);

        $id = $this->repo->create([
            'filename' => $filename,
            'original_name' => $original,
            'mime' => self::CANONICAL_MIME[$ext],
            'size' => (int)filesize($target),
            // A size declared from outside (the browser's HEIC conversion) counts only if plausible: larger than
            // the file stored, at most 1 GiB.
            'original_size' => $originalSize !== null && $originalSize > (int)filesize($target) && $originalSize <= 1024 ** 3 ? $originalSize : $size,
            'width' => $width,
            'height' => $height,
            'hash' => hash_file('sha256', $target) ?: '',
            'visibility' => $visibility === 'private' ? 'private' : 'public',
            'user_id' => $userId,
        ]);
        return ['id' => $id];
    }

    public function absolutePath(string $filename): ?string
    {
        if (preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.[a-z0-9]{2,5}$#', $filename) !== 1) {
            return null;
        }
        $path = $this->storageDir . '/' . $filename;
        $real = realpath($path);
        $base = realpath($this->storageDir);
        if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $real;
    }

    public function delete(int $id): bool
    {
        $m = $this->repo->find($id);
        if ($m === null) {
            return false;
        }
        $path = $this->absolutePath((string)$m['filename']);
        $previous = self::previous($m);
        $this->repo->delete($id);
        $this->forgetVariants($id);
        if ($path !== null) {
            @unlink($path);
        }
        if ($previous !== null && ($old = $this->absolutePath($previous['filename'])) !== null) {
            @unlink($old);
        }
        return true;
    }

    /** The fields of a file that a replacement changes (the rest — id, folder, visibility, owner — stays). */
    private const VERSION_FIELDS = ['filename', 'original_name', 'mime', 'size', 'original_size', 'width', 'height', 'hash'];

    /** Families a file may be replaced within (as in the media page filters). */
    public static function family(string $mime): string
    {
        return match (true) {
            str_starts_with($mime, 'image/') => 'immagine',
            str_starts_with($mime, 'video/'), str_starts_with($mime, 'audio/') => 'video o audio',
            $mime === 'application/pdf' => 'PDF',
            str_starts_with($mime, 'font/') => 'font',
            default => 'documento',
        };
    }

    /** family() in the language of the panel, for the media page (family() stays Italian: it is compared). */
    public static function familyLabel(string $mime): string
    {
        return match (self::family($mime)) {
            'immagine' => \Aktora\I18n\PanelText::t('immagine'),
            'video o audio' => \Aktora\I18n\PanelText::t('video o audio'),
            'PDF' => \Aktora\I18n\PanelText::t('PDF'),
            'font' => \Aktora\I18n\PanelText::t('font'),
            default => \Aktora\I18n\PanelText::t('documento'),
        };
    }

    /**
     * The version a replacement put aside, or null.
     * @param array<string,mixed> $m
     * @return array{filename:string, original_name:string, mime:string, size:int, original_size:?int, width:?int, height:?int, hash:string, replaced_at:string}|null
     */
    public static function previous(array $m): ?array
    {
        $p = json_decode((string)($m['previous'] ?? ''), true);
        if (!is_array($p) || !is_string($p['filename'] ?? null) || !is_string($p['mime'] ?? null)) {
            return null;
        }
        return [
            'filename' => $p['filename'], 'original_name' => (string)($p['original_name'] ?? ''), 'mime' => $p['mime'],
            'size' => (int)($p['size'] ?? 0), 'original_size' => isset($p['original_size']) ? (int)$p['original_size'] : null,
            'width' => isset($p['width']) ? (int)$p['width'] : null, 'height' => isset($p['height']) ? (int)$p['height'] : null,
            'hash' => (string)($p['hash'] ?? ''), 'replaced_at' => (string)($p['replaced_at'] ?? ''),
        ];
    }

    /**
     * Puts a new file in place of file $id: same id, same address (/media/ID/…), same folder and visibility; only a
     * file of the same family. The version replaced is kept to go back to (one level: an older one is deleted).
     * @param array<string,mixed> $file an uploaded file ($_FILES entry)
     * @return array{ok:true}|array{error:string}
     */
    public function replace(int $id, array $file, ?int $userId, ?int $originalSize = null): array
    {
        $m = $this->repo->find($id);
        if ($m === null) {
            return ['error' => \Aktora\I18n\PanelText::t('Questo file non esiste più.')];
        }
        $stored = $this->store($file, $userId, (string)$m['visibility'], $originalSize);
        if (isset($stored['error'])) {
            return ['error' => $stored['error']];
        }
        $new = $this->repo->find($stored['id']);
        if ($new === null) {
            return ['error' => \Aktora\I18n\PanelText::t('Salvataggio fallito.')];
        }
        if (self::family((string)$new['mime']) !== self::family((string)$m['mime'])) {
            $this->delete((int)$new['id']);
            return ['error' => \Aktora\I18n\PanelText::t('Serve un file dello stesso tipo: al posto di un file "{old}" non si può mettere un file "{new}".', ['old' => self::familyLabel((string)$m['mime']), 'new' => self::familyLabel((string)$new['mime'])])];
        }
        $older = self::previous($m);
        $this->repo->swapVersion($id, (int)$new['id'], self::versionOf($m) + ['replaced_at' => gmdate('c')]);
        $this->forgetVariants($id);
        if ($older !== null && ($path = $this->absolutePath($older['filename'])) !== null) {
            @unlink($path);
        }
        return ['ok' => true];
    }

    /** Back to the version a replacement put aside; the replacing one is put aside in turn (so it can be undone). */
    public function restorePrevious(int $id): bool
    {
        $m = $this->repo->find($id);
        $previous = $m !== null ? self::previous($m) : null;
        if ($m === null || $previous === null || $this->absolutePath($previous['filename']) === null) {
            return false;
        }
        $fields = $previous;
        unset($fields['replaced_at']);
        $this->repo->update($id, $fields + ['previous' => (string)json_encode(self::versionOf($m) + ['replaced_at' => gmdate('c')])]);
        $this->forgetVariants($id);
        return true;
    }

    /**
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    private static function versionOf(array $m): array
    {
        return array_intersect_key($m, array_flip(self::VERSION_FIELDS));
    }

    /**
     * Returns the extension only if it is in the whitelist (the returned string is a constant from ALLOWED).
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     */
    private static function allowedExtension(string $ext): ?string
    {
        foreach (array_keys(self::ALLOWED) as $allowed) {
            if ($allowed === $ext) {
                return $allowed;
            }
        }
        return null;
    }

    /**
     * Reduced to [a-z0-9-] plus a whitelisted-character extension: safe for headers.
     * @psalm-taint-escape header
     */
    public static function publicFilename(string $original): string
    {
        $base = pathinfo($original, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $base) ?? 'file');
        $slug = trim($slug, '-') ?: 'file';
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?? '';
        return $slug . ($ext !== '' ? '.' . $ext : '');
    }

    /**
     * A fresh minute for one heavy image. Never lowers an unlimited run (the command line, a long import): there
     * set_time_limit(60) would put a limit where there was none.
     */
    public static function moreTime(int $seconds = 60): void
    {
        if ((int)ini_get('max_execution_time') !== 0) {
            set_time_limit($seconds);
        }
    }

    /**
     * Decodes and encodes the image again (nothing hidden in it survives): turned upright as the camera recorded
     * it (the EXIF orientation is about to be dropped), scaled down to the longest side allowed.
     * @return array{0: string, 1: int, 2: int}|null content, width, height
     */
    private function reencodeImage(string $path, string $ext, int $orientation = 1): ?array
    {
        $data = file_get_contents($path);
        if ($data === false) {
            return null;
        }
        $img = @imagecreatefromstring($data);
        if ($img === false) {
            return null;
        }
        $img = self::upright($img, $orientation);
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        $img = $this->scaled($img);
        ob_start();
        $ok = match ($ext) {
            'jpg', 'jpeg' => imagejpeg($img, null, $this->quality),
            'png' => (static function ($im): bool {
                imagealphablending($im, false);
                imagesavealpha($im, true);
                return imagepng($im, null, 9);
            })($img),
            'webp' => (static function ($im, int $q): bool {
                imagealphablending($im, false);
                imagesavealpha($im, true);
                return imagewebp($im, null, $q);
            })($img, $this->quality),
            default => false,
        };
        $out = ob_get_clean();
        return $ok && is_string($out) && $out !== '' ? [$out, imagesx($img), imagesy($img)] : null;
    }

    /** The EXIF orientation of a JPEG (1–8; 1 when absent, unreadable or out of range). */
    private static function orientation(string $path): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path);
        $o = is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
        return $o >= 1 && $o <= 8 ? $o : 1;
    }

    /** Bytes GD needs: the decoded image, a rotated copy (orientations 5–8 and 3), and the scaled-down copy. */
    private function memoryNeeded(int $width, int $height, int $orientation): int
    {
        $need = $width * $height * 5;
        if (in_array($orientation, [3, 5, 6, 7, 8], true)) {
            $need += $width * $height * 5;
        }
        if ($this->maxDimension > 0 && max($width, $height) > $this->maxDimension) {
            $ratio = (float)$this->maxDimension / (float)max($width, $height);
            $need += (int)ceil((float)$width * $ratio) * (int)ceil((float)$height * $ratio) * 5;
        }
        return $need;
    }

    /** The image as it should be seen, from the EXIF orientation (1–8). */
    private static function upright(\GdImage $img, int $orientation): \GdImage
    {
        $rotate = static fn(\GdImage $i, int $deg): \GdImage => ($r = imagerotate($i, $deg, 0)) instanceof \GdImage ? $r : $i;
        switch ($orientation) {
            case 2:
                imageflip($img, IMG_FLIP_HORIZONTAL);
                return $img;
            case 3:
                return $rotate($img, 180);
            case 4:
                imageflip($img, IMG_FLIP_VERTICAL);
                return $img;
            case 5:
                $img = $rotate($img, 270);
                imageflip($img, IMG_FLIP_HORIZONTAL);
                return $img;
            case 6:
                return $rotate($img, 270);
            case 7:
                $img = $rotate($img, 90);
                imageflip($img, IMG_FLIP_HORIZONTAL);
                return $img;
            case 8:
                return $rotate($img, 90);
            default:
                return $img;
        }
    }

    private function scaled(\GdImage $img): \GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($this->maxDimension <= 0 || max($w, $h) <= $this->maxDimension) {
            return $img;
        }
        $ratio = (float)$this->maxDimension / (float)max($w, $h);
        $nw = max(1, (int)round((float)$w * $ratio));
        $nh = max(1, (int)round((float)$h * $ratio));
        $out = imagecreatetruecolor($nw, $nh);
        if ($out === false) {
            return $img;
        }
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, (int)imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        return $out;
    }

    /**
     * An iPhone photo (HEIC/HEIF) as JPEG: upright, scaled like any image, metadata dropped.
     * @return array{content: string, width: int, height: int}|array{error: string}
     * @psalm-suppress UndefinedClass Imagick is an optional extension: only reached when heicSupported() said yes
     */
    private function heicToJpeg(string $path): array
    {
        if (!self::heicSupported()) {
            return ['error' => \Aktora\I18n\PanelText::t('Questo server non sa leggere le foto HEIC. Caricale da Safari (le converte da solo), oppure su iPhone scegli Impostazioni → Fotocamera → Formati → "Più compatibile".')];
        }
        self::moreTime();
        try {
            $im = new \Imagick();
            // Bounds for everything ImageMagick does with this file; each limit only where this build knows it.
            $limits = [
                'RESOURCETYPE_MEMORY' => 256 * 1024 * 1024, 'RESOURCETYPE_AREA' => self::MAX_PIXELS, 'RESOURCETYPE_DISK' => 0,
                'RESOURCETYPE_WIDTH' => 16384, 'RESOURCETYPE_HEIGHT' => 16384, 'RESOURCETYPE_TIME' => 30, 'RESOURCETYPE_LISTLENGTH' => 4,
            ];
            foreach ($limits as $name => $value) {
                if (defined(\Imagick::class . '::' . $name)) {
                    $im->setResourceLimit((int)constant(\Imagick::class . '::' . $name), $value);
                }
            }
            // The coder is named, never guessed from the content, and only the first image of the container is
            // read: only the HEIF reader ever sees this file, and a container of many images costs no more.
            $source = 'heic:' . $path . '[0]';
            $im->pingImage($source);
            if ($im->getImageWidth() * $im->getImageHeight() > self::MAX_PIXELS) {
                return ['error' => \Aktora\I18n\PanelText::t('Immagine troppo grande (max {n} megapixel).', ['n' => intdiv(self::MAX_PIXELS, 1_000_000)])];
            }
            $im->clear();
            $im->readImage($source);
            $im->autoOrient();
            $w = $im->getImageWidth();
            $h = $im->getImageHeight();
            if ($this->maxDimension > 0 && max($w, $h) > $this->maxDimension) {
                $im->resizeImage($w >= $h ? $this->maxDimension : 0, $w >= $h ? 0 : $this->maxDimension, \Imagick::FILTER_LANCZOS, 1);
            }
            $im->stripImage();
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality($this->quality);
            $content = $im->getImageBlob();
            $w = $im->getImageWidth();
            $h = $im->getImageHeight();
            // Freed before GD decodes the result: the two libraries never hold the image at the same time.
            $im->clear();
            unset($im);
            if (!self::fitsInMemory($this->memoryNeeded($w, $h, 1) + strlen($content) * 3)) {
                return ['error' => \Aktora\I18n\PanelText::t('Immagine troppo grande per la memoria del server: riducine le dimensioni.')];
            }
            // Decoded once more by GD, like every stored JPEG: whatever Imagick wrote is plain pixels again.
            $tmp = @tempnam($this->storageDir, 'up-');
            if ($tmp === false || file_put_contents($tmp, $content) === false) {
                return ['error' => \Aktora\I18n\PanelText::t('Salvataggio fallito.')];
            }
            try {
                $encoded = $this->reencodeImage($tmp, 'jpg');
            } finally {
                @unlink($tmp);
            }
            return $encoded === null ? ['error' => \Aktora\I18n\PanelText::t('Impossibile elaborare la foto HEIC.')] : ['content' => $encoded[0], 'width' => $encoded[1], 'height' => $encoded[2]];
        } catch (\Throwable) {
            return ['error' => \Aktora\I18n\PanelText::t('Impossibile leggere la foto HEIC.')];
        }
    }

    public static function fitsInMemory(int $bytes): bool
    {
        $limit = trim((string)ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return true;
        }
        $n = (int)$limit;
        $n *= match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        return memory_get_usage() + $bytes < $n;
    }

    /** Removes temporary upload files left behind by a request that died (fatal error, timeout). */
    public function purgeTemporary(int $olderThanSeconds = 3600): int
    {
        $n = 0;
        foreach (glob($this->storageDir . '/up-*') ?: [] as $f) {
            if (is_file($f) && time() - (int)filemtime($f) > $olderThanSeconds && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }

    private function hasMagic(string $path, string $magic): bool
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        $head = fread($fh, strlen($magic));
        fclose($fh);
        return $head === $magic;
    }

    private function looksLikeMarkup(string $path): bool
    {
        $head = (string)file_get_contents($path, false, null, 0, 4096);
        return preg_match('/<\s*(script|html|svg|iframe|\?php|!doctype)/i', $head) === 1;
    }
}
