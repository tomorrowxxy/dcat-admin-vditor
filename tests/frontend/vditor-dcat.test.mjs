import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const jsPath = path.resolve(__dirname, '../../resources/assets/js/vditor-dcat.js');
const jsSource = fs.readFileSync(jsPath, 'utf8');

function createMockEnv({ darkMode = false, dcatToken = 'csrf-token-xyz', asyncAfter = false } = {}) {
    const bodyClasses = new Set(darkMode ? ['dark-mode'] : []);
    let resizeCount = 0;

    function createElement(tag, className = '') {
        const listeners = new Map();
        const children = [];
        const attrs = new Map();
        const classSet = new Set(className ? className.split(/\s+/).filter(Boolean) : []);
        const el = {
            tagName: tag.toUpperCase(),
            get className() {
                return Array.from(classSet).join(' ');
            },
            set className(val) {
                classSet.clear();
                String(val || '').split(/\s+/).filter(Boolean).forEach((c) => classSet.add(c));
            },
            id: '',
            name: '',
            value: '',
            style: {},
            clientWidth: 0,
            parentNode: null,
            get parentElement() {
                return el.parentNode;
            },
            children,
            setAttribute: (k, v) => attrs.set(k, String(v)),
            getAttribute: (k) => (attrs.has(k) ? attrs.get(k) : null),
            classList: {
                contains: (cls) => classSet.has(cls),
                add: (cls) => classSet.add(cls),
                remove: (cls) => classSet.delete(cls),
            },
            appendChild(child) {
                child.parentNode = el;
                children.push(child);
                return child;
            },
            replaceChild(newChild, oldChild) {
                const idx = children.indexOf(oldChild);
                if (idx >= 0) {
                    oldChild.parentNode = null;
                    newChild.parentNode = el;
                    children[idx] = newChild;
                }
                return oldChild;
            },
            removeChild(child) {
                const idx = children.indexOf(child);
                if (idx >= 0) {
                    children.splice(idx, 1);
                    child.parentNode = null;
                }
            },
            contains(node) {
                if (node === el) return true;
                for (const c of children) {
                    if (c.contains(node)) return true;
                }
                return false;
            },
            querySelector(sel) {
                const dataTypeMatch = sel.match(/button\[data-type="([^"]+)"\]/);
                if (dataTypeMatch) {
                    const targetType = dataTypeMatch[1];
                    for (const c of children) {
                        if (c.tagName === 'BUTTON' && c.getAttribute('data-type') === targetType) return c;
                        const nested = c.querySelector(sel);
                        if (nested) return nested;
                    }
                    return null;
                }
                const cls = sel.startsWith('.') ? sel.slice(1) : sel;
                for (const c of children) {
                    if (c.classList.contains(cls)) return c;
                    const nested = c.querySelector(sel);
                    if (nested) return nested;
                }
                return null;
            },
            closest(sel) {
                let cur = el;
                while (cur) {
                    if (sel === 'form' && cur.tagName === 'FORM') return cur;
                    if (sel.startsWith('.') && cur.classList.contains(sel.slice(1))) return cur;
                    cur = cur.parentNode;
                }
                return null;
            },
            addEventListener(type, fn, capture = false) {
                const key = `${type}:${Boolean(capture)}`;
                if (!listeners.has(key)) listeners.set(key, []);
                listeners.get(key).push(fn);
            },
            removeEventListener(type, fn, capture = false) {
                const key = `${type}:${Boolean(capture)}`;
                const list = listeners.get(key) || [];
                const idx = list.indexOf(fn);
                if (idx >= 0) list.splice(idx, 1);
            },
            dispatch(type, event = {}, capture = false) {
                const key = `${type}:${Boolean(capture)}`;
                for (const fn of (listeners.get(key) || []).slice()) {
                    fn(event);
                }
            },
        };
        return el;
    }

    const body = createElement('body');
    body.classList = {
        contains: (cls) => bodyClasses.has(cls),
        add: (cls) => bodyClasses.add(cls),
        remove: (cls) => bodyClasses.delete(cls),
    };

    const document = {
        body,
        createElement,
        querySelector(sel) {
            if (sel === 'meta[name="csrf-token"]') {
                return { getAttribute: () => dcatToken };
            }
            return null;
        },
    };

    const jQueryHandlers = new WeakMap();
    function parseEvent(eventName) {
        const parts = String(eventName).split('.');
        return {
            type: parts[0],
            namespaces: parts.slice(1).filter(Boolean),
        };
    }
    function matchesEvent(registered, triggered) {
        if (registered.type !== triggered.type) return false;
        return triggered.namespaces.every((ns) => registered.namespaces.includes(ns));
    }
    function jQuery(target) {
        if (!jQueryHandlers.has(target)) {
            jQueryHandlers.set(target, []);
        }
        const entries = jQueryHandlers.get(target);
        return {
            on(eventName, fn) {
                entries.push({ parsed: parseEvent(eventName), fn });
                return this;
            },
            off(eventName, fn) {
                const targetParsed = parseEvent(eventName);
                for (let i = entries.length - 1; i >= 0; i--) {
                    if (matchesEvent(entries[i].parsed, targetParsed) && (!fn || entries[i].fn === fn)) {
                        entries.splice(i, 1);
                    }
                }
                return this;
            },
            trigger(eventName, eventObj = {}, ...args) {
                const trig = parseEvent(eventName);
                for (const item of entries.slice()) {
                    if (matchesEvent(item.parsed, trig)) {
                        item.fn(eventObj || {}, ...args);
                    }
                }
            },
        };
    }

    const createdEditors = [];
    const previewCalls = [];
    const dcatErrors = [];
    const dcatWarnings = [];

    class MockVditor {
        constructor(el, options) {
            this.el = el;
            this.options = options;
            this._value = options.value || '';
            this._uploading = false;
            this.isDisabled = false;
            this.isDestroyed = false;
            this.destroyCalled = 0;
            this.themeCalls = [];
            this.tips = [];
            createdEditors.push(this);
            if (!asyncAfter && typeof options.after === 'function') {
                options.after();
            }
        }
        isUploading() {
            return this._uploading;
        }
        getValue() {
            return this._value;
        }
        setValue(v) {
            this._value = v;
        }
        disabled() {
            this.isDisabled = true;
        }
        setTheme(theme, contentTheme, codeTheme, contentThemePath) {
            this.themeCalls.push({ theme, contentTheme, codeTheme, contentThemePath });
        }
        tip(msg) {
            this.tips.push(msg);
        }
        destroy() {
            this.destroyCalled++;
            this.isDestroyed = true;
        }
        static preview(target, md, opts) {
            previewCalls.push({ target, md, opts });
            return Promise.resolve();
        }
    }

    const window = {
        document,
        jQuery,
        URL,
        File: class MockFile {
            constructor(parts, name, opts = {}) {
                this.parts = parts;
                this.name = name;
                this.type = opts.type || '';
                this.lastModified = opts.lastModified || 0;
                this.size = (parts && parts[0] && parts[0].size) || 128;
            }
        },
        Vditor: MockVditor,
        Dcat: {
            token: dcatToken,
            config: { dark_mode: darkMode },
            error: (msg) => dcatErrors.push(msg),
            warning: (msg) => dcatWarnings.push(msg),
        },
        location: {
            href: 'https://admin.example.com/admin/articles/1/edit',
            origin: 'https://admin.example.com',
            pathname: '/admin/articles/1/edit',
        },
        Event: class MockEvent {
            constructor(type) {
                this.type = type;
            }
        },
        dispatchEvent(ev) {
            if (ev && ev.type === 'resize') resizeCount++;
        },
    };

    const context = vm.createContext({ window, document, console });
    vm.runInContext(jsSource, context);

    return {
        window,
        document,
        body,
        createElement,
        createdEditors,
        previewCalls,
        dcatErrors,
        dcatWarnings,
        getResizeCount: () => resizeCount,
    };
}

