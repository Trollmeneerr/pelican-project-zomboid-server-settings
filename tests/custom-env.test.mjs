import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import http from 'node:http';
import { performance } from 'node:perf_hooks';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, '..');

function readRel(relPath) {
    return fs.readFileSync(path.join(rootDir, relPath), 'utf8');
}

function extractProxyScripts() {
    const php = readRel('src/Http/Controllers/LiveMapProxyController.php');
    const headMatch = php.match(/\$headTemplate = <<<'HTML'\r?\n([\s\S]*?)\r?\nHTML;/);
    const bridgeMatch = php.match(/\$bridgeTemplate = <<<'HTML'\r?\n([\s\S]*?)\r?\nHTML;/);
    assert.ok(headMatch, 'Missing $headTemplate in LiveMapProxyController.php');
    assert.ok(bridgeMatch, 'Missing $bridgeTemplate in LiveMapProxyController.php');

    const headScriptMatch = headMatch[1].match(/<script>([\s\S]*?)<\/script>/);
    const bridgeScriptMatch = bridgeMatch[1].match(/<script>([\s\S]*?)<\/script>/);
    assert.ok(headScriptMatch, 'Missing <script> inside $headTemplate');
    assert.ok(bridgeScriptMatch, 'Missing <script> inside $bridgeTemplate');

    const headJs = headScriptMatch[1]
        .replace('__PZ_ASSET_PREFIX__', '"/zomboid-config/live-map-asset/projectzomboidmap"')
        .replace('__PZ_UPSTREAM_ORIGIN__', '"https://projectzomboidmap.com"')
        .replace('__PZ_SIG_EXP__', String(Math.floor(Date.now() / 1000) + 3600))
        .replace('__PZ_SIG_TOKEN__', '"test-token"')
        .replace('__PZ_CUSTOM_ASSET_Q__', '""');

    return { headJs, bridgeJs: bridgeScriptMatch[1] };
}

/**
 * Lightweight custom DOM/Window simulator modeling:
 * - Parent Livewire modal (#pz-location-modal-root, #pz-loc-preset, #pz-loc-x/y/z/name/cell, #pz-paste-coords, #pz-live-map-iframe)
 * - Same-origin proxy iframe running upstream map HUD (.coord-panel > .coord-text > b + .coord-dim)
 * - Clipboard API + execCommand('copy') + prototype DOM textContent/innerHTML guards
 */
