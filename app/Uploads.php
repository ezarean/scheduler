<?php
declare(strict_types=1);

/**
 * Safe image uploads (logo, avatars) into /uploads/{folder}/.
 *
 * Defence in depth:
 *  - real upload check (is_uploaded_file), 2 MB limit
 *  - MIME sniffed from file content (finfo) AND parsed by getimagesize()
 *  - allowlist: PNG, JPEG, WebP, GIF (SVG is refused: it can carry scripts)
 *  - extension chosen by us from the detected type, random file name
 *  - re-encoded with GD when available (strips metadata and any payload)
 *  - /uploads/.htaccess denies PHP/script execution and non-image files
 */
final class Uploads
{
    public const MAX_BYTES  = 2 * 1024 * 1024;
    private const MAX_PIXELS = 6000;
    private const TYPES = [
        'image/png'  => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    /**
     * Validate and store an uploaded image. Returns the path relative to /uploads.
     *
     * @param array  $file   one entry of $_FILES
     * @param string $folder 'logos' | 'avatars'
     * @param bool   $square crop to a centered square (avatars)
     * @throws InvalidArgumentException with a user-friendly message
     */
    public static function storeImage(array $file, string $folder, int $maxW, int $maxH, bool $square = false): string
    {
        if (!in_array($folder, ['logos', 'avatars'], true)) {
            throw new InvalidArgumentException('Invalid upload folder.');
        }
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('The image is too large (max 2 MB).');
        }
        if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new InvalidArgumentException('No image was uploaded. Please choose a file.');
        }
        $tmp = (string) $file['tmp_name'];
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The image is too large (max 2 MB).');
        }

        $mime = self::sniff($tmp);
        $info = @getimagesize($tmp);
        if ($mime === null || $info === false || ($info['mime'] ?? '') !== $mime) {
            throw new InvalidArgumentException('Please upload a PNG, JPG, WebP or GIF image.');
        }
        [$w, $h] = $info;
        if ($w < 1 || $h < 1 || $w > self::MAX_PIXELS || $h > self::MAX_PIXELS || $w * $h > 16_000_000) {   // decoding needs 4 bytes per pixel
            throw new InvalidArgumentException('The image has too many pixels (max 16 megapixels).');
        }

        $dir = self::dir($folder);
        $ext = self::TYPES[$mime];
        $name = bin2hex(random_bytes(16));

        $reencoded = self::reencode($tmp, $mime, $w, $h, $maxW, $maxH, $square);
        if ($reencoded !== null) {
            [$data, $ext] = $reencoded;
            if (file_put_contents($dir . '/' . $name . '.' . $ext, $data, LOCK_EX) === false) {
                throw new InvalidArgumentException('Could not save the image. Check that /uploads is writable.');
            }
        } elseif (!move_uploaded_file($tmp, $dir . '/' . $name . '.' . $ext)) {
            throw new InvalidArgumentException('Could not save the image. Check that /uploads is writable.');
        }
        @chmod($dir . '/' . $name . '.' . $ext, 0644);

        return $folder . '/' . $name . '.' . $ext;
    }

    /** Delete a previously stored upload (path relative to /uploads). */
    public static function delete(?string $relative): void
    {
        if ($relative && preg_match('#^(logos|avatars)/[a-f0-9]{32}\.(png|jpg|webp|gif)$#', $relative)) {
            @unlink(ROOT_DIR . '/uploads/' . $relative);
        }
    }

    /** Was a file actually chosen in this form field? */
    public static function present(string $field): bool
    {
        return isset($_FILES[$field]) && is_array($_FILES[$field]) && (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    // -----------------------------------------------------------------

    private static function sniff(string $path): ?string
    {
        $mime = null;
        if (class_exists('finfo')) {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;
        } else {
            $info = @getimagesize($path);
            $mime = $info['mime'] ?? null;
        }
        return isset(self::TYPES[$mime]) ? $mime : null;
    }

    private static function dir(string $folder): string
    {
        $dir = ROOT_DIR . '/uploads/' . $folder;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new InvalidArgumentException('The /uploads folder is not writable. Set its permissions to 755.');
        }
        return $dir;
    }

    /**
     * Re-encode (and resize) with GD. Returns [bytes, ext] or null when GD
     * cannot handle the type (the validated original is stored instead).
     */
    private static function reencode(string $tmp, string $mime, int $w, int $h, int $maxW, int $maxH, bool $square): ?array
    {
        $loader = ['image/png' => 'imagecreatefrompng', 'image/jpeg' => 'imagecreatefromjpeg', 'image/webp' => 'imagecreatefromwebp', 'image/gif' => 'imagecreatefromgif'][$mime];
        if (!function_exists($loader) || !function_exists('imagecreatetruecolor')) {
            return null;
        }
        $src = @$loader($tmp);
        if (!$src) {
            throw new InvalidArgumentException('The image file appears to be damaged.');
        }

        // Source crop (square = centered).
        [$sx, $sy, $sw, $sh] = [0, 0, $w, $h];
        if ($square) {
            $side = min($w, $h);
            [$sx, $sy, $sw, $sh] = [intdiv($w - $side, 2), intdiv($h - $side, 2), $side, $side];
        }
        $scale = min(1, $maxW / $sw, $maxH / $sh);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));

        $dst = imagecreatetruecolor($dw, $dh);
        $keepAlpha = $mime !== 'image/jpeg';
        if ($keepAlpha) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        }
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $dw, $dh, $sw, $sh);

        ob_start();
        if ($mime === 'image/jpeg') {
            imagejpeg($dst, null, 88);
            $ext = 'jpg';
        } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
            imagewebp($dst, null, 90);
            $ext = 'webp';
        } else {
            imagepng($dst, null, 6); // PNG and GIF (GIF becomes a static PNG)
            $ext = 'png';
        }
        $data = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return $data === '' ? null : [$data, $ext];
    }
}