// Test 1: Mount, dynamic same-origin setHeaders, cross-origin CSRF protection, form-pre-serialize sync, client validate XSS escape, callback preservation
{
    const env = createMockEnv({ darkMode: false, dcatToken: 'token-v1' });
    const form = env.createElement('form');
    const wrapper = env.createElement('div', 'dcat-vditor-field');
    wrapper.id = 'vditor_1';
    const container = env.createElement('div', 'dcat-vditor-container');
    const textarea = env.createElement('textarea', 'dcat-vditor-textarea');
    textarea.name = 'content';
    textarea.value = '# 标题\n</textarea><script>alert(1)</script>';
    wrapper.appendChild(container);
    wrapper.appendChild(textarea);
    form.appendChild(wrapper);
    env.body.appendChild(form);

    let customInputCalled = 0;
    let customLinkToImgCbCalled = 0;
    const instance = env.window.DcatVditor.mount(wrapper, {
        themeMode: 'auto',
        readOnly: false,
        disabled: false,
        options: {
            cdn: '/vendor/dcat-admin-extensions/ugeek/dcat-admin-vditor/vditor',
            input: () => { customInputCalled++; },
            upload: {
                url: '/admin/dcat-vditor/upload',
                linkToImgUrl: '/admin/custom/fetch-img',
                linkToImgCallback: () => { customLinkToImgCbCalled++; },
                max: 1024,
                accept: '.png,.jpg',
            },
        },
        i18n: {
            uploadError: '上传失败',
            sessionExpired: '会话已过期',
            fileTooLarge: '文件过大',
            fileTypeNotAllowed: '不支持的类型',
            uploadingWait: '文件正在上传中，请稍候再提交。',
        },
    });

    assert.equal(env.createdEditors.length, 1);
    assert.equal(instance.options.value, '# 标题\n</textarea><script>alert(1)</script>');

    // 动态 setHeaders 读取最新 CSRF Token
    assert.equal(instance.options.upload.setHeaders()['X-CSRF-TOKEN'], 'token-v1');
    env.window.Dcat.token = 'token-v2';
    assert.equal(instance.options.upload.setHeaders()['X-CSRF-TOKEN'], 'token-v2');
    assert.equal(instance.options.upload.setHeaders()['X-Requested-With'], 'XMLHttpRequest');

    // 剪贴板无后缀截图自动补齐扩展名并通过校验
    const normalizedPasted = instance.options.upload.file([{ name: 'blob', type: 'image/png', size: 128 }]);
    assert.equal(normalizedPasted[0].name, 'blob.png');
    assert.equal(instance.options.upload.validate(normalizedPasted), true);
    // 即使直接传无后缀 blob 给 validate，也按 MIME 匹配 acceptList 放行
    assert.equal(instance.options.upload.validate([{ name: 'image', type: 'image/jpeg', size: 100 }]), true);

    // 外链图片转存完成后自动 syncToTextarea 并触发自定义回调
    instance.setValue('![外链已转存](https://cos.example.com/a.png)');
    instance.options.upload.linkToImgCallback('{"code":0}');
    assert.equal(textarea.value, '![外链已转存](https://cos.example.com/a.png)');
    assert.equal(customLinkToImgCbCalled, 1);

    // 上传进行中拦截原生 submit 与 jquery.form ajaxSubmit
    instance._uploading = true;
    let prevented = false;
    let stopped = false;
    form.dispatch('submit', {
        preventDefault: () => { prevented = true; },
        stopImmediatePropagation: () => { stopped = true; },
    }, true);
    assert.equal(prevented, true);
    assert.equal(stopped, true);
    assert.equal(env.dcatWarnings.at(-1), '文件正在上传中，请稍候再提交。');

    const veto = { veto: false };
    env.window.jQuery(form).trigger('form-submit-validate', {}, [], form, {}, veto);
    assert.equal(veto.veto, true);
    instance._uploading = false;

    // 客户端上传前置校验阻止 Vditor 4.0.1 原始 File.name DOM XSS
    const xssErr = instance.options.upload.validate([{ name: '<img src=x onerror=alert(1)>.exe', size: 10, type: '' }]);
    assert.equal(typeof xssErr, 'string');
    assert.equal(xssErr.includes('<img'), false);
    assert.equal(xssErr.includes('&lt;img'), true);

    // 验证中文文件名保留且首尾空格先 trim
    assert.equal(instance.options.upload.filename('  产品设计图 v1  '), '产品设计图-v1');
    assert.equal(instance.options.upload.filename('"><img src=x>'), 'img-src=x');

    // 验证用户传入的 input 回调没有被 cloneOptions 丢弃
    instance.options.input('**更新后的内容**');
    assert.equal(textarea.value, '**更新后的内容**');
    assert.equal(customInputCalled, 1);

    // 验证 jquery.form ajaxSubmit 的 form-pre-serialize 钩子也能强制同步（适配 DialogForm）
    instance.setValue('### DialogForm 800ms 内提交内容');
    env.window.jQuery(form).trigger('form-pre-serialize');
    assert.equal(textarea.value, '### DialogForm 800ms 内提交内容');

    // 验证原生 submit 捕获阶段同样同步
    instance.setValue('### 原生 submit 同步内容');
    form.dispatch('submit', {}, true);
    assert.equal(textarea.value, '### 原生 submit 同步内容');

    // 验证错误提示对 vditor.tip 和 Dcat.error 均做 HTML 转义
    instance.options.upload.error(JSON.stringify({ code: 1, msg: '<img src=x onerror=alert(1)>' }));
    assert.equal(instance.tips.at(-1), '&lt;img src=x onerror=alert(1)&gt;');
    assert.equal(env.dcatErrors.at(-1), '&lt;img src=x onerror=alert(1)&gt;');

    // 跨源 uploadUrl 或跨源 linkToImgUrl 均不应自动泄露 X-CSRF-TOKEN
    const crossWrapper = env.createElement('div', 'dcat-vditor-field');
    crossWrapper.appendChild(env.createElement('div', 'dcat-vditor-container'));
    crossWrapper.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    env.body.appendChild(crossWrapper);
    const crossInstance = env.window.DcatVditor.mount(crossWrapper, {
        options: { upload: { url: 'https://third-party.example.org/upload' } },
    });
    assert.equal(crossInstance.options.upload.setHeaders()['X-CSRF-TOKEN'], undefined);

    const crossLinkWrapper = env.createElement('div', 'dcat-vditor-field');
    crossLinkWrapper.appendChild(env.createElement('div', 'dcat-vditor-container'));
    crossLinkWrapper.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    env.body.appendChild(crossLinkWrapper);
    const crossLinkInstance = env.window.DcatVditor.mount(crossLinkWrapper, {
        options: { upload: { url: '/admin/dcat-vditor/upload', linkToImgUrl: 'https://third-party.example.org/fetch' } },
    });
    assert.equal(crossLinkInstance.options.upload.setHeaders()['X-CSRF-TOKEN'], undefined);
}