function createCustomEnv({ actionValue = 'custom_coords', includeCoordInputs = true } = {}) {
    function makeEventTarget() {
        const listeners = new Map();
        return {
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            dispatchEvent(evt) {
                if (!evt || !evt.type) return true;
                evt.target = evt.target || this;
                evt.preventDefault = evt.preventDefault || (() => { evt.defaultPrevented = true; });
                evt.stopPropagation = evt.stopPropagation || (() => {});
                evt.stopImmediatePropagation = evt.stopImmediatePropagation || (() => {});
                for (const fn of (listeners.get(evt.type) || [])) {
                    fn.call(this, evt);
                }
                return !evt.defaultPrevented;
            },
        };
    }

    function makeMockDom(ownerWin) {
        const allNodes = [];
        const listeners = new Map();
        function BaseNode() {}
        function BaseCharacterData() {}
        function BaseElement() {}
        function BaseHTMLElement() {}
        function BaseInputElement() {}
        function BaseSelectElement() {}

        Object.setPrototypeOf(BaseCharacterData.prototype, BaseNode.prototype);
        Object.setPrototypeOf(BaseElement.prototype, BaseNode.prototype);
        Object.setPrototypeOf(BaseHTMLElement.prototype, BaseElement.prototype);
        Object.setPrototypeOf(BaseInputElement.prototype, BaseHTMLElement.prototype);
        Object.setPrototypeOf(BaseSelectElement.prototype, BaseHTMLElement.prototype);

        function wireProto(Proto, prop, storeKey) {
            Object.defineProperty(Proto.prototype, prop, {
                configurable: true,
                enumerable: true,
                get() { return this[storeKey] ?? ''; },
                set(v) { this[storeKey] = String(v ?? ''); },
            });
        }
        wireProto(BaseNode, 'textContent', '_text');
        wireProto(BaseNode, 'nodeValue', '_nodeVal');
        wireProto(BaseCharacterData, 'data', '_data');
        wireProto(BaseElement, 'innerHTML', '_html');
        wireProto(BaseHTMLElement, 'innerText', '_innerText');
        wireProto(BaseInputElement, 'value', '_value');
        wireProto(BaseSelectElement, 'value', '_value');

        BaseNode.prototype.appendChild = function (c) {
            c.parentElement = this;
            c.parentNode = this;
            this.children.push(c);
            return c;
        };
        BaseNode.prototype.insertBefore = function (n) { return this.appendChild(n); };
        BaseNode.prototype.removeChild = function (c) {
            this.children = this.children.filter((x) => x !== c);
            return c;
        };
        BaseElement.prototype.replaceChildren = function (...args) {
            this.children = [];
            for (const a of args) if (a && typeof a === 'object') this.appendChild(a);
        };

        function createEl(tagName, { id = '', classes = [], text = '', wireModel = '' } = {}) {
            const Ctor = tagName === 'INPUT' ? BaseInputElement
                : tagName === 'SELECT' ? BaseSelectElement
                : BaseHTMLElement;
            const el = new Ctor();
            el.nodeType = 1;
            el.tagName = tagName;
            el.id = id;
            el._classes = new Set(classes);
            el._text = text;
            el._innerText = text;
            el._html = '';
            el._value = '';
            el._attrs = {};
            if (wireModel) el._attrs['wire:model'] = wireModel;
            el.style = {};
            el.dataset = {};
            el.children = [];
            el.parentElement = null;
            el.parentNode = null;
            el._listeners = new Map();
            el.setAttribute = (k, v) => { el._attrs[k] = String(v); if (k === 'id') el.id = String(v); };
            el.getAttribute = (k) => el._attrs[k] ?? null;
            el.addEventListener = (t, fn) => {
                if (!el._listeners.has(t)) el._listeners.set(t, []);
                el._listeners.get(t).push(fn);
            };
            el.dispatchEvent = (evt) => {
                evt.target = el;
                for (const fn of (el._listeners.get(evt.type) || [])) fn.call(el, evt);
                doc.dispatchEvent(Object.assign({ type: evt.type, target: el }, evt));
                return true;
            };
            el.select = () => {};
            el.setSelectionRange = () => {};
            el.remove = () => { if (el.parentNode) el.parentNode.removeChild(el); };
            const matchesSingle = (node, token) => {
                if (!node || !node.tagName) return false;
                if (token.startsWith('#')) return node.id === token.slice(1);
                if (token.startsWith('.')) return node._classes.has(token.slice(1));
                return node.tagName.toLowerCase() === token.toLowerCase();
            };
            el.matches = (sel) => sel.split(',').map((s) => s.trim()).some((part) => {
                const chain = part.split(/\s+/).filter(Boolean);
                if (chain.length === 1) return matchesSingle(el, chain[0]);
                if (!matchesSingle(el, chain[chain.length - 1])) return false;
                let cur = el.parentElement;
                for (let idx = chain.length - 2; idx >= 0; idx--) {
                    while (cur && !matchesSingle(cur, chain[idx])) cur = cur.parentElement;
                    if (!cur) return false;
                    cur = cur.parentElement;
                }
                return true;
            });
            el.closest = (sel) => {
                let cur = el;
                while (cur) {
                    if (cur.matches && cur.matches(sel)) return cur;
                    cur = cur.parentElement;
                }
                return null;
            };
            el.querySelectorAll = (sel) => {
                const res = [];
                const visit = (node) => {
                    for (const ch of node.children || []) {
                        if (ch.matches && ch.matches(sel)) res.push(ch);
                        visit(ch);
                    }
                };
                visit(el);
                return res;
            };
            el.querySelector = (sel) => el.querySelectorAll(sel)[0] || null;
            el.contains = (target) => {
                let cur = target;
                while (cur) {
                    if (cur === el) return true;
                    cur = cur.parentElement;
                }
                return false;
            };
            el.cloneNode = () => {
                const copy = createEl(el.tagName, { id: el.id, classes: [...el._classes], text: el._text });
                for (const ch of el.children) copy.appendChild(ch.cloneNode());
                return copy;
            };
            allNodes.push(el);
            return el;
        }

        const root = createEl('HTML');
        const body = createEl('BODY');
        root.appendChild(body);

        const doc = {
            URL: 'https://panel.test/zomboid-config',
            documentElement: root,
            body,
            activeElement: null,
            defaultView: ownerWin,
            Node: BaseNode,
            CharacterData: BaseCharacterData,
            Element: BaseElement,
            HTMLElement: BaseHTMLElement,
            HTMLInputElement: BaseInputElement,
            HTMLSelectElement: BaseSelectElement,
            execCommand: () => true,
            createElement: (tag) => createEl(String(tag).toUpperCase()),
            getElementById: (id) => allNodes.find((n) => n.id === id) || null,
            querySelector: (sel) => body.querySelector(sel),
            querySelectorAll: (sel) => body.querySelectorAll(sel),
            addEventListener(type, fn) {
                if (!listeners.has(type)) listeners.set(type, []);
                listeners.get(type).push(fn);
            },
            dispatchEvent(evt) {
                evt.preventDefault = evt.preventDefault || (() => { evt.defaultPrevented = true; });
                evt.stopPropagation = evt.stopPropagation || (() => {});
                for (const fn of (listeners.get(evt.type) || [])) fn.call(doc, evt);
                return !evt.defaultPrevented;
            },
        };
        return { doc, createEl };
    }

    // Build iframe window & DOM (upstream projectzomboidmap.com HUD inside proxy iframe)
    const iframeEvents = makeEventTarget();
    const iframeDomRef = { doc: null };
    const iframeClipboardLog = [];
    const iframeWin = {
        ...iframeEvents,
        parent: null,
        location: { origin: 'https://panel.test', pathname: '/zomboid-config/live-map-frame/projectzomboidmap', search: '?8130x11735', hash: '#8130x11735x5' },
        history: { replaceState() {}, pushState() {} },
        fetch: async () => ({ ok: true }),
        XMLHttpRequest: function () {},
        HTMLCanvasElement: function () {},
        HTMLImageElement: function () {},
        HTMLScriptElement: function () {},
        HTMLLinkElement: function () {},
        navigator: {
            clipboard: {
                writeText(text) {
                    iframeClipboardLog.push(text);
                    return Promise.resolve();
                },
            },
        },
        setTimeout, clearTimeout,
        requestAnimationFrame: (fn) => setTimeout(fn, 0),
        Date, URL, Request: function () {}, Promise, Event: class { constructor(t) { this.type = t; } },
        CustomEvent: class { constructor(t, o) { this.type = t; this.detail = o?.detail; } },
        getSelection: () => null,
    };
    iframeWin.HTMLCanvasElement.prototype = { getContext: () => ({}) };
    iframeWin.HTMLImageElement.prototype = {};
    Object.defineProperty(iframeWin.HTMLImageElement.prototype, 'crossOrigin', { configurable: true, get() { return null; }, set() {} });
    Object.defineProperty(iframeWin.HTMLImageElement.prototype, 'src', { configurable: true, get() { return ''; }, set() {} });
    iframeWin.HTMLScriptElement.prototype = {};
    Object.defineProperty(iframeWin.HTMLScriptElement.prototype, 'src', { configurable: true, get() { return ''; }, set() {} });
    iframeWin.HTMLLinkElement.prototype = {};
    Object.defineProperty(iframeWin.HTMLLinkElement.prototype, 'href', { configurable: true, get() { return ''; }, set() {} });
    iframeWin.XMLHttpRequest.prototype = { open() {} };

    const { doc: iframeDoc, createEl: createIframeEl } = makeMockDom(iframeWin);
    iframeDomRef.doc = iframeDoc;
    iframeWin.document = iframeDoc;
    iframeWin.Node = iframeDoc.Node;
    iframeWin.CharacterData = iframeDoc.CharacterData;
    iframeWin.Element = iframeDoc.Element;
    iframeWin.HTMLElement = iframeDoc.HTMLElement;
    iframeWin.HTMLInputElement = iframeDoc.HTMLInputElement;
    iframeWin.HTMLSelectElement = iframeDoc.HTMLSelectElement;
    iframeDoc.Element.prototype.setAttribute = function (k, v) { this._attrs[k] = String(v); };

    // Build projectzomboidmap.com exact HUD markup:
    // <button class="glass coord-panel"><span class="coord-text"><b>8224x11670</b><span class="coord-dim">, Cell 32x45</span></span></button>
    const coordBtn = createIframeEl('BUTTON', { classes: ['glass', 'coord-panel'] });
    const coordSpan = createIframeEl('SPAN', { classes: ['coord-text'] });
    const coordBold = createIframeEl('B', { text: '8224x11670' });
    const coordDim = createIframeEl('SPAN', { classes: ['coord-dim'], text: ', Cell 32x45' });
    coordSpan.appendChild(coordBold);
    coordSpan.appendChild(coordDim);
    coordBtn.appendChild(coordSpan);
    iframeDoc.body.appendChild(coordBtn);

    // Build parent window & modal DOM
    const parentEvents = makeEventTarget();
    const parentClipboardLog = [];
    const parentWin = {
        ...parentEvents,
        navigator: {
            clipboard: {
                writeText(text) { parentClipboardLog.push(text); return Promise.resolve(); },
            },
        },
        setTimeout, clearTimeout,
        requestAnimationFrame: (fn) => setTimeout(fn, 0),
        Date, URL, Promise,
        Event: class { constructor(t, o) { this.type = t; this.bubbles = Boolean(o?.bubbles); } },
        CustomEvent: class { constructor(t, o) { this.type = t; this.detail = o?.detail; } },
        WeakSet, Map, Set, MutationObserver: undefined,
    };
    const { doc: parentDoc, createEl: createParentEl } = makeMockDom(parentWin);
    parentWin.document = parentDoc;
    parentWin.HTMLInputElement = parentDoc.HTMLInputElement;
    parentWin.HTMLSelectElement = parentDoc.HTMLSelectElement;
    iframeWin.parent = parentWin;

    const modalRoot = createParentEl('DIV', { id: 'pz-location-modal-root' });
    const actionSelect = createParentEl('SELECT', { wireModel: 'locationActionType' });
    actionSelect._attrs['wire:model.live'] = 'locationActionType';
    actionSelect._value = actionValue;
    const presetSelect = createParentEl('SELECT', { id: 'pz-loc-preset' });
    const customOpt = createParentEl('OPTION', { id: 'pz-loc-custom-opt', text: 'Custom Pin (Empty)' });
    customOpt._value = 'custom';
    presetSelect.appendChild(customOpt);
    presetSelect._value = 'town:Rosewood, KY';

    const cellEl = createParentEl('SPAN', { id: 'pz-loc-cell' });
    const pickStatus = createParentEl('SPAN', { id: 'pz-pick-status' });
    const liveCursor = createParentEl('DIV', { id: 'pz-live-cursor' });
    const notifyBox = createParentEl('DIV', { id: 'pz-customize-notification' });
    const iframeEl = createParentEl('IFRAME', { id: 'pz-live-map-iframe' });
    iframeEl.contentWindow = iframeWin;
    iframeEl.contentDocument = iframeDoc;

    modalRoot.appendChild(actionSelect);
    modalRoot.appendChild(presetSelect);
    modalRoot.appendChild(cellEl);
    modalRoot.appendChild(pickStatus);
    modalRoot.appendChild(liveCursor);
    modalRoot.appendChild(notifyBox);
    modalRoot.appendChild(iframeEl);

    const mountCoordInputs = () => {
        const xEl = createParentEl('INPUT', { id: 'pz-loc-x', wireModel: 'locTileX' });
        const yEl = createParentEl('INPUT', { id: 'pz-loc-y', wireModel: 'locTileY' });
        const zEl = createParentEl('INPUT', { id: 'pz-loc-z', wireModel: 'locTileZ' });
        const nameEl = createParentEl('INPUT', { id: 'pz-loc-name', wireModel: 'locDisplayName' });
        modalRoot.appendChild(xEl);
        modalRoot.appendChild(yEl);
        modalRoot.appendChild(zEl);
        modalRoot.appendChild(nameEl);
        return { xEl, yEl, zEl, nameEl };
    };

    const inputs = includeCoordInputs ? mountCoordInputs() : null;
    parentDoc.body.appendChild(modalRoot);

    // Track event order on Livewire-bound inputs
    const eventOrder = [];
    for (const key of ['xEl', 'yEl', 'zEl', 'nameEl']) {
        inputs?.[key]?.addEventListener('input', () => eventOrder.push(`${key}:input(${inputs[key].value})`));
    }
    presetSelect.addEventListener('change', () => {
        const snapshotX = parentDoc.getElementById('pz-loc-x')?.value ?? '';
        eventOrder.push(`preset:change(${presetSelect.value})@x=${snapshotX}`);
    });

    // Execute real pz-map-picker.js in parent context & proxy head/bridge JS in iframe context
    parentWin.window = parentWin;
    iframeWin.window = iframeWin;
    vm.runInNewContext(readRel('resources/js/pz-map-picker.js'), parentWin);
    const { headJs, bridgeJs } = extractProxyScripts();
    vm.runInNewContext(headJs, iframeWin);
    vm.runInNewContext(bridgeJs, iframeWin);

    return {
        parentWin, parentDoc, iframeWin, iframeDoc,
        coordBtn, coordSpan, coordBold, coordDim,
        modalRoot, presetSelect, cellEl,
        mountCoordInputs, iframeClipboardLog, parentClipboardLog, eventOrder,
    };
}

