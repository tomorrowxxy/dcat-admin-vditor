<?php

return [
    '1.0.0' => [
        'Initialize Vditor 4.0.1 Markdown editor extension for Dcat Admin.',
    ],
    '1.0.1' => [
        'Fix Layer modal fullscreen/image preview z-index, extensionless pasted screenshots, reverse-proxy relative upload URLs, linkToImgUrl chainable API & sync, and submit guard while uploading.',
    ],
    '1.1.0' => [
        'Add previewDevice/previewMode/contentTheme APIs, optional built-in SSRF-hardened remote/Base64 image transfer (enableLinkToImg), and reusable lazy-rendering VditorPreview Widget.',
    ],
    '1.1.1' => [
        'Harden RemoteImageFetcher against SSRF/proxy/URL-parser/Base64-OOM/DOM-XSS bypasses, separate HMAC payload for linkToImgUrl, hook linkToImgFormat for Vditor 4.0.1 error notifications & URL validation, and fix previewDevice/dark-mode-wechat/Modal edge cases.',
    ],
];