// Test 2: Dark mode live switching, cache.id auto-generation, readOnly removes upload
{
    const env = createMockEnv({ darkMode: true });
    const wrapper = env.createElement('div', 'dcat-vditor-field');
    wrapper.id = 'vditor_2';
    const container = env.createElement('div', 'dcat-vditor-container');
    const textarea = env.createElement('textarea', 'dcat-vditor-textarea');
    textarea.name = 'summary';
    wrapper.appendChild(container);
    wrapper.appendChild(textarea);
    env.body.appendChild(wrapper);

    const instance = env.window.DcatVditor.mount(wrapper, {
        themeMode: 'auto',
        readOnly: true,
        options: {
            cdn: '/vendor/vditor',
            cache: { enable: true },
            upload: { url: '/admin/dcat-vditor/upload' },
        },
    });

    assert.equal(instance.options.theme, 'dark');
    assert.equal(instance.options.upload, undefined);
    assert.equal(instance.isDisabled, true);
    assert.equal(instance.options.cache.id, 'dcat-vditor:/admin/articles/1/edit:summary');

    env.body.classList.remove('dark-mode');
    env.window.jQuery(env.document).trigger('dark-mode.hide');
    assert.equal(instance.themeCalls.at(-1).theme, 'classic');

    env.body.classList.add('dark-mode');
    env.window.jQuery(env.document).trigger('dark-mode.shown');
    assert.equal(instance.themeCalls.at(-1).theme, 'dark');
}