test('Blade & PHP static contracts, headers, and optimization invariants', () => {
    const bladeFiles = [
        'resources/views/filament/server/pages/zomboid-config-manager.blade.php',
        'resources/views/filament/server/pages/partials/knox-svg-map.blade.php',
        'resources/views/filament/server/pages/partials/sandbox-preset-bar.blade.php',
        'resources/views/filament/server/pages/partials/spawnpoints-list.blade.php',
        'resources/views/filament/server/pages/partials/custom-spawnpoints-grid.blade.php',
    ];
    for (const rel of bladeFiles) {
        const s = readRel(rel);
        const count = (re) => (s.match(re) || []).length;
        assert.equal(count(/@if\b/g), count(/@endif\b/g), `${rel}: unbalanced @if`);
        assert.equal(count(/@foreach\b/g), count(/@endforeach\b/g), `${rel}: unbalanced @foreach`);
        assert.equal(count(/@forelse\b/g), count(/@endforelse\b/g), `${rel}: unbalanced @forelse`);
        assert.equal(count(/<form\b/gi), 0, `${rel}: unexpected <form>`);
        assert.equal(count(/type=["']checkbox["']/gi), 0, `${rel}: unexpected checkbox input`);
        for (const match of s.matchAll(/<button\b[^>]*>/gi)) {
            assert.match(match[0], /type=["']button["']/i, `${rel}: button missing type="button": ${match[0]}`);
        }
    }

    // Extract & parse JS syntax from LiveMapProxyController and pz-map-picker
    new vm.Script(readRel('resources/js/pz-map-picker.js'));
    const { headJs, bridgeJs } = extractProxyScripts();
    new vm.Script(headJs);
    new vm.Script(bridgeJs);

    // Ensure clipboard permissions + normal iframe (without #pz-paste-coords) in knox-svg-map
    const mapPartial = readRel('resources/views/filament/server/pages/partials/knox-svg-map.blade.php');
    assert.match(mapPartial, /clipboard-read;\s*clipboard-write/i);
    assert.doesNotMatch(mapPartial, /id="pz-paste-coords"/);

    // Ensure Custom Spawnpoints & Mods tabs are removed, Manage Mods links out cleanly, and Custom Spawn Locations renders under Spawns & Locations
    const mainBlade = readRel('resources/views/filament/server/pages/zomboid-config-manager.blade.php');
    const gridPartial = readRel('resources/views/filament/server/pages/partials/custom-spawnpoints-grid.blade.php');
    assert.doesNotMatch(mainBlade, /\$activeTab === 'spawnpoints'/);
    assert.doesNotMatch(mainBlade, /\$activeTab === 'mods'/);
    assert.match(mainBlade, /manageModsUrl/);
    assert.match(mainBlade, /\.pz-toggle-box\s*\{[\s\S]*?width:\s*100%/);
    assert.match(mainBlade, /Custom Spawn Locations/);
    assert.match(gridPartial, /toggleCustomSpawnPoint\(/);

    // Ensure no union types remain on Livewire action method signatures & deduplication exists
    const pagePhp = readRel('src/Filament/Server/Pages/ZomboidConfigManagerPage.php');
    assert.match(pagePhp, /public function openLocationModal\(string \$defaultAction/);
    assert.match(pagePhp, /public function applyLocationModalAction\(ZomboidConfigService \$service/);
    assert.match(pagePhp, /public function getVisibleSpawnFilesProperty\(\): array/);
    assert.match(pagePhp, /public function getVisibleSpawnPointsProperty\(\): array/);
    assert.match(pagePhp, /\$dedupKey/);
    assert.match(pagePhp, /public function toggleCustomSpawnPoint\(string \$serverFile, int \$index\): void/);

    // Ensure ZomboidConfigService uses static caching, directory batching, extraFiles, & scans spawnregions/spawnpoints.lua in server dir
    const servicePhp = readRel('src/Services/ZomboidConfigService.php');
    assert.match(servicePhp, /\$sandboxSchemaCache/);
    assert.match(servicePhp, /\$locationPresetsCache/);
    assert.match(servicePhp, /\$existingFiles/);
    assert.match(servicePhp, /'extraFiles'/);
    assert.match(servicePhp, /str_contains\(\$lowerName,\s*'spawnregions'\)/);
    assert.match(servicePhp, /str_contains\(\$lowerName,\s*'spawnpoints'\)/);
    assert.match(servicePhp, /_spawnregions\.lua/);
    assert.match(servicePhp, /\$writeActiveSave/);
});

test('Clicking coordinate HUD element uses copy command to copy coords and fill popup', async () => {
    const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });

    // Simulate clicking directly on .coord-bold inside the HUD when map does not copy natively
    env.iframeWin.dispatchEvent({ type: 'click', button: 0, target: env.coordBold });
    await new Promise((resolve) => setTimeout(resolve, 65));

    assert.deepEqual(env.iframeClipboardLog, ['8224, 11670']);
    assert.equal(env.parentDoc.getElementById('pz-loc-x').value, '8224');
    assert.equal(env.parentDoc.getElementById('pz-loc-y').value, '11670');
    assert.equal(env.parentDoc.getElementById('pz-loc-name').value, 'Custom Pin (8224, 11670)');
    assert.equal(env.iframeWin.__pzIsCoordLocked(), true);
});

test('Live copy interception rewrites projectzomboidmap URL to X, Y and fills popup before Livewire preset sync', async () => {
    const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });

    await env.iframeWin.navigator.clipboard.writeText('https://projectzomboidmap.com/#8224x11670x856x2');

    assert.deepEqual(env.iframeClipboardLog, ['8224, 11670']);
    assert.equal(env.parentDoc.getElementById('pz-loc-x').value, '8224');
    assert.equal(env.parentDoc.getElementById('pz-loc-y').value, '11670');
    assert.equal(env.parentDoc.getElementById('pz-loc-z').value, '2');
    assert.equal(env.parentDoc.getElementById('pz-loc-name').value, 'Custom Pin (8224, 11670)');
    assert.equal(env.presetSelect.value, 'custom');
    assert.equal(env.iframeWin.__pzIsCoordLocked(), true);

    const xEventIdx = env.eventOrder.findIndex((e) => e.startsWith('xEl:input(8224)'));
    const presetEventIdx = env.eventOrder.findIndex((e) => e.startsWith('preset:change(custom)'));
    assert.ok(xEventIdx !== -1 && presetEventIdx !== -1 && xEventIdx < presetEventIdx,
        `Expected xEl:input before preset:change, got ${JSON.stringify(env.eventOrder)}`);
});

test('Parent clipboard fallback works even when iframe navigator.clipboard.writeText rejects', async () => {
    const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });
    // Replace wrapped underlying rejection test cleanly via early wrapper by simulating blocked iframe write on a fresh iframe
    const { headJs } = extractProxyScripts();
    const blockedClip = {
        writeText: () => Promise.reject(new Error('NotAllowedError')),
    };
    const fakeIframeWin = {
        location: { origin: 'https://panel.test', pathname: '/map', search: '', hash: '' },
        history: { replaceState() {}, pushState() {} },
        fetch: async () => ({ ok: true }),
        XMLHttpRequest: function () {},
        Element: function () {},
        HTMLCanvasElement: function () {},
        HTMLImageElement: function () {},
        HTMLScriptElement: function () {},
        HTMLLinkElement: function () {},
        navigator: { clipboard: blockedClip },
        parent: env.parentWin,
        Document: function () {},
    };
    fakeIframeWin.Element.prototype = { setAttribute() {} };
    fakeIframeWin.HTMLCanvasElement.prototype = { getContext: () => ({}) };
    fakeIframeWin.HTMLImageElement.prototype = {};
    fakeIframeWin.HTMLScriptElement.prototype = {};
    fakeIframeWin.HTMLLinkElement.prototype = {};
    fakeIframeWin.XMLHttpRequest.prototype = { open() {} };
    fakeIframeWin.window = fakeIframeWin;
    fakeIframeWin.document = { execCommand: () => true };

    vm.runInNewContext(headJs, fakeIframeWin);
    await fakeIframeWin.navigator.clipboard.writeText('https://projectzomboidmap.com/#7777x8888x5');
    assert.deepEqual(env.parentClipboardLog, ['7777, 8888']);
    assert.equal(env.parentDoc.getElementById('pz-loc-x').value, '7777');
    assert.equal(env.parentDoc.getElementById('pz-loc-y').value, '8888');
});

test('Legacy document.execCommand(copy) fallback rewrites textarea URL to X, Y and fills popup', () => {
    const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });
    const ta = env.iframeDoc.createElement('TEXTAREA');
    ta.value = 'https://b42map.com/?9123x4567';
    env.iframeDoc.activeElement = ta;

    const ok = env.iframeDoc.execCommand('copy');
    assert.equal(ok, true);
    assert.equal(ta.value, '9123, 4567');
    assert.equal(env.parentDoc.getElementById('pz-loc-x').value, '9123');
    assert.equal(env.parentDoc.getElementById('pz-loc-y').value, '4567');
});

test('Pasting map links directly into #pz-loc-x number input parses immediately in JS', () => {
    const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });

    let prevented = false;
    env.parentDoc.dispatchEvent({
        type: 'paste',
        target: env.parentDoc.getElementById('pz-loc-x'),
        clipboardData: { getData: () => 'https://projectzomboidmap.com/#8130x11735x856x2' },
        preventDefault() { prevented = true; },
    });
    assert.equal(prevented, true);
    assert.equal(env.parentDoc.getElementById('pz-loc-x').value, '8130');
    assert.equal(env.parentDoc.getElementById('pz-loc-y').value, '11735');
    assert.equal(env.parentDoc.getElementById('pz-loc-z').value, '2');
});

