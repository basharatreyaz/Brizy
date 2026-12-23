<?php
/**
 * Standalone transport regression test. Run:
 *   php tests/chunked-page-upload-test.php
 *
 * Tests transport reassembly without loading WordPress. For production,
 * also exercise autosave, publish, revisions and concurrent editors.
 */
function trailingslashit($value) { return rtrim($value, '/\\') . '/'; }
function get_temp_dir() { return sys_get_temp_dir() . '/'; }
function wp_salt($purpose) { return 'test-secret-' . $purpose; }
function get_current_user_id() { return $GLOBALS['test_user']; }

require_once __DIR__ . '/../editor/chunked-page-upload.php';

function verify($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fails($callback, $message)
{
    try {
        $callback();
    } catch (InvalidArgumentException $e) {
        return;
    }

    throw new RuntimeException($message);
}

$GLOBALS['test_user'] = 12345;
$uploadId = bin2hex(random_bytes(16));
$postId = 56789;
$pageData = array(
    'id' => (string) $postId,
    'status' => 'publish',
    'data' => json_encode(array('text' => str_repeat('A+B\\\"☃', 100000))),
    'dataVersion' => '3',
    'compiled' => json_encode(array('blocks' => array())),
    'dependencies' => '[]',
    'is_autosave' => '0'
);
$encoded = http_build_query($pageData);
$size = Brizy_Editor_Chunked_Page_Upload::CHUNK_BYTES;
$chunks = str_split($encoded, $size);
verify(count($chunks) > 1, 'Expected a multi-part request');

try {
    foreach ($chunks as $index => $chunk) {
        Brizy_Editor_Chunked_Page_Upload::store(
            $uploadId, $postId, $index, count($chunks), $chunk
        );
    }

    $actual = Brizy_Editor_Chunked_Page_Upload::restore(
        $uploadId, $postId, strlen($encoded)
    );
    verify($actual === $pageData, 'Page fields differ after round-trip');

    fails(function () use ($uploadId, $postId, $encoded) {
        Brizy_Editor_Chunked_Page_Upload::restore(
            $uploadId, $postId, strlen($encoded) - 1
        );
    }, 'Mismatched length was accepted');

    fails(function () use ($uploadId, $postId) {
        Brizy_Editor_Chunked_Page_Upload::store(
            $uploadId, $postId, -1, 2, 'oops'
        );
    }, 'Negative chunk index was accepted');

    $GLOBALS['test_user'] = 54321;
    fails(function () use ($uploadId, $postId, $encoded) {
        Brizy_Editor_Chunked_Page_Upload::restore(
            $uploadId, $postId, strlen($encoded)
        );
    }, 'A different user accessed uploaded chunks');
    $GLOBALS['test_user'] = 12345;

    Brizy_Editor_Chunked_Page_Upload::clear($uploadId, $postId);
    fails(function () use ($uploadId, $postId, $encoded) {
        Brizy_Editor_Chunked_Page_Upload::restore(
            $uploadId, $postId, strlen($encoded)
        );
    }, 'Cleared upload could still be restored');

    echo "Chunked page upload tests passed.\n";
} finally {
    $GLOBALS['test_user'] = 12345;
    Brizy_Editor_Chunked_Page_Upload::clear($uploadId, $postId);
}