// Test 3: Async destroy race, fullscreen body.overflow restore, and PJAX partial cleanup
{
    const env = createMockEnv({ darkMode: false, asyncAfter: true });
    const pjaxContainer = env.createElement('div', 'pjax-container');
    const wrapper = env.createElement('div', 'dcat-vditor-field');
    const container = env.createElement('div', 'dcat-vditor-container vditor--fullscreen');
    wrapper.appendChild(container);
    wrapper.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    pjaxContainer.appendChild(wrapper);
    env.body.appendChild(pjaxContainer);
    env.body.style.overflow = 'hidden';

    const ed = env.window.DcatVditor.mount(wrapper, { options: {} });
    // 在异步 after() 之前即发生 PJAX 卸载
    env.window.jQuery(env.document).trigger('pjax:beforeReplace', { target: pjaxContainer });
    assert.equal(ed.isDestroyed, true);
    assert.equal(env.body.style.overflow, '');

    // 迟到的 after() 触发时必须检测到已销毁，不再污染主题且补调销毁
    const prevDestroyCalls = ed.destroyCalled;
    ed.options.after();
    assert.equal(ed.destroyCalled, prevDestroyCalls + 1);
    assert.equal(ed.themeCalls.length, 0);
}

// Test 4: Show preview idempotency, per-element config, theme classes, and dark mode sync
{
    const env = createMockEnv({ darkMode: false });
    env.window.Dcat.config.dark_mode = true;
    assert.equal(env.window.DcatVditor._internal.isDarkMode(), false);

    const previewWrap1 = env.createElement('div', 'dcat-vditor-preview');
    previewWrap1.setAttribute('data-vditor-config', JSON.stringify({
        themeMode: 'auto',
        options: { cdn: '/vendor/vditor', hljs: { lineNumber: false } },
    }));
    previewWrap1.appendChild(env.createElement('div', 'dcat-vditor-preview-render'));
    const source1 = env.createElement('textarea', 'dcat-vditor-preview-source');
    source1.value = '## 详情页内容 1';
    previewWrap1.appendChild(source1);
    env.body.appendChild(previewWrap1);

    const previewWrap2 = env.createElement('div', 'dcat-vditor-preview');
    previewWrap2.setAttribute('data-vditor-config', JSON.stringify({
        themeMode: 'classic',
        options: { cdn: '/vendor/vditor', hljs: { lineNumber: true } },
    }));
    previewWrap2.appendChild(env.createElement('div', 'dcat-vditor-preview-render'));
    const source2 = env.createElement('textarea', 'dcat-vditor-preview-source');
    source2.value = '## 详情页内容 2';
    previewWrap2.appendChild(source2);
    env.body.appendChild(previewWrap2);

    env.window.DcatVditor.preview(previewWrap1);
    // 幂等重调不得重复压入 previewInstances
    env.window.DcatVditor.preview(previewWrap1);
    env.window.DcatVditor.preview(previewWrap2);

    assert.equal(env.window.DcatVditor.getPreviewInstances().length, 2);
    assert.equal(previewWrap1.classList.contains('dcat-vditor-preview--classic'), true);

    env.window.jQuery(env.document).trigger('dark-mode.shown');
    assert.equal(previewWrap1.classList.contains('dcat-vditor-preview--dark'), true);
    assert.equal(previewWrap2.classList.contains('dcat-vditor-preview--classic'), true);
}

