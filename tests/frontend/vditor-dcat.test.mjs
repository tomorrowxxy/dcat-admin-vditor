import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const jsPath = path.resolve(__dirname, '../../resources/assets/js/vditor-dcat.js');
const jsSource = fs.readFileSync(jsPath, 'utf8');

function createMockEnv({ darkMode = false, dcatToken = 'csrf-token-xyz' } = {}) {
    const docListeners = new Map();
    const bodyClasses = new Set(darkMode ? ['dark-mode'] : []);
    let resizeCount = 0;

    function createElement(tag, className = '') {
        const listeners = new Map();
        const children = [];
        const attrs = new Map();
        const el = {
            tagName: tag.toUpperCase(),
            className,
            id: '',
            name: '',
            value: '',
            parentNode: null,
            children,
            setAttribute: (k, v) => attrs.set(k, String(v)),
            getAttribute: (k) => (attrs.has(k) ? attrs.get(k) : null),
            classList: {
                contains: (cls) => el.className.split(/\s+/).includes(cls),
            },
            appendChild(child) {
                child.parentNode = el;
                children.push(child);
                return child;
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
            trigger(eventName, eventObj) {
                const trig = parseEvent(eventName);
                for (const item of entries.slice()) {
                    if (matchesEvent(item.parsed, trig)) {
                        item.fn(eventObj || {});
                    }
                }
            },
        };
    }

    const createdEditors = [];
    const previewCalls = [];
    const dcatErrors = [];

    class MockVditor {
        constructor(el, options) {
            this.el = el;
            this.options = options;
            this._value = options.value || '';
            this.isDisabled = false;
            this.isDestroyed = false;
            this.themeCalls = [];
            this.tips = [];
            createdEditors.push(this);
            if (typeof options.after === 'function') {
                options.after();
            }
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
            this.isDestroyed = true;
        }
        static preview(target, md, opts) {
            previewCalls.push({ target, md, opts });
        }
    }

    const window = {
        document,
        jQuery,
        Vditor: MockVditor,
        Dcat: {
            token: dcatToken,
            config: { dark_mode: darkMode },
            error: (msg) => dcatErrors.push(msg),
        },
        location: { pathname: '/admin/articles/1/edit' },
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
        getResizeCount: () => resizeCount,
    };
}

// Test 1: Mount, initial value sync, CSRF headers, Chinese filename sanitizer, capture-phase submit sync
{
    const env = createMockEnv({ darkMode: false, dcatToken: 'token-abc' });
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

    const instance = env.window.DcatVditor.mount(wrapper, {
        themeMode: 'auto',
        readOnly: false,
        disabled: false,
        options: {
            cdn: '/vendor/dcat-admin-extensions/ugeek/dcat-admin-vditor/vditor',
            upload: {
                url: '/admin/dcat-vditor/upload',
            },
        },
        i18n: {
            uploadError: '上传失败',
            sessionExpired: '会话已过期',
        },
    });

    assert.equal(env.createdEditors.length, 1);
    assert.equal(instance.options.value, '# 标题\n</textarea><script>alert(1)</script>');
    assert.equal(instance.options.theme, 'classic');
    assert.equal(instance.options.preview.markdown.sanitize, true);
    assert.equal(instance.options.upload.headers['X-CSRF-TOKEN'], 'token-abc');
    assert.equal(instance.options.upload.headers['X-Requested-With'], 'XMLHttpRequest');

    // 验证中文文件名保留且 XSS 字符被过滤
    assert.equal(instance.options.upload.filename('产品设计图 v1'), '产品设计图-v1');
    assert.equal(instance.options.upload.filename('"><img src=x>'), 'img-src=x');

    // 验证 input 回调同步 textarea
    instance.options.input('**更新后的内容**');
    assert.equal(textarea.value, '**更新后的内容**');

    // 验证表单提交捕获阶段强制从 getValue() 同步
    instance.setValue('### 最终提交内容');
    form.dispatch('submit', {}, true);
    assert.equal(textarea.value, '### 最终提交内容');

    // 验证上传错误处理解析 JSON、转义 DOM XSS 及 419 提示
    instance.options.upload.error(JSON.stringify({ code: 1, msg: '<img src=x onerror=alert(1)>' }));
    assert.equal(instance.tips.at(-1), '&lt;img src=x onerror=alert(1)&gt;');
    assert.equal(env.dcatErrors.at(-1), '<img src=x onerror=alert(1)>');

    instance.options.upload.error(JSON.stringify({ message: 'CSRF token mismatch.' }));
    assert.equal(instance.tips.at(-1), '会话已过期');
}

// Test 2: Dark mode live switching & cache.id auto-generation & readOnly mode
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
        },
    });

    assert.equal(instance.options.theme, 'dark');
    assert.equal(instance.isDisabled, true);
    assert.equal(instance.options.cache.id, 'dcat-vditor:/admin/articles/1/edit:summary');

    // 动态切回亮色模式
    env.body.classList.remove('dark-mode');
    env.window.jQuery(env.document).trigger('dark-mode.hide');
    assert.equal(instance.themeCalls.at(-1).theme, 'classic');
    assert.equal(instance.themeCalls.at(-1).contentTheme, 'light');

    // 动态切回暗黑模式
    env.body.classList.add('dark-mode');
    env.window.jQuery(env.document).trigger('dark-mode.shown');
    assert.equal(instance.themeCalls.at(-1).theme, 'dark');
    assert.equal(instance.themeCalls.at(-1).contentTheme, 'dark');
}

