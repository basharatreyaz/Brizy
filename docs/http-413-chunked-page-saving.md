# HTTP 413: chunked page-save transport (experimental)

**Scope:** Brizy WordPress editor page saving only. This does not change global-block, project, saved-layout or media upload endpoints.

## Design

- Existing `updatePage()` request format is preserved for encoded payloads up to 2 MiB.
- Larger form-encoded payloads are divided into 512 KiB ASCII segments, each sent via a separate authenticated `brizy_update_item_chunk` WordPress AJAX action.
- Each upload uses a cryptographically random 128-bit ID. PHP scopes temporary files to the current authenticated user, page ID and upload ID.
- Chunks are stored in WordPress' temporary directory, under a randomly named subdirectory. Missing, oversized, invalid or inconsistent chunks are rejected. Expired files are cleaned opportunistically.
- After all segments are acknowledged, a small `brizy_update_item` request reconstructs the original form fields and runs the **existing** page-save handler. The handler's nonce, editor version, post permission, compilation and data-version checks remain in place.
- Temporary files are removed before invoking the existing page-save logic. Failed transfers may leave files for up to one hour.

## Limits

- Threshold: encoded payload greater than 2 MiB.
- Segment size: 512 KiB before the second form-encoding pass.
- Maximum chunks: 64 (32 MiB of initial form-encoded payload).
- An intermediate ModSecurity request-body limit must accommodate each encoded segment and request overhead. This is not a solution for gateways with extremely low per-request limits.
- Each chunk may increase in size during the second form-encoding pass, but remains substantially below the cited 4 MiB limit.

## Verification

Run `php tests/chunked-page-upload-test.php` and a PHP syntax check on `editor/api.php`, `editor/chunked-page-upload.php`, and the test file.

Build the editor-client bundle from this fork using the repository's supported Node/toolchain procedure. **The TypeScript edit alone does not update the compiled editor shipped to WordPress users.**

On a staging WordPress site with a 4 MiB ModSecurity request-body limit, validate:

1. A page with a 4.5 MiB original `admin-ajax.php` save request saves without a 413.
2. Ordinary small-page saves still use the original endpoint directly.
3. Autosave, publish, draft, revisions, popup/template updates and page version conflict handling.
4. A failed chunk, repeated chunk, expired upload and failed commit never produce a partial page save.
5. Concurrent saves from two editors, WordPress nonce expiry, user logout, and changes in post editing permissions.
6. Confirm cleanup and filesystem permissions in the deployment's actual temporary directory.
7. Browser compatibility and build/type checks for the production editor bundle.

## Important caveats

This is a transport prototype, **not a production-certified fix**. It has not been validated on the customer's installation or integrated into a distributed hosting environment. The temporary directory must be shared by all PHP workers handling the same upload (sticky routing or shared storage), and usable for writes. On multi-server setups with isolated temporary filesystems, the final request could reach a different server and fail. Compression and delta-based page updates are separate future optimisations.

No changes to the upstream `ThemeFuse/Brizy` repository are required or requested.
