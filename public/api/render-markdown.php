<?php
require_once __DIR__ . '/../includes/documents.php';
require_once __DIR__ . '/../includes/markdown_render.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('POST');
    docsRequireApiAuth();
    $in = docsRequestInput();
    $bodyMd = $in['body_md'] ?? '';
    if (!is_string($bodyMd)) {
        throw new DocsValidationException('body_md must be a string.', 'validation.invalid_body');
    }
    if (strlen($bodyMd) > DOCS_MAX_BODY_BYTES) {
        throw new DocsValidationException('body_md is too large.', 'validation.body_too_large');
    }
    $mode = ($in['mode'] ?? 'admin') === 'public' ? 'public' : 'admin';
    $opts = ['mode' => $mode, 'id_prefix' => 'h-'];
    $payload = ['html' => docsRenderMarkdown($bodyMd, $opts)];
    if (filter_var($in['collect_toc'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        $payload['toc'] = docsExtractMarkdownToc($bodyMd, $opts);
    }
    docsApiSuccess($payload);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