// Test 3: Multi-instance isolation, Modal resize, and PJAX partial container destruction
{
    const env = createMockEnv({ darkMode: false });
    const pjaxContainer = env.createElement('div', 'pjax-container');
    const modal = env.createElement('div', 'modal');
    const wrapperInsidePjax = env.createElement('div', 'dcat-vditor-field');
    wrapperInsidePjax.appendChild(env.createElement('div', 'dcat-vditor-container'));
    wrapperInsidePjax.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    pjaxContainer.appendChild(wrapperInsidePjax);

    const wrapperInModal = env.createElement('div', 'dcat-vditor-field');
    wrapperInModal.appendChild(env.createElement('div', 'dcat-vditor-container'));
    wrapperInModal.appendChild(env.createElement('textarea', 'dcat-vditor-textarea'));
    modal.appendChild(wrapperInModal);

    env.body.appendChild(pjaxContainer);
    env.body.appendChild(modal);

    const ed1 = env.window.DcatVditor.mount(wrapperInsidePjax, { options: {} });
    const ed2 = env.window.DcatVditor.mount(wrapperInModal, { options: {} });

    assert.equal(env.window.DcatVditor.getInstances().length, 2);

    // Modal 展开应触发 resize 重绘
    env.window.jQuery(modal).trigger('shown.bs.modal');
    assert.equal(env.getResizeCount(), 1);

    // PJAX 仅替换 pjaxContainer：应只销毁 ed1，保留 modal 中的 ed2
    env.window.jQuery(env.document).trigger('pjax:beforeReplace', { target: pjaxContainer });
    assert.equal(ed1.isDestroyed, true);
    assert.equal(ed2.isDestroyed, false);
    assert.equal(env.window.DcatVditor.getInstances().length, 1);
}

// Test 4: Show preview rendering with per-element data-vditor-config & dark mode re-render
{
    const env = createMockEnv({ darkMode: false });
    // 模拟服务端默认 dark_mode=true 但前端 body 已手动切回亮色（无 dark-mode 类）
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
    env.window.DcatVditor.preview(previewWrap2);

    assert.equal(env.previewCalls.length, 2);
    assert.equal(env.previewCalls[0].md, '## 详情页内容 1');
    assert.equal(env.previewCalls[0].opts.hljs.lineNumber, false);
    assert.equal(env.previewCalls[0].opts.mode, 'light');
    assert.equal(env.previewCalls[1].md, '## 详情页内容 2');
    assert.equal(env.previewCalls[1].opts.hljs.lineNumber, true);

    env.window.jQuery(env.document).trigger('dark-mode.shown');
    // 只有 themeMode='auto' 的 previewWrap1 会跟随切到 dark，classic 的 previewWrap2 不受影响
    assert.equal(env.previewCalls.length, 3);
    assert.equal(env.previewCalls[2].md, '## 详情页内容 1');
    assert.equal(env.previewCalls[2].opts.mode, 'dark');
}

console.log('All frontend tests passed (4/4 groups).');
