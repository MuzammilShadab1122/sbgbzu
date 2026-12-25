<?php
/**
 * SBG BZU media storage.
 *
 * Public website images are stored in the private S3 bucket under website/public/images/.
 * CloudFront uses Origin Path /website and OAC, so browser URLs omit that prefix.
 * Database values remain relative paths (for example public/images/uploads/file.jpg).
 */

if (!defined('SBG_MEDIA_BUCKET')) {
    define('SBG_MEDIA_BUCKET', getenv('SBG_MEDIA_BUCKET') ?: 'sbgbzu-static-assets-2026-897656');
}
if (!defined('SBG_MEDIA_CDN')) {
    define('SBG_MEDIA_CDN', rtrim(getenv('SBG_MEDIA_CDN') ?: 'https://d2vlq4pe1g2xnk.cloudfront.net', '/'));
}
if (!defined('SBG_MEDIA_REGION')) {
    define('SBG_MEDIA_REGION', getenv('AWS_REGION') ?: 'ap-south-1');
}

if (!function_exists('sbg_media_url')) {
    function sbg_media_url($path): string
    {
        $path = trim((string) $path);
        if ($path === '') return '';
        if (preg_match('~^(https?:)?//|^(data:|blob:|#)~i', $path)) return $path;

        $relative = ltrim(str_replace('\\', '/', $path), '/');
        if (strpos($relative, 'public/images/') !== 0) return $path;

        $encoded = implode('/', array_map('rawurlencode', explode('/', $relative)));
        return SBG_MEDIA_CDN . '/' . $encoded;
    }
}

if (!function_exists('sbg_upload_image_file')) {
    /**
     * Upload one original image to S3 without resizing or recompressing it.
     * Returns the relative database path, or null when no file was selected.
     */
    function sbg_upload_image_file(array $file, string $directory): ?string
    {
        if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) return null;
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Image upload failed (PHP upload error ' . (int) $file['error'] . ').');
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException('The uploaded image could not be verified.');
        }
        if ((int) ($file['size'] ?? 0) > 12 * 1024 * 1024) {
            throw new RuntimeException('Each image must be 12 MB or smaller.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmp);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        if (!isset($extensions[$mime]) || !@getimagesize($tmp)) {
            throw new RuntimeException('Only valid JPG, PNG, WEBP, or GIF images are allowed.');
        }

        $directory = trim(str_replace('\\', '/', $directory), '/') . '/';
        if (strpos($directory, 'public/images/') !== 0 || strpos($directory, '..') !== false) {
            throw new RuntimeException('Invalid image destination.');
        }

        $relativePath = $directory . bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
        $key = 'website/' . $relativePath;
        $destination = 's3://' . SBG_MEDIA_BUCKET . '/' . $key;

        $command = ['aws', 's3', 'cp', $tmp, $destination, '--region', SBG_MEDIA_REGION, '--only-show-errors'];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the AWS CLI. Check that AWS CLI is installed for PHP-FPM.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status = proc_close($process);

        if ($status !== 0) {
            error_log('SBG S3 image upload failed: ' . trim((string) $stderr . ' ' . (string) $stdout));
            throw new RuntimeException('Could not save the image to S3. Check the EC2 role permissions and try again.');
        }

        return $relativePath;
    }
}

if (!function_exists('sbg_upload_image_list')) {
    /** Upload a standard PHP multiple-file input and return its relative paths. */
    function sbg_upload_image_list(string $field, string $directory): array
    {
        if (empty($_FILES[$field]) || !isset($_FILES[$field]['name']) || !is_array($_FILES[$field]['name'])) {
            return [];
        }

        $paths = [];
        $count = count($_FILES[$field]['name']);
        for ($i = 0; $i < $count; $i++) {
            $file = [
                'name' => $_FILES[$field]['name'][$i] ?? '',
                'type' => $_FILES[$field]['type'][$i] ?? '',
                'tmp_name' => $_FILES[$field]['tmp_name'][$i] ?? '',
                'error' => $_FILES[$field]['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                'size' => $_FILES[$field]['size'][$i] ?? 0,
            ];
            $path = sbg_upload_image_file($file, $directory);
            if ($path !== null) $paths[] = $path;
        }
        return $paths;
    }
}
