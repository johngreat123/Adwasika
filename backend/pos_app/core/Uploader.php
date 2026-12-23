<?php
/**
 * Safe uploads (Section 2 Storage, 11F I-10):
 *  - real type checked with finfo (never the extension or the client's Content-Type)
 *  - size limit (2 MB)
 *  - images re-encoded with GD (strips EXIF/metadata and any embedded payload), max 1200 px,
 *    saved as WebP (JPEG fallback) under a random name
 *  - public images:  public_html/uploads/{shop_id}/{logos|products}/
 *  - private files:  pos_app/storage/private/{shop_id}/{kind}/  (served by PHP with an auth check)
 */

declare(strict_types=1);

final class Uploader
{
    /** Returns the public URL path, e.g. "/uploads/1/products/ab12….webp". */
    public static function publicImage(array $file, int $shopId, string $kind): string
    {
        if (!in_array($kind, ['logos', 'products'], true)) {
            throw new LogicException('Bad upload kind');
        }
        $tmp = self::checkUpload($file);
        $mime = self::sniff($tmp);
        if (!in_array($mime, (array) Config::get('uploads.allowed_images'), true)) {
            throw ValidationException::field('file', 'Only JPEG, PNG or WebP images are allowed.');
        }
        $dir = rtrim((string) Config::get('app.public_uploads_path'), '/') . '/' . $shopId . '/' . $kind;
        $name = self::reencode($tmp, $mime, $dir, $kind === 'logos' ? 600 : (int) Config::get('uploads.max_dimension', 1200));
        return rtrim((string) Config::get('app.public_uploads_url', '/uploads'), '/') . '/' . $shopId . '/' . $kind . '/' . $name;
    }

    /** Returns the stored relative path "private/{shop}/{kind}/{name}". */
    public static function privateFile(array $file, int $shopId, string $kind): string
    {
        if (!preg_match('/^[a-z_]+$/', $kind)) {
            throw new LogicException('Bad kind');
        }
        $tmp = self::checkUpload($file);
        $mime = self::sniff($tmp);
        if (!in_array($mime, (array) Config::get('uploads.allowed_private'), true)) {
            throw ValidationException::field('file', 'Only images or PDF files are allowed.');
        }
        $base = rtrim((string) Config::get('app.private_path'), '/');
        $dir = $base . '/' . $shopId . '/' . $kind;
        if (str_starts_with($mime, 'image/')) {
            $name = self::reencode($tmp, $mime, $dir, 1600);
        } else {
            $head = (string) file_get_contents($tmp, false, null, 0, 5);
            if ($head !== '%PDF-') {
                throw ValidationException::field('file', 'The PDF file is not valid.');
            }
            self::ensureDir($dir);
            $name = bin2hex(random_bytes(16)) . '.pdf';
            if (!move_uploaded_file($tmp, $dir . '/' . $name) && !rename($tmp, $dir . '/' . $name)) {
                throw new RuntimeException('Could not store file');
            }
            @chmod($dir . '/' . $name, 0640);
        }
        return $shopId . '/' . $kind . '/' . $name;
    }

    public static function privatePath(string $relative): ?string
    {
        if (!preg_match('#^\d+/[a-z_]+/[a-f0-9]{32}\.(webp|jpg|pdf)$#', $relative)) {
            return null;
        }
        $full = rtrim((string) Config::get('app.private_path'), '/') . '/' . $relative;
        return is_file($full) ? $full : null;
    }

    public static function mimeOf(string $path): string
    {
        return self::sniff($path);
    }

    public static function deletePublic(?string $urlPath): void
    {
        if ($urlPath === null || !preg_match('#^/uploads/(\d+/(?:logos|products)/[a-f0-9]{32}\.(?:webp|jpg))$#', $urlPath, $m)) {
            return;
        }
        $full = rtrim((string) Config::get('app.public_uploads_path'), '/') . '/' . $m[1];
        if (is_file($full)) {
            @unlink($full);
        }
    }

    private static function checkUpload(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $msg = match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than 2 MB.',
                UPLOAD_ERR_NO_FILE => 'Please choose a file.',
                default => 'The upload failed. Please try again.',
            };
            throw ValidationException::field('file', $msg);
        }
        $tmp = (string) $file['tmp_name'];
        if (!is_uploaded_file($tmp) && PHP_SAPI !== 'cli') {
            throw ValidationException::field('file', 'Invalid upload.');
        }
        if (filesize($tmp) > (int) Config::get('uploads.max_bytes', 2097152)) {
            throw ValidationException::field('file', 'The file is larger than 2 MB.');
        }
        return $tmp;
    }

    private static function sniff(string $path): string
    {
        $f = new finfo(FILEINFO_MIME_TYPE);
        return (string) $f->file($path);
    }

    private static function reencode(string $tmp, string $mime, string $dir, int $maxDim): string
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new RuntimeException('GD extension is required for image uploads');
        }
        $info = @getimagesize($tmp);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40000000) {
            throw ValidationException::field('file', 'The image could not be read.');
        }
        $src = @imagecreatefromstring((string) file_get_contents($tmp));
        if ($src === false) {
            throw ValidationException::field('file', 'The image could not be read.');
        }
        [$w, $h] = [$info[0], $info[1]];
        $scale = min(1.0, $maxDim / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        self::ensureDir($dir);
        $base = bin2hex(random_bytes(16));
        $useWebp = Config::get('uploads.output_format', 'webp') === 'webp' && function_exists('imagewebp');
        if ($useWebp) {
            $name = $base . '.webp';
            $ok = imagewebp($dst, $dir . '/' . $name, 82);
        } else {
            $name = $base . '.jpg';
            $bg = imagecreatetruecolor($nw, $nh);
            imagefilledrectangle($bg, 0, 0, $nw, $nh, imagecolorallocate($bg, 255, 255, 255));
            imagecopy($bg, $dst, 0, 0, 0, 0, $nw, $nh);
            $ok = imagejpeg($bg, $dir . '/' . $name, 85);
            imagedestroy($bg);
        }
        imagedestroy($dst);
        if (!$ok) {
            throw new RuntimeException('Could not save image');
        }
        @chmod($dir . '/' . $name, 0644);
        return $name;
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create upload directory');
        }
    }
}