// Test 5: previewDevice delayed switch in modal, explicitContentTheme preservation, X-Vditor-Payload header, linkToImg failure warning, and lazy Modal VditorPreview
{
    const env = createMockEnv({ darkMode: false, dcatToken: 'token-v5' });
    const modal = env.createElement('div', 'modal');
    const wrapper = env.createElement('div', 'dcat-vditor-field');
    const container = env.createElement('div', 'dcat-vditor-container');
    const previewEl = env.createElement('div', 'vditor-preview');
    previewEl.clientWidth = 0; // 模拟弹窗动画初始宽度为 0
    const actionBar = env.createElement('div', 'vditor-preview__action');
    const mobileBtn = env.createElement('button');
    mobileBtn.setAttribute('data-type', 'mobile');
    let mobileClicks = 0;
    mobileBtn.click = () => { mobileClicks++; };
    actionBar.appendChild(mobileBtn);
    previewEl.appendChild(actionBar);
    container.appendChild(previewEl);
    container.clientWidth = 0;
    wrapper.appendChild(container);
    wrapper.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    modal.appendChild(wrapper);
    env.body.appendChild(modal);

    const ed = env.window.DcatVditor.mount(wrapper, {
        themeMode: 'auto',
        previewDevice: 'mobile',
        explicitContentTheme: 'wechat',
        options: {
            upload: {
                url: '/admin/dcat-vditor/upload',
                linkToImgUrl: '/admin/dcat-vditor/fetch-image',
                extraData: { _vditor_payload: 'signed-payload-123' },
            },
        },
        i18n: { linkToImgFailed: '外链图片转存失败' },
    });

    // 宽度为 0 时不得提前点击设备按钮
    assert.equal(mobileClicks, 0);
    // 显式 contentTheme='wechat' 在初始及暗黑切换时都必须被尊重
    assert.equal(ed.options.preview.theme.current, 'wechat');
    env.body.classList.add('dark-mode');
    env.window.jQuery(env.document).trigger('dark-mode.shown');
    assert.equal(ed.themeCalls.at(-1).contentTheme, 'wechat');

    // 同源 setHeaders 应自动携带 X-Vditor-Payload（支持独立 fetchPayload 字段）
    assert.equal(ed.options.upload.setHeaders()['X-Vditor-Payload'], 'signed-payload-123');

    // Vditor 4.0.1 在 code !== 0 时仅调用 linkToImgFormat 而跳过 linkToImgCallback：
    // 验证 linkToImgFormat 能触发 Dcat.warning 且对恶意 HTML 做转义
    const errRaw = JSON.stringify({
        code: 1,
        msg: '<img src=x onerror=alert(1)> HTTP 403',
        data: { originalURL: 'https://mmbiz.qpic.cn/test' },
    });
    const formattedErr = ed.options.upload.linkToImgFormat(errRaw);
    assert.equal(formattedErr.includes('<img'), false);
    assert.equal(env.dcatWarnings.at(-1).includes('HTTP 403'), true);
    assert.equal(env.dcatWarnings.at(-1).includes('https://mmbiz.qpic.cn/test'), true);
    assert.equal(env.dcatWarnings.at(-1).includes('<img'), false);

    // 校验 linkToImgFormat 拦截危险 data.url（防止 Vditor IR 模式 innerHTML 触发 DOM XSS）
    const unsafeSuccess = ed.options.upload.linkToImgFormat(JSON.stringify({
        code: 0,
        msg: '',
        data: { originalURL: 'https://a.test/1.png', url: 'https://a.test/1.png<img src=x onerror=alert(1)>' },
    }));
    assert.equal(JSON.parse(unsafeSuccess).code, 1);

    // Layer 弹窗展开动画中间帧（width=100 < 360）不得提前锁死 previewDeviceApplied
    container.clientWidth = 100;
    previewEl.clientWidth = 100;
    env.window.jQuery(modal).trigger('shown.bs.modal');
    assert.equal(mobileClicks, 0);

    // Modal 完全展开且宽度 >= 360px 后，自动点击一次 mobile 按钮，后续再次触发不再重复点击
    container.clientWidth = 800;
    previewEl.clientWidth = 400;
    env.window.jQuery(modal).trigger('shown.bs.modal');
    assert.equal(mobileClicks, 1);
    env.window.jQuery(modal).trigger('shown.bs.modal');
    assert.equal(mobileClicks, 1);

    // 隐藏 Modal 内的 VditorPreview 默认懒渲染，直到 shown.bs.modal 触发才渲染；
    // 且暗黑模式下显式 contentTheme='wechat' 必须使用浅色画布（--classic），防止深字配深底不可读
    const lazyModal = env.createElement('div', 'modal');
    const lazyPreview = env.createElement('div', 'dcat-vditor-preview');
    lazyPreview.setAttribute('data-vditor-config', JSON.stringify({
        lazy: true,
        themeMode: 'auto',
        explicitContentTheme: 'wechat',
        options: { cdn: '/vendor/vditor' },
    }));
    lazyPreview.appendChild(env.createElement('div', 'dcat-vditor-preview-render'));
    const lazySrc = env.createElement('textarea', 'dcat-vditor-preview-source');
    lazySrc.value = '# 懒渲染弹窗正文';
    lazyPreview.appendChild(lazySrc);
    lazyModal.appendChild(lazyPreview);
    env.body.appendChild(lazyModal);

    const beforeCount = env.previewCalls.length;
    env.window.DcatVditor.preview(lazyPreview);
    assert.equal(env.previewCalls.length, beforeCount); // 隐藏态不渲染

    lazyModal.classList.add('show');
    env.window.jQuery(lazyModal).trigger('shown.bs.modal');
    assert.equal(env.previewCalls.length, beforeCount + 1);
    assert.equal(env.previewCalls.at(-1).md, '# 懒渲染弹窗正文');
    assert.equal(env.previewCalls.at(-1).opts.theme.current, 'wechat');
    assert.equal(lazyPreview.classList.contains('dcat-vditor-preview--classic'), true);
    assert.equal(lazyPreview.classList.contains('dcat-vditor-preview--dark'), false);

    // 仅启用 linkToImg（无 extraData）时也能通过独立 fetchPayload 注入 X-Vditor-Payload
    const linkOnlyWrapper = env.createElement('div', 'dcat-vditor-field');
    linkOnlyWrapper.appendChild(env.createElement('div', 'dcat-vditor-container'));
    linkOnlyWrapper.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    env.body.appendChild(linkOnlyWrapper);
    const linkOnlyEd = env.window.DcatVditor.mount(linkOnlyWrapper, {
        fetchPayload: 'fetch-only-token-999',
        options: {
            upload: {
                url: '',
                linkToImgUrl: '/admin/dcat-vditor/fetch-image',
            },
        },
    });
    assert.equal(linkOnlyEd.options.upload.setHeaders()['X-Vditor-Payload'], 'fetch-only-token-999');

    // display: flex 的可见 Modal（通过 getComputedStyle 判断）应立即渲染而非卡在懒加载
    env.window.getComputedStyle = (el) => ({ display: el.style.display || 'none' });
    const flexModal = env.createElement('div', 'modal');
    flexModal.style.display = 'flex';
    const flexPreview = env.createElement('div', 'dcat-vditor-preview');
    flexPreview.setAttribute('data-vditor-config', JSON.stringify({
        lazy: true,
        themeMode: 'classic',
        options: { cdn: '/vendor/vditor' },
    }));
    flexPreview.appendChild(env.createElement('div', 'dcat-vditor-preview-render'));
    const flexSrc = env.createElement('textarea', 'dcat-vditor-preview-source');
    flexSrc.value = 'Flex Modal 正文';
    flexPreview.appendChild(flexSrc);
    flexModal.appendChild(flexPreview);
    env.body.appendChild(flexModal);

    const beforeFlex = env.previewCalls.length;
    env.window.DcatVditor.preview(flexPreview);
    assert.equal(env.previewCalls.length, beforeFlex + 1);
}

console.log('All frontend tests passed (5/5 groups).');
