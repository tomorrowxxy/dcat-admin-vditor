(function (window, document) {
    'use strict';

    if (window.DcatVditor && window.DcatVditor.__initialized) {
        return;
    }

    var instances = [];
    var previewInstances = [];
    var globalEventsBound = false;

    function isDarkMode() {
        if (document.body) {
            return document.body.classList.contains('dark-mode');
        }
        return Boolean(window.Dcat && window.Dcat.config && window.Dcat.config.dark_mode);
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function getCsrfToken() {
        if (window.Dcat && window.Dcat.token) {
            return window.Dcat.token;
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    function clonePlainObject(obj) {
        if (!obj || typeof obj !== 'object') {
            return {};
        }
        try {
            return JSON.parse(JSON.stringify(obj));
        } catch (e) {
            return {};
        }
    }

    function sanitizeClientFilename(name) {
        return String(name || '')
            .replace(/[\x00-\x1F\x7F<>"'\\`\[\]()#]/g, '')
            .replace(/\s+/g, '-')
            .trim() || 'file';
    }

    function resolveContentThemePath(options) {
        if (options && options.preview && options.preview.theme && options.preview.theme.path) {
            return options.preview.theme.path;
        }
        if (options && options.cdn) {
            return String(options.cdn).replace(/\/+$/, '') + '/dist/css/content-theme';
        }
        return undefined;
    }

    function notifyError(vditor, message) {
        var plain = String(message || '');
        if (vditor && typeof vditor.tip === 'function') {
            vditor.tip(escapeHtml(plain), 5000);
        }
        if (window.Dcat && typeof window.Dcat.error === 'function') {
            window.Dcat.error(plain);
        }
    }

    function parseUploadErrorMessage(responseText, i18n) {
        i18n = i18n || {};
        var fallback = i18n.uploadError || 'Upload failed';
        if (!responseText) {
            return fallback;
        }
        try {
            var parsed = JSON.parse(responseText);
            if (parsed && typeof parsed === 'object') {
                if (parsed.msg) {
                    return String(parsed.msg);
                }
                if (parsed.message) {
                    if (/csrf|token mismatch/i.test(String(parsed.message))) {
                        return i18n.sessionExpired || String(parsed.message);
                    }
                    return String(parsed.message);
                }
            }
        } catch (e) {
            if (/419|csrf|token/i.test(responseText)) {
                return i18n.sessionExpired || fallback;
            }
            if (/413|too large/i.test(responseText)) {
                return i18n.fileTooLarge || fallback;
            }
        }
        return fallback;
    }

    function applyThemeToEditor(entry, dark) {
        if (!entry || entry.themeMode !== 'auto' || !entry.ready || !entry.vditor) {
            return;
        }
        try {
            entry.vditor.setTheme(
                dark ? 'dark' : 'classic',
                dark ? 'dark' : 'light',
                dark ? 'github-dark' : 'github',
                resolveContentThemePath(entry.options)
            );
        } catch (e) {
            // 忽略实例已被卸载时的偶发异常
        }
    }

    function renderPreviewEntry(entry, dark) {
        if (!entry || !entry.target || !window.Vditor || typeof window.Vditor.preview !== 'function') {
            return;
        }
        var opts = clonePlainObject(entry.options);
        if (entry.themeMode === 'auto') {
            opts.mode = dark ? 'dark' : 'light';
            opts.hljs = opts.hljs || {};
            opts.hljs.style = dark ? 'github-dark' : 'github';
            opts.theme = opts.theme || {};
            opts.theme.current = dark ? 'dark' : 'light';
        }
        opts.markdown = opts.markdown || {};
        if (typeof opts.markdown.sanitize === 'undefined') {
            opts.markdown.sanitize = true;
        }
        try {
            window.Vditor.preview(entry.target, entry.markdown, opts);
        } catch (e) {
            // 防止异常阻断页面渲染
        }
    }

    function destroyEntry(entry) {
        if (!entry || entry.destroyed) {
            return;
        }
        entry.destroyed = true;

        if (entry.form && entry.onSubmitCapture) {
            entry.form.removeEventListener('submit', entry.onSubmitCapture, true);
        }

        if (window.jQuery && entry.modalEl && entry.onModalShown) {
            window.jQuery(entry.modalEl).off('shown.bs.modal', entry.onModalShown);
        }

        if (entry.vditor && typeof entry.vditor.destroy === 'function') {
            try {
                entry.vditor.destroy();
            } catch (e) {
                // 忽略 Vditor 销毁时可能抛出的 DOM 缺失异常
            }
        }

        if (entry.wrapper && entry.wrapper._dcatVditor === entry.vditor) {
            delete entry.wrapper._dcatVditor;
        }
    }

    function cleanupDetached(container) {
        var remaining = [];
        for (var i = 0; i < instances.length; i++) {
            var entry = instances[i];
            var shouldDestroy = !entry.wrapper
                || !document.body.contains(entry.wrapper)
                || (container && container.contains(entry.wrapper));
            if (shouldDestroy) {
                destroyEntry(entry);
            } else {
                remaining.push(entry);
            }
        }
        instances = remaining;

        var remainingPreviews = [];
        for (var j = 0; j < previewInstances.length; j++) {
            var p = previewInstances[j];
            var removePreview = !p.wrapper
                || !document.body.contains(p.wrapper)
                || (container && container.contains(p.wrapper));
            if (!removePreview) {
                remainingPreviews.push(p);
            }
        }
        previewInstances = remainingPreviews;
    }

    function syncAllThemes(dark) {
        cleanupDetached();
        for (var i = 0; i < instances.length; i++) {
            applyThemeToEditor(instances[i], dark);
        }
        for (var j = 0; j < previewInstances.length; j++) {
            if (previewInstances[j].themeMode === 'auto') {
                renderPreviewEntry(previewInstances[j], dark);
            }
        }
    }

    function triggerResize() {
        try {
            if (typeof window.Event === 'function') {
                window.dispatchEvent(new window.Event('resize'));
            }
        } catch (e) {
            // 兼容旧浏览器
        }
    }

    function bindGlobalEvents() {
        if (globalEventsBound || !window.jQuery) {
            return;
        }
        globalEventsBound = true;

        var $doc = window.jQuery(document);

        // PJAX 局部替换容器前销毁旧实例，避免内存泄漏与事件残留
        $doc.on('pjax:beforeReplace.dcatVditor', function (event) {
            cleanupDetached(event && event.target ? event.target : null);
        });

        // 监听 Dcat Admin 暗黑模式动态切换事件
        $doc.on('dark-mode.shown.dcatVditor', function () {
            syncAllThemes(true);
        });
        $doc.on('dark-mode.hide.dcatVditor', function () {
            syncAllThemes(false);
        });

        // Bootstrap Tab 切换后重新触发尺寸布局
        $doc.on('shown.bs.tab.dcatVditor', function () {
            triggerResize();
        });
    }

    function mount(wrapperEl, config) {
        if (!wrapperEl || !window.Vditor) {
            return null;
        }

        bindGlobalEvents();
        cleanupDetached();

        // 若同一容器已有实例，先安全销毁再重建
        if (wrapperEl._dcatVditor) {
            for (var k = 0; k < instances.length; k++) {
                if (instances[k].wrapper === wrapperEl) {
                    destroyEntry(instances[k]);
                    instances.splice(k, 1);
                    break;
                }
            }
        }

        config = config || {};
        var containerEl = wrapperEl.querySelector('.dcat-vditor-container');
        var textareaEl = wrapperEl.querySelector('.dcat-vditor-textarea');
        if (!containerEl || !textareaEl) {
            return null;
        }

        var options = clonePlainObject(config.options || {});
        var themeMode = config.themeMode || 'auto';
        var readOnly = Boolean(config.readOnly);
        var disabled = Boolean(config.disabled);
        var i18n = config.i18n || {};
        var initialValue = textareaEl.value || '';

        options.value = initialValue;

        // 主题自动跟随 Dcat Admin 暗黑模式
        if (themeMode === 'auto') {
            var dark = isDarkMode();
            options.theme = dark ? 'dark' : 'classic';
            options.preview = options.preview || {};
            options.preview.theme = options.preview.theme || {};
            options.preview.theme.current = dark ? 'dark' : 'light';
            options.preview.hljs = options.preview.hljs || {};
            options.preview.hljs.style = dark ? 'github-dark' : 'github';
        }

        // 防止用户启用 cache 但未指定 cache.id 导致 Vditor 4.x 抛异常
        options.cache = options.cache || { enable: false };
        if (options.cache.enable && !options.cache.id) {
            options.cache.id = 'dcat-vditor:' + window.location.pathname + ':' + (textareaEl.name || wrapperEl.id || 'field');
        }

        // 强制保持 XSS 过滤默认开启
        options.preview = options.preview || {};
        options.preview.markdown = options.preview.markdown || {};
        if (typeof options.preview.markdown.sanitize === 'undefined') {
            options.preview.markdown.sanitize = true;
        }

        var entry = {
            wrapper: wrapperEl,
            container: containerEl,
            textarea: textareaEl,
            form: wrapperEl.closest ? wrapperEl.closest('form') : null,
            modalEl: wrapperEl.closest ? wrapperEl.closest('.modal') : null,
            options: options,
            themeMode: themeMode,
            vditor: null,
            ready: false,
            destroyed: false,
            onSubmitCapture: null,
            onModalShown: null
        };

        // 注入安全的上传请求头、中文友好文件名处理与统一错误提示
        if (options.upload && options.upload.url) {
            options.upload.headers = options.upload.headers || {};
            var token = getCsrfToken();
            if (token && !options.upload.headers['X-CSRF-TOKEN']) {
                options.upload.headers['X-CSRF-TOKEN'] = token;
            }
            if (!options.upload.headers['X-Requested-With']) {
                options.upload.headers['X-Requested-With'] = 'XMLHttpRequest';
            }

            options.upload.filename = sanitizeClientFilename;

            var userError = options.upload.error;
            options.upload.error = function (responseText) {
                var msg = parseUploadErrorMessage(responseText, i18n);
                notifyError(entry.vditor, msg);
                if (typeof userError === 'function') {
                    userError(responseText);
                }
            };
        }

        function syncToTextarea(val) {
            if (typeof val === 'string') {
                textareaEl.value = val;
                return;
            }
            if (entry.ready && entry.vditor && typeof entry.vditor.getValue === 'function') {
                try {
                    textareaEl.value = entry.vditor.getValue();
                } catch (e) {
                    // 忽略异常
                }
            }
        }

        var userInput = options.input;
        options.input = function (value) {
            syncToTextarea(value);
            if (typeof userInput === 'function') {
                userInput(value);
            }
        };

        var userBlur = options.blur;
        options.blur = function (value) {
            syncToTextarea(value);
            if (typeof userBlur === 'function') {
                userBlur(value);
            }
        };

        var readyStateApplied = false;
        function applyReadyState() {
            if (!entry.ready || !entry.vditor || readyStateApplied) {
                return;
            }
            readyStateApplied = true;
            if (readOnly || disabled) {
                try {
                    entry.vditor.disabled();
                } catch (e) {
                    // 忽略异常
                }
            }
            if (themeMode === 'auto') {
                applyThemeToEditor(entry, isDarkMode());
            }
            syncToTextarea();
            if (typeof userAfter === 'function') {
                userAfter();
            }
        }

        var userAfter = options.after;
        options.after = function () {
            entry.ready = true;
            applyReadyState();
        };

        entry.vditor = new window.Vditor(containerEl, options);
        wrapperEl._dcatVditor = entry.vditor;
        applyReadyState();

        // 捕获阶段监听 form submit，确保在 Dcat ajaxSubmit 序列化字段前完成最新内容同步
        if (entry.form) {
            entry.onSubmitCapture = function () {
                syncToTextarea();
            };
            entry.form.addEventListener('submit', entry.onSubmitCapture, true);
        }

        // Modal 弹窗完全展开后触发布局重绘
        if (window.jQuery && entry.modalEl) {
            entry.onModalShown = function () {
                triggerResize();
            };
            window.jQuery(entry.modalEl).on('shown.bs.modal', entry.onModalShown);
        }

        instances.push(entry);

        return entry.vditor;
    }

    function preview(wrapperEl, config) {
        if (!wrapperEl || !window.Vditor || typeof window.Vditor.preview !== 'function') {
            return;
        }

        bindGlobalEvents();
        cleanupDetached();

        var targetEl = wrapperEl.querySelector('.dcat-vditor-preview-render');
        var sourceEl = wrapperEl.querySelector('.dcat-vditor-preview-source');
        if (!targetEl || !sourceEl) {
            return;
        }

        if (!config && typeof wrapperEl.getAttribute === 'function') {
            var rawConfig = wrapperEl.getAttribute('data-vditor-config');
            if (rawConfig) {
                try {
                    config = JSON.parse(rawConfig);
                } catch (e) {
                    config = {};
                }
            }
        }

        config = config || {};
        var entry = {
            wrapper: wrapperEl,
            target: targetEl,
            markdown: sourceEl.value || '',
            options: clonePlainObject(config.options || {}),
            themeMode: config.themeMode || 'auto'
        };

        renderPreviewEntry(entry, isDarkMode());
        previewInstances.push(entry);
    }

    window.DcatVditor = {
        __initialized: true,
        mount: mount,
        preview: preview,
        cleanup: cleanupDetached,
        syncThemes: syncAllThemes,
        getInstances: function () {
            return instances.slice();
        },
        _internal: {
            sanitizeClientFilename: sanitizeClientFilename,
            parseUploadErrorMessage: parseUploadErrorMessage,
            isDarkMode: isDarkMode
        }
    };
})(window, document);
