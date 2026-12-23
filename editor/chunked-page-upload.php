<?php

/**
 * Temporary, authenticated transport for large Brizy editor saves.
 *
 * Every chunk is scoped to the current WordPress user, post and random upload ID.
 * Data is stored outside the web root in WordPress' private temporary directory.
 * No page data is changed until the usual update_item() handler runs.
 */
class Brizy_Editor_Chunked_Page_Upload
{
    const CHUNK_BYTES = 524288;
    const MAX_CHUNKS = 64;
    const EXPIRY_SECONDS = 3600;

    private static function directory()
    {
        $path = trailingslashit(get_temp_dir()) . 'brizy-page-chunks-' .
            substr(hash('sha256', wp_salt('auth')), 0, 16);

        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Unable to create the temporary editor upload directory.');
        }

        return $path;
    }

    private static function basePath($uploadId, $postId)
    {
        if (!is_string($uploadId) || !preg_match('/^[a-f0-9]{32}$/D', $uploadId)) {
            throw new InvalidArgumentException('Invalid editor upload identifier.');
        }

        $postId = (int) $postId;
        if ($postId <= 0) {
            throw new InvalidArgumentException('Invalid editor post identifier.');
        }

        return self::directory() . '/' . get_current_user_id() . '-' . $postId . '-' . $uploadId;
    }

    public static function store($uploadId, $postId, $part, $total, $chunk)
    {
        $part = filter_var($part, FILTER_VALIDATE_INT);
        $total = filter_var($total, FILTER_VALIDATE_INT);

        if ($part === false || $total === false ||
            $total < 1 || $total > self::MAX_CHUNKS ||
            $part < 0 || $part >= $total) {
            throw new InvalidArgumentException('Invalid editor upload chunk index.');
        }

        if (!is_string($chunk) || strlen($chunk) < 1 || strlen($chunk) > self::CHUNK_BYTES) {
            throw new InvalidArgumentException('Invalid editor upload chunk size.');
        }

        $base = self::basePath($uploadId, $postId);
        self::cleanupExpired();
        $manifest = $base . '.meta';

        if (is_file($manifest)) {
            if (trim((string) file_get_contents($manifest)) !== (string) $total) {
                throw new InvalidArgumentException('Editor upload chunk count changed.');
            }
        } elseif (file_put_contents($manifest, (string) $total, LOCK_EX) === false) {
            throw new RuntimeException('Unable to initialise the temporary editor upload.');
        }

        $path = $base . '.' . $part . '.part';
        if (file_put_contents($path, $chunk, LOCK_EX) !== strlen($chunk)) {
            throw new RuntimeException('Unable to store editor upload chunk.');
        }
    }

    public static function restore($uploadId, $postId, $expectedLength)
    {
        $expectedLength = filter_var($expectedLength, FILTER_VALIDATE_INT);
        if ($expectedLength === false || $expectedLength < 1 ||
            $expectedLength > self::MAX_CHUNKS * self::CHUNK_BYTES) {
            throw new InvalidArgumentException('Invalid editor upload payload length.');
        }

        $base = self::basePath($uploadId, $postId);
        $manifest = $base . '.meta';
        if (!is_file($manifest)) {
            throw new InvalidArgumentException('Editor upload has expired or is incomplete.');
        }

        $total = filter_var(trim((string) file_get_contents($manifest)), FILTER_VALIDATE_INT);
        if ($total === false || $total < 1 || $total > self::MAX_CHUNKS) {
            throw new InvalidArgumentException('Invalid editor upload manifest.');
        }

        $payload = '';
        for ($part = 0; $part < $total; $part++) {
            $path = $base . '.' . $part . '.part';
            if (!is_file($path)) {
                throw new InvalidArgumentException('Editor upload is missing a chunk.');
            }

            $chunk = file_get_contents($path);
            if ($chunk === false || strlen($chunk) < 1 ||
                strlen($chunk) > self::CHUNK_BYTES ||
                ($part < $total - 1 && strlen($chunk) !== self::CHUNK_BYTES)) {
                throw new InvalidArgumentException('Editor upload contains an invalid chunk.');
            }

            $payload .= $chunk;
            if (strlen($payload) > $expectedLength) {
                throw new InvalidArgumentException('Editor upload exceeds its declared length.');
            }
        }

        if (strlen($payload) !== $expectedLength) {
            throw new InvalidArgumentException('Editor upload length mismatch.');
        }

        parse_str($payload, $params);
        foreach (array('id', 'status', 'data', 'dataVersion', 'is_autosave') as $key) {
            if (!isset($params[$key]) || !is_string($params[$key])) {
                throw new InvalidArgumentException('Editor upload is missing required data.');
            }
        }

        if ((int) $params['id'] !== (int) $postId) {
            throw new InvalidArgumentException('Editor upload is for a different post.');
        }

        $allowed = array_flip(array(
            'id', 'status', 'data', 'dataVersion', 'is_autosave',
            'compiled', 'dependencies', 'template'
        ));

        // Never permit a reconstructed payload to override action, nonce or version.
        return array_intersect_key($params, $allowed);
    }

    public static function clear($uploadId, $postId)
    {
        $base = self::basePath($uploadId, $postId);
        foreach (glob($base . '.*.part') ?: array() as $file) {
            @unlink($file);
        }
        @unlink($base . '.meta');
    }

    private static function cleanupExpired()
    {
        foreach (glob(self::directory() . '/*') ?: array() as $file) {
            if (is_file($file) && filemtime($file) < time() - self::EXPIRY_SECONDS) {
                @unlink($file);
            }
        }
    }
}