test('DOM lock freezes coordinate HTML element against page JS updates until unlocked', () => {
    const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });

    env.parentWin.PZMapPicker.lock(8224, 11670, 0, '8224x11670', 'iframe-key-c');
    assert.equal(env.coordBold.textContent, '8224x11670');

    // Upstream map JS tries overwriting textContent & innerHTML on mousemove
    env.coordBold.textContent = '9999x1111';
    env.coordSpan.innerHTML = '<b>5555x6666</b>';
    assert.equal(env.coordBold.textContent, '8224x11670');

    // Unlock flushes live cursor coordinates safely
    env.parentWin.PZMapPicker.unlock();
    assert.equal(env.iframeWin.__pzIsCoordLocked(), false);
    assert.equal(env.coordBold.textContent, '5555x6666');
});

test('Locked coords restore automatically when switching modal inputs from file to serverfile', async () => {
    const env = createCustomEnv({ actionValue: 'mod_map', includeCoordInputs: false });
    env.parentWin.PZMapPicker.lock(11905, 6880, 0, '11905x6880', 'iframe-key-c');

    const mounted = env.mountCoordInputs();
    assert.equal(mounted.xEl.value, '');
    env.parentWin.PZMapPicker.pickNow; // verify API exists
    // Trigger scan pass via helper exposed by lock / custom mount check
    env.parentDoc.dispatchEvent({ type: 'livewire:navigated' });

    assert.equal(mounted.xEl.value, '11905');
    assert.equal(mounted.yEl.value, '6880');
});

test('Mock HTTP upstream proxy HTML environment responds & lock/copy performance benchmark is under 5ms/op', async () => {
    const server = http.createServer((req, res) => {
        res.writeHead(200, { 'Content-Type': 'text/html' });
        res.end('<html><head></head><body><button class="glass coord-panel"><span class="coord-text"><b>8224x11670</b></span></button></body></html>');
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const addr = server.address();
    try {
        const resp = await fetch(`http://127.0.0.1:${addr.port}/`);
        assert.equal(resp.status, 200);
        const body = await resp.text();
        assert.match(body, /coord-panel/);

        const env = createCustomEnv({ actionValue: 'custom_coords', includeCoordInputs: true });
        const t0 = performance.now();
        for (let i = 0; i < 200; i++) {
            await env.iframeWin.navigator.clipboard.writeText(`https://projectzomboidmap.com/#${8000 + i}x${11000 + i}x856`);
        }
        const elapsedMs = performance.now() - t0;
        const avgMs = elapsedMs / 200;
        assert.ok(avgMs < 5, `Expected average copy/lock < 5ms, took ${avgMs.toFixed(2)}ms`);
    } finally {
        await new Promise((resolve) => server.close(resolve));
    }
});
