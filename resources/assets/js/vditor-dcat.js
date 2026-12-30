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

    function escapeUnsafeHtmlChars(str) {
        return String(str || '')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function isSafeImageResultUrl(url) {
        if (typeof url !== 'string') {
            return false;
        }
        var trimmed = url.trim();
        if (!trimmed || /[\x00-\x1F\x7F<>"'\\]/.test(trimmed)) {
            return false;
        }
        return /^https?:\/\//i.test(trimmed) || (trimmed.indexOf('/') === 0 && trimmed.indexOf('//') !== 0);
    }

    var ALLOWED_PREVIEW_DEVICES = {
        desktop: true,
        tablet: true,
        mobile: true
    };

    function getCsrfToken() {
        if (window.Dcat && window.Dcat.token) {
            return window.Dcat.token;
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    function isSameOriginUrl(targetUrl) {
        if (!targetUrl) {
            return false;
        }
        var urlStr = String(targetUrl).trim();
        if (urlStr.indexOf('/') === 0 && urlStr.indexOf('//') !== 0) {
            return true;
        }
        try {
            var baseHref = (window.location && window.location.href) ? window.location.href : 'http://localhost/';
            var parsed = new window.URL(urlStr, baseHref);
            var currentOrigin = (window.location && window.location.origin) ? window.location.origin : parsed.origin;
            return parsed.origin === currentOrigin;
        } catch (e) {
            return false;
        }
    }

    /**
     * 递归浅/深拷贝配置对象：普通对象与数组递归拷贝，保留函数引用与原始值。
     */
    function cloneOptions(value) {
        if (value === null || typeof value !== 'object') {
            return value;
        }
        if (Array.isArray(value)) {
            var arr = [];
            for (var i = 0; i < value.length; i++) {
                arr.push(cloneOptions(value[i]));
            }
            return arr;
        }
        var proto = Object.getPrototypeOf(value);
        if (proto !== Object.prototype && proto !== null) {
            return value;
        }
        var copy = {};
        var keys = Object.keys(value);
        for (var j = 0; j < keys.length; j++) {
            copy[keys[j]] = cloneOptions(value[keys[j]]);
        }
        return copy;
    }

    function sanitizeClientFilename(name) {
        return String(name || '')
            .replace(/[\x00-\x1F\x7F<>"'\\`\[\]()#]/g, '')
            .trim()
            .replace(/\s+/g, '-') || 'file';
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

    var MIME_EXT_MAP = {
        'image/jpeg': '.jpg',
        'image/pjpeg': '.jpg',
        'image/png': '.png',
        'image/gif': '.gif',
        'image/webp': '.webp',
        'image/bmp': '.bmp',
        'image/x-ms-bmp': '.bmp',
        'image/x-windows-bmp': '.bmp',
        'image/x-icon': '.ico',
        'image/vnd.microsoft.icon': '.ico',
        'image/avif': '.avif',
        'image/svg+xml': '.svg'
    };

    function inferExtFromMime(mime) {
        if (!mime) {
            return '';
        }
        var key = String(mime).split(';')[0].trim().toLowerCase();
        return MIME_EXT_MAP[key] || '';
    }

    /**
     * 为剪贴板无后缀截图（如 blob / image）按 MIME 自动补齐扩展名，
     * 同时兼容 Vditor 4.0.1 内置 validateFile 的后缀比对与图片语法插入。
     */
    function normalizeExtensionlessFiles(files) {
        if (!files || !files.length) {
            return files;
        }
        var normalized = [];
        for (var i = 0; i < files.length; i++) {
            var file = files[i];
            if (!file) {
                continue;
            }
            var rawName = String(file.name || '');
            var dotIdx = rawName.lastIndexOf('.');
            var hasExt = dotIdx > 0 && dotIdx < rawName.length - 1;
            var inferredExt = hasExt ? '' : inferExtFromMime(file.type);

            if (!hasExt && inferredExt && typeof window.File === 'function') {
                try {
                    var base = rawName.replace(/\.+$/, '') || 'image';
                    file = new window.File([file], base + inferredExt, {
                        type: file.type || '',
                        lastModified: file.lastModified || Date.now()
                    });
                } catch (e) {
                    // 兼容不支持 File 构造函数的环境
                }
            }
            normalized.push(file);
        }
        return normalized;
    }

    function notifyError(vditor, message) {
        var escaped = escapeHtml(String(message || ''));
        if (vditor && typeof vditor.tip === 'function') {
            vditor.tip(escaped, 5000);
        }
        if (window.Dcat && typeof window.Dcat.error === 'function') {
            // Dcat.error 基于 Toastr（默认 escapeHtml: false），传入转义后文本防止 DOM XSS
            window.Dcat.error(escaped);
        }
    }

    function notifyWarning(vditor, message) {
        var escaped = escapeHtml(String(message || ''));
        if (vditor && typeof vditor.tip === 'function') {
            vditor.tip(escaped, 4000);
        }
        if (window.Dcat && typeof window.Dcat.warning === 'function') {
            window.Dcat.warning(escaped);
        } else if (window.Dcat && typeof window.Dcat.error === 'function') {
            window.Dcat.error(escaped);
        }
    }

    function isEditorUploading(entry) {
        if (!entry || !entry.vditor || entry.destroyed) {
            return false;
        }
        try {
            if (typeof entry.vditor.isUploading === 'function') {
                return Boolean(entry.vditor.isUploading());
            }
            return Boolean(
                entry.vditor.vditor
                && entry.vditor.vditor.upload
                && entry.vditor.vditor.upload.isUploading
            );
        } catch (e) {
            return false;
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

    /**
     * 前置校验待上传文件：在 Vditor 4.0.1 内置未转义拼接 File.name 到 innerHTML 之前完成拦截，
     * 防止恶意文件名触发客户端 DOM XSS。
     */
    function validateUploadFilesClient(files, uploadOpts, i18n) {
        if (!files || !files.length) {
            return true;
        }
        i18n = i18n || {};
        var maxBytes = Number(uploadOpts.max) || 0;
        var acceptStr = String(uploadOpts.accept || '').trim();
        var acceptList = acceptStr
            ? acceptStr.split(',').map(function (s) { return s.trim().toLowerCase(); }).filter(Boolean)
            : [];

        for (var i = 0; i < files.length; i++) {
            var file = files[i];
            if (!file) {
                continue;
            }
            var rawName = String(file.name || '');
            var safeName = escapeHtml(rawName || 'file');

            if (maxBytes > 0 && Number(file.size) > maxBytes) {
                var maxMb = Math.round((maxBytes / 1024 / 1024) * 100) / 100;
                return safeName + ': ' + escapeHtml(i18n.fileTooLarge || ('File exceeds ' + maxMb + 'MB'));
            }

            if (acceptList.length > 0) {
                var dotIndex = rawName.lastIndexOf('.');
                var fileExt = (dotIndex > 0 && dotIndex < rawName.length - 1)
                    ? rawName.slice(dotIndex).toLowerCase()
                    : inferExtFromMime(file.type);
                var fileTypeGroup = String(file.type || '').split('/')[0].toLowerCase();

                var matched = acceptList.some(function (rule) {
                    if (rule.indexOf('.') === 0) {
                        return fileExt !== '' && fileExt === rule;
                    }
                    return fileTypeGroup !== '' && fileTypeGroup === rule.split('/')[0];
                });

                if (!matched) {
                    return safeName + ': ' + escapeHtml(i18n.fileTypeNotAllowed || 'File type is not allowed.');
                }
            }
        }

        return true;
    }

    function applyReadOnlyLock(entry) {
        if (!entry || !entry.vditor) {
            return;
        }
        try {
            entry.vditor.disabled();
        } catch (e) {
            // 忽略异常
        }

        // 防止 Vditor 4.0.1 工具栏「预览」开关重新解锁编辑按钮与其它模式编辑区
        try {
            var inner = entry.vditor.vditor;
            if (inner) {
                if (inner.toolbar && inner.toolbar.elements) {
                    var lockBtns = ['preview', 'both', 'edit-mode', 'upload', 'record', 'devtools'];
                    for (var i = 0; i < lockBtns.length; i++) {
                        var btn = inner.toolbar.elements[lockBtns[i]];
                        if (btn && btn.firstElementChild && btn.firstElementChild.classList) {
                            btn.firstElementChild.classList.add('vditor-menu--disabled');
                        }
                    }
                }
                if (inner.ir && inner.ir.element) {
                    inner.ir.element.setAttribute('contenteditable', 'false');
                }
                if (inner.wysiwyg && inner.wysiwyg.element) {
                    inner.wysiwyg.element.setAttribute('contenteditable', 'false');
                }
                if (inner.sv && inner.sv.element) {
                    inner.sv.element.setAttribute('readonly', 'readonly');
                    inner.sv.element.disabled = true;
                }
            }
        } catch (e) {
            // 兼容不同版本内部结构
        }
    }

    function applyThemeToEditor(entry, dark) {
        if (!entry || entry.themeMode !== 'auto' || !entry.ready || !entry.vditor || entry.destroyed) {
            return;
        }
        var contentTheme = entry.explicitContentTheme || (dark ? 'dark' : 'light');
        try {
            entry.vditor.setTheme(
                dark ? 'dark' : 'classic',
                contentTheme,
                dark ? 'github-dark' : 'github',
                resolveContentThemePath(entry.options)
            );
        } catch (e) {
            // 忽略实例已被卸载时的偶发异常
        }
    }

    function isModalVisible(modalEl) {
        if (!modalEl) {
            return true;
        }
        if (typeof window.getComputedStyle === 'function') {
            try {
                var computed = window.getComputedStyle(modalEl);
                if (computed && typeof computed.display === 'string') {
                    return computed.display !== 'none';
                }
            } catch (e) {
                // 回退到 class / inline style 检测
            }
        }
        if (modalEl.classList && modalEl.classList.contains('show')) {
            return true;
        }
        if (modalEl.style && modalEl.style.display && modalEl.style.display !== 'none') {
            return true;
        }
        return false;
    }

    function disconnectPreviewDeviceObserver(entry) {
        if (entry && entry.previewObserver) {
            try {
                entry.previewObserver.disconnect();
            } catch (e) {
                // 忽略异常
            }
            entry.previewObserver = null;
        }
    }

    function unbindPreviewActionListener(entry) {
        if (entry && entry.previewActionEl && entry.onManualPreviewAction) {
            if (typeof entry.previewActionEl.removeEventListener === 'function') {
                entry.previewActionEl.removeEventListener('click', entry.onManualPreviewAction, true);
                entry.previewActionEl.removeEventListener('touchstart', entry.onManualPreviewAction, true);
            }
            entry.previewActionEl = null;
            entry.onManualPreviewAction = null;
        }
    }

    function triggerVditorActionButton(btn) {
        var isIphone = typeof window.navigator === 'object'
            && window.navigator
            && typeof window.navigator.userAgent === 'string'
            && window.navigator.userAgent.indexOf('iPhone') > -1;
        if (isIphone && typeof window.Event === 'function' && typeof btn.dispatchEvent === 'function') {
            try {
                btn.dispatchEvent(new window.Event('touchstart', { bubbles: true, cancelable: true }));
                return true;
            } catch (e) {
                // 回退到 click()
            }
        }
        if (typeof btn.click === 'function') {
            btn.click();
            return true;
        }
        return false;
    }

    /**
     * 当配置了非 desktop 的 previewDevice 时，在 .vditor-preview 首次可见且宽度足够容纳目标设备宽
     * （mobile >= 360px / tablet >= 780px）时自动切换一次设备按钮，
     * 避免 Layer/Bootstrap 弹窗展开动画期间因宽度不足导致 Vditor 回退为 auto 并提前锁死重试。
     */
    function tryApplyPreviewDevice(entry) {
        if (
            !entry
            || entry.destroyed
            || !entry.ready
            || entry.previewDeviceApplied
            || !entry.previewDevice
            || entry.previewDevice === 'desktop'
            || !ALLOWED_PREVIEW_DEVICES[entry.previewDevice]
            || !entry.container
        ) {
            return false;
        }

        var previewEl = entry.container.querySelector('.vditor-preview');
        if (!previewEl || (previewEl.style && previewEl.style.display === 'none')) {
            return false;
        }

        var minRequiredWidth = entry.previewDevice === 'tablet' ? 780 : 360;
        var previewWidth = typeof previewEl.clientWidth === 'number' ? previewEl.clientWidth : 0;
        var parentWidth = (previewEl.parentElement && typeof previewEl.parentElement.clientWidth === 'number')
            ? previewEl.parentElement.clientWidth
            : previewWidth;
        if (previewWidth < minRequiredWidth || parentWidth < minRequiredWidth) {
            return false;
        }

        var btn = entry.container.querySelector('.vditor-preview__action button[data-type="' + entry.previewDevice + '"]');
        if (!btn) {
            return false;
        }

        entry._autoClickingDevice = true;
        var clicked = false;
        try {
            clicked = triggerVditorActionButton(btn);
        } finally {
            entry._autoClickingDevice = false;
        }
        if (!clicked) {
            return false;
        }

        // 若 Vditor 内部因父容器瞬间宽度不足而回退为 width: auto，则保留观察器等待后续重试
        var resetEl = typeof previewEl.querySelector === 'function' ? previewEl.querySelector('.vditor-reset') : null;
        if (resetEl && resetEl.style && resetEl.style.width === 'auto') {
            return false;
        }

        entry.previewDeviceApplied = true;
        disconnectPreviewDeviceObserver(entry);
        unbindPreviewActionListener(entry);
        return true;
    }

    function watchPreviewDevice(entry) {
        if (!entry || !entry.previewDevice || entry.previewDevice === 'desktop' || entry.previewDeviceApplied) {
            return;
        }
        if (tryApplyPreviewDevice(entry)) {
            return;
        }
        if (entry.container) {
            var actionBar = entry.container.querySelector('.vditor-preview__action');
            if (actionBar && typeof actionBar.addEventListener === 'function' && !entry.onManualPreviewAction) {
                entry.previewActionEl = actionBar;
                entry.onManualPreviewAction = function () {
                    if (entry._autoClickingDevice) {
                        return;
                    }
                    entry.previewDeviceApplied = true;
                    disconnectPreviewDeviceObserver(entry);
                    unbindPreviewActionListener(entry);
                };
                actionBar.addEventListener('click', entry.onManualPreviewAction, true);
                actionBar.addEventListener('touchstart', entry.onManualPreviewAction, true);
            }

            if (typeof window.ResizeObserver === 'function') {
                var previewEl = entry.container.querySelector('.vditor-preview');
                if (previewEl) {
                    disconnectPreviewDeviceObserver(entry);
                    entry.previewObserver = new window.ResizeObserver(function () {
                        tryApplyPreviewDevice(entry);
                    });
                    entry.previewObserver.observe(previewEl);
                }
            }
        }
    }

    function applyPreviewThemeClass(wrapperEl, isDark) {
        if (!wrapperEl || !wrapperEl.classList) {
            return;
        }
        if (typeof wrapperEl.classList.remove === 'function') {
            wrapperEl.classList.remove('dcat-vditor-preview--dark');
            wrapperEl.classList.remove('dcat-vditor-preview--classic');
        }
        if (typeof wrapperEl.classList.add === 'function') {
            wrapperEl.classList.add(isDark ? 'dcat-vditor-preview--dark' : 'dcat-vditor-preview--classic');
        }
    }

    function renderPreviewEntry(entry, dark, replaceTarget) {
        if (!entry || !entry.target || !window.Vditor || typeof window.Vditor.preview !== 'function') {
            return;
        }

        // 重渲染时替换干净节点以释放 Vditor.preview 每次绑定的旧 click 监听器
        if (replaceTarget && entry.target.parentNode && typeof document.createElement === 'function') {
            var fresh = document.createElement('div');
            fresh.className = entry.target.className || 'dcat-vditor-preview-render vditor-reset';
            if (typeof entry.target.parentNode.replaceChild === 'function') {
                entry.target.parentNode.replaceChild(fresh, entry.target);
                entry.target = fresh;
            }
        }

        var opts = cloneOptions(entry.options);
        var effectiveDark;
        if (entry.explicitContentTheme === 'dark') {
            effectiveDark = true;
        } else if (
            entry.explicitContentTheme === 'light'
            || entry.explicitContentTheme === 'wechat'
            || entry.explicitContentTheme === 'ant-design'
        ) {
            // 显式浅色内容主题（如 wechat）强制匹配浅色画布，避免暗黑模式下深字配深底不可读
            effectiveDark = false;
        } else {
            effectiveDark = entry.themeMode === 'dark' || (entry.themeMode === 'auto' && dark);
        }
        applyPreviewThemeClass(entry.wrapper, effectiveDark);

        if (entry.themeMode === 'auto') {
            opts.mode = effectiveDark ? 'dark' : 'light';
            opts.hljs = opts.hljs || {};
            opts.hljs.style = effectiveDark ? 'github-dark' : 'github';
            opts.theme = opts.theme || {};
            opts.theme.current = entry.explicitContentTheme || (effectiveDark ? 'dark' : 'light');
        } else if (entry.explicitContentTheme) {
            opts.theme = opts.theme || {};
            opts.theme.current = entry.explicitContentTheme;
        }
        opts.markdown = opts.markdown || {};
        if (typeof opts.markdown.sanitize === 'undefined') {
            opts.markdown.sanitize = true;
        }

        try {
            var maybePromise = window.Vditor.preview(entry.target, entry.markdown, opts);
            if (maybePromise && typeof maybePromise.catch === 'function') {
                maybePromise.catch(function () {
                    // 静默捕获异步渲染异常，避免 UnhandledPromiseRejection
                });
            }
        } catch (e) {
            // 防止异常阻断页面渲染
        }
    }

    function safeDestroyVditor(vditor, containerEl) {
        if (!vditor) {
            return;
        }
        // 全屏态被直接销毁时恢复页面滚动，防止 body.style.overflow 永久锁死
        if (containerEl && containerEl.classList && containerEl.classList.contains('vditor--fullscreen')) {
            if (document.body && document.body.style) {
                document.body.style.overflow = '';
            }
        }
        // 先置 isDestroyed = true，阻断仍在异步加载 i18n/lute 的 Vditor 4.0.1 构造回调继续初始化
        try {
            vditor.isDestroyed = true;
        } catch (e) {
            // 忽略只读属性异常
        }
        if (typeof vditor.destroy === 'function') {
            try {
                vditor.destroy();
            } catch (e) {
                // 异步初始化尚未完成时 this.vditor 可能尚未挂载，忽略空指针异常
            }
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

        if (window.jQuery && entry.form && entry.onPreSerialize) {
            window.jQuery(entry.form).off('form-pre-serialize.dcatVditor', entry.onPreSerialize);
        }

        if (window.jQuery && entry.form && entry.onSubmitValidate) {
            window.jQuery(entry.form).off('form-submit-validate.dcatVditor', entry.onSubmitValidate);
        }

        if (window.jQuery && entry.modalEl && entry.onModalShown) {
            window.jQuery(entry.modalEl).off('shown.bs.modal', entry.onModalShown);
        }

        disconnectPreviewDeviceObserver(entry);
        unbindPreviewActionListener(entry);
        safeDestroyVditor(entry.vditor, entry.container);

        if (entry.wrapper && entry.wrapper._dcatVditor === entry.vditor) {
            delete entry.wrapper._dcatVditor;
        }
    }

    function cleanupDetached(container) {
        var hasValidContainer = Boolean(container && typeof container.contains === 'function');
        var remaining = [];
        for (var i = 0; i < instances.length; i++) {
            var entry = instances[i];
            var shouldDestroy = !entry.wrapper
                || !document.body.contains(entry.wrapper)
                || (hasValidContainer && container.contains(entry.wrapper));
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
                || (hasValidContainer && container.contains(p.wrapper));
            if (removePreview) {
                if (window.jQuery && p.modalEl && p.onModalShown) {
                    window.jQuery(p.modalEl).off('shown.bs.modal.dcatVditorPreview', p.onModalShown);
                    p.onModalShown = null;
                }
            } else {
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
            if (previewInstances[j].themeMode === 'auto' && !previewInstances[j].pendingLazy) {
                renderPreviewEntry(previewInstances[j], dark, true);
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

        // Bootstrap Tab 切换后重新触发尺寸布局与待切换的 previewDevice
        $doc.on('shown.bs.tab.dcatVditor', function () {
            triggerResize();
            for (var i = 0; i < instances.length; i++) {
                tryApplyPreviewDevice(instances[i]);
            }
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

        var options = cloneOptions(config.options || {});
        var themeMode = config.themeMode || 'auto';
        var rawPreviewDevice = String(config.previewDevice || 'desktop');
        var previewDevice = ALLOWED_PREVIEW_DEVICES[rawPreviewDevice] ? rawPreviewDevice : 'desktop';
        var explicitContentTheme = config.explicitContentTheme || null;
        var fetchPayload = config.fetchPayload ? String(config.fetchPayload) : '';
        var readOnly = Boolean(config.readOnly);
        var disabled = Boolean(config.disabled);
        var i18n = config.i18n || {};
        var initialValue = textareaEl.value || '';

        options.value = initialValue;

        // 只读或禁用态直接移除上传配置
        if (readOnly || disabled) {
            delete options.upload;
        }

        // 主题自动跟随 Dcat Admin 暗黑模式（若显式指定 contentTheme 则尊重显式值）
        if (themeMode === 'auto') {
            var dark = isDarkMode();
            options.theme = dark ? 'dark' : 'classic';
            options.preview = options.preview || {};
            options.preview.theme = options.preview.theme || {};
            options.preview.theme.current = explicitContentTheme || (dark ? 'dark' : 'light');
            options.preview.hljs = options.preview.hljs || {};
            options.preview.hljs.style = dark ? 'github-dark' : 'github';
        } else if (explicitContentTheme) {
            options.preview = options.preview || {};
            options.preview.theme = options.preview.theme || {};
            options.preview.theme.current = explicitContentTheme;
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
            previewDevice: previewDevice,
            previewDeviceApplied: false,
            previewObserver: null,
            previewActionEl: null,
            onManualPreviewAction: null,
            _autoClickingDevice: false,
            explicitContentTheme: explicitContentTheme,
            vditor: null,
            ready: false,
            destroyed: false,
            onSubmitCapture: null,
            onPreSerialize: null,
            onSubmitValidate: null,
            onModalShown: null
        };

        function syncToTextarea(val) {
            if (typeof val === 'string') {
                textareaEl.value = val;
                return;
            }
            if (entry.ready && !entry.destroyed && entry.vditor && typeof entry.vditor.getValue === 'function') {
                try {
                    textareaEl.value = entry.vditor.getValue();
                } catch (e) {
                    // 忽略异常
                }
            }
        }

        // 注入安全的同源动态上传请求头、无后缀截图补全、客户端文件名 XSS 前置拦截、外链转存同步与统一错误提示
        if (options.upload && (options.upload.url || options.upload.linkToImgUrl)) {
            var uploadOptsSnapshot = options.upload;
            var uploadSameOrigin = !uploadOptsSnapshot.url || isSameOriginUrl(uploadOptsSnapshot.url);
            var linkToImgSameOrigin = !uploadOptsSnapshot.linkToImgUrl || isSameOriginUrl(uploadOptsSnapshot.linkToImgUrl);
            var sameOrigin = uploadSameOrigin && linkToImgSameOrigin;
            var baseHeaders = cloneOptions(uploadOptsSnapshot.headers || {});
            var userSetHeaders = uploadOptsSnapshot.setHeaders;

            options.upload.setHeaders = function () {
                var dynamicHeaders = cloneOptions(baseHeaders);
                if (typeof userSetHeaders === 'function') {
                    var customHeaders = userSetHeaders();
                    if (customHeaders && typeof customHeaders === 'object') {
                        var cKeys = Object.keys(customHeaders);
                        for (var h = 0; h < cKeys.length; h++) {
                            dynamicHeaders[cKeys[h]] = customHeaders[cKeys[h]];
                        }
                    }
                }
                if (sameOrigin) {
                    var freshToken = getCsrfToken();
                    if (freshToken && !dynamicHeaders['X-CSRF-TOKEN']) {
                        dynamicHeaders['X-CSRF-TOKEN'] = freshToken;
                    }
                    if (!dynamicHeaders['X-Requested-With']) {
                        dynamicHeaders['X-Requested-With'] = 'XMLHttpRequest';
                    }
                    var payloadHeader = fetchPayload || (
                        uploadOptsSnapshot.extraData && uploadOptsSnapshot.extraData._vditor_payload
                            ? String(uploadOptsSnapshot.extraData._vditor_payload)
                            : ''
                    );
                    if (payloadHeader && !dynamicHeaders['X-Vditor-Payload']) {
                        dynamicHeaders['X-Vditor-Payload'] = payloadHeader;
                    }
                }
                return dynamicHeaders;
            };

            if (typeof options.upload.filename !== 'function') {
                options.upload.filename = sanitizeClientFilename;
            }

            var userFileHook = options.upload.file;
            options.upload.file = function (files) {
                var normalizedFiles = normalizeExtensionlessFiles(files);
                if (typeof userFileHook === 'function') {
                    return userFileHook(normalizedFiles);
                }
                return normalizedFiles;
            };

            var userValidate = options.upload.validate;
            options.upload.validate = function (files) {
                var preCheck = validateUploadFilesClient(files, uploadOptsSnapshot, i18n);
                if (typeof preCheck === 'string') {
                    return preCheck;
                }
                if (typeof userValidate === 'function') {
                    return userValidate(files);
                }
                return true;
            };

            var lastWarnedLinkToImgRaw = null;
            function warnLinkToImgFailure(reason, failedUrl, showVditorTip) {
                var safeReason = escapeUnsafeHtmlChars(reason || i18n.linkToImgFailed || 'Failed to fetch remote image.');
                var safeUrl = failedUrl ? escapeUnsafeHtmlChars(failedUrl) : '';
                var notice = safeUrl ? (safeReason + ' (' + safeUrl + ')') : safeReason;
                if (showVditorTip && entry.vditor && typeof entry.vditor.tip === 'function') {
                    entry.vditor.tip(notice, 4000);
                }
                if (window.Dcat && typeof window.Dcat.warning === 'function') {
                    window.Dcat.warning(notice);
                } else if (window.Dcat && typeof window.Dcat.error === 'function') {
                    window.Dcat.error(notice);
                }
            }

            // Vditor 4.0.1 在 linkToImgUrl 返回 code !== 0 时会直接 tip 并 return，不会触发 linkToImgCallback；
            // 且在 IR 模式成功时会把 data.url 直接写入 innerHTML，因此在 linkToImgFormat 中同时完成失败告警与 URL 净化。
            var userLinkToImgFormat = options.upload.linkToImgFormat;
            options.upload.linkToImgFormat = function (responseText) {
                var formatted = (typeof userLinkToImgFormat === 'function')
                    ? userLinkToImgFormat(responseText)
                    : responseText;
                if (!formatted || typeof formatted !== 'string') {
                    return formatted;
                }
                try {
                    var parsed = JSON.parse(formatted);
                    if (parsed && typeof parsed === 'object') {
                        if (parsed.code === 0) {
                            var resultUrl = parsed.data && typeof parsed.data.url === 'string' ? parsed.data.url : '';
                            if (!isSafeImageResultUrl(resultUrl)) {
                                var badMsg = escapeUnsafeHtmlChars(i18n.linkToImgFailed || 'Failed to fetch remote image.');
                                warnLinkToImgFailure(badMsg, '', false);
                                lastWarnedLinkToImgRaw = formatted;
                                return JSON.stringify({
                                    code: 1,
                                    msg: badMsg,
                                    data: { originalURL: '', url: '' }
                                });
                            }
                            return formatted;
                        }
                        var failedUrl = (parsed.data && parsed.data.originalURL) ? String(parsed.data.originalURL) : '';
                        var rawMsg = parsed.msg ? String(parsed.msg) : (i18n.linkToImgFailed || 'Failed to fetch remote image.');
                        var safeMsg = escapeUnsafeHtmlChars(rawMsg);
                        // Vditor 内部紧接着会调用 e.tip.show(n.msg)，此处仅弹 Dcat.warning 避免重复 tip
                        warnLinkToImgFailure(safeMsg, failedUrl, false);
                        lastWarnedLinkToImgRaw = formatted;
                        if (safeMsg !== rawMsg) {
                            parsed.msg = safeMsg;
                            return JSON.stringify(parsed);
                        }
                    }
                } catch (e) {
                    // 非 JSON 交回 Vditor 默认处理
                }
                return formatted;
            };

            var userLinkToImgCallback = options.upload.linkToImgCallback;
            options.upload.linkToImgCallback = function (responseText) {
                syncToTextarea();
                if (responseText && responseText !== lastWarnedLinkToImgRaw) {
                    try {
                        var parsed = JSON.parse(responseText);
                        if (parsed && typeof parsed === 'object' && parsed.code !== 0) {
                            var failedUrl = (parsed.data && parsed.data.originalURL) ? String(parsed.data.originalURL) : '';
                            var reason = parsed.msg ? String(parsed.msg) : (i18n.linkToImgFailed || 'Failed to fetch remote image.');
                            warnLinkToImgFailure(reason, failedUrl, true);
                        }
                    } catch (e) {
                        // 忽略非 JSON 响应
                    }
                }
                lastWarnedLinkToImgRaw = null;
                if (typeof userLinkToImgCallback === 'function') {
                    userLinkToImgCallback(responseText);
                }
            };

            var userError = options.upload.error;
            options.upload.error = function (responseText) {
                var msg = parseUploadErrorMessage(responseText, i18n);
                notifyError(entry.vditor, msg);
                if (typeof userError === 'function') {
                    userError(responseText);
                }
            };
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
        var userAfter = options.after;
        function applyReadyState() {
            if (!entry.ready || !entry.vditor || readyStateApplied) {
                return;
            }
            readyStateApplied = true;

            // 若在异步初始化完成前容器已被销毁或移出 DOM，立即补执行销毁防止僵尸实例
            if (entry.destroyed || !document.body.contains(entry.wrapper)) {
                safeDestroyVditor(entry.vditor, entry.container);
                return;
            }

            if (readOnly || disabled) {
                applyReadOnlyLock(entry);
            }
            if (themeMode === 'auto') {
                applyThemeToEditor(entry, isDarkMode());
            }
            watchPreviewDevice(entry);
            syncToTextarea();
            if (typeof userAfter === 'function') {
                userAfter();
            }
        }

        options.after = function () {
            entry.ready = true;
            applyReadyState();
        };

        entry.vditor = new window.Vditor(containerEl, options);
        wrapperEl._dcatVditor = entry.vditor;
        applyReadyState();

        // 1) 原生 submit 捕获监听 + 2) jquery.form ajaxSubmit 的 form-pre-serialize & form-submit-validate 监听
        // 确保普通表单、DialogForm、Dcat.Form 在 800ms undoDelay 窗口内提交不丢内容，且上传中阻止误提交
        var uploadingWaitMsg = i18n.uploadingWait || 'Files are still uploading, please wait before submitting.';
        if (entry.form) {
            entry.onSubmitCapture = function (event) {
                if (isEditorUploading(entry)) {
                    if (event && typeof event.preventDefault === 'function') {
                        event.preventDefault();
                    }
                    if (event && typeof event.stopImmediatePropagation === 'function') {
                        event.stopImmediatePropagation();
                    }
                    notifyWarning(entry.vditor, uploadingWaitMsg);
                    return false;
                }
                syncToTextarea();
            };
            entry.form.addEventListener('submit', entry.onSubmitCapture, true);

            if (window.jQuery) {
                entry.onPreSerialize = function () {
                    syncToTextarea();
                };
                window.jQuery(entry.form).on('form-pre-serialize.dcatVditor', entry.onPreSerialize);

                entry.onSubmitValidate = function (event, formData, $form, formOptions, veto) {
                    if (isEditorUploading(entry)) {
                        if (veto && typeof veto === 'object') {
                            veto.veto = true;
                        }
                        notifyWarning(entry.vditor, uploadingWaitMsg);
                        return false;
                    }
                    syncToTextarea();
                };
                window.jQuery(entry.form).on('form-submit-validate.dcatVditor', entry.onSubmitValidate);
            }
        }

        // Modal 弹窗完全展开后触发布局重绘与待切换的 previewDevice
        if (window.jQuery && entry.modalEl) {
            entry.onModalShown = function () {
                triggerResize();
                tryApplyPreviewDevice(entry);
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

        // 幂等去重：同一 wrapperEl 重复调用时不重复压入数组
        var existing = null;
        for (var i = 0; i < previewInstances.length; i++) {
            if (previewInstances[i].wrapper === wrapperEl) {
                existing = previewInstances[i];
                break;
            }
        }

        if (existing) {
            existing.target = targetEl;
            existing.markdown = sourceEl.value || '';
            existing.options = cloneOptions(config.options || {});
            existing.themeMode = config.themeMode || 'auto';
            existing.explicitContentTheme = config.explicitContentTheme || null;
            existing.lazy = Boolean(config.lazy);
            if (existing.pendingLazy && (!existing.lazy || !existing.modalEl || isModalVisible(existing.modalEl))) {
                existing.pendingLazy = false;
                if (window.jQuery && existing.modalEl && existing.onModalShown) {
                    window.jQuery(existing.modalEl).off('shown.bs.modal.dcatVditorPreview', existing.onModalShown);
                    existing.onModalShown = null;
                }
            }
            if (!existing.pendingLazy) {
                renderPreviewEntry(existing, isDarkMode(), true);
            }
            return;
        }

        var entry = {
            wrapper: wrapperEl,
            target: targetEl,
            markdown: sourceEl.value || '',
            options: cloneOptions(config.options || {}),
            themeMode: config.themeMode || 'auto',
            explicitContentTheme: config.explicitContentTheme || null,
            lazy: Boolean(config.lazy),
            pendingLazy: false,
            modalEl: wrapperEl.closest ? wrapperEl.closest('.modal') : null,
            onModalShown: null
        };

        // 在隐藏的 Modal 内默认懒渲染：避免 Grid 列表多行 Modal 同时渲染造成页面卡顿
        if (entry.lazy && entry.modalEl && window.jQuery && !isModalVisible(entry.modalEl)) {
            entry.pendingLazy = true;
            entry.onModalShown = function () {
                if (!entry.pendingLazy) {
                    return;
                }
                entry.pendingLazy = false;
                if (window.jQuery && entry.modalEl && entry.onModalShown) {
                    window.jQuery(entry.modalEl).off('shown.bs.modal.dcatVditorPreview', entry.onModalShown);
                    entry.onModalShown = null;
                }
                renderPreviewEntry(entry, isDarkMode(), false);
            };
            window.jQuery(entry.modalEl).on('shown.bs.modal.dcatVditorPreview', entry.onModalShown);
        } else {
            renderPreviewEntry(entry, isDarkMode(), false);
        }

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
        getPreviewInstances: function () {
            return previewInstances.slice();
        },
        _internal: {
            sanitizeClientFilename: sanitizeClientFilename,
            normalizeExtensionlessFiles: normalizeExtensionlessFiles,
            parseUploadErrorMessage: parseUploadErrorMessage,
            validateUploadFilesClient: validateUploadFilesClient,
            isSameOriginUrl: isSameOriginUrl,
            isEditorUploading: isEditorUploading,
            isDarkMode: isDarkMode,
            escapeHtml: escapeHtml
        }
    };
})(window, document);
