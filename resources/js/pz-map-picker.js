(function () {
    if (window.PZMapPicker && window.PZMapPicker.__version === '2.3.0') {
        return;
    }

    const nativeInputSetter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value')?.set;
    const nativeSelectSetter = Object.getOwnPropertyDescriptor(window.HTMLSelectElement.prototype, 'value')?.set;

    const state = {
        __version: '2.3.0',
        lastPickAt: 0,
        lastCoords: null,
        locked: false,
        lockedCoords: null,
        hookedDocs: new WeakSet(),
        sameOrigin: null,
        lastCursorText: '',
        scanRaf: 0,
    };

    function parseXY(rawText, doc) {
        if (!rawText) return null;
        const clean = String(rawText)
            .replace(/\u00A0/g, ' ')
            .replace(/[\u00D7\u2715\u2716]/g, 'x')
            .replace(/\s+/g, ' ')
            .trim();
        if (!clean) return null;

        const m = clean.match(/(\d{1,5})\s*[xX,;\s]\s*(\d{1,5})/);
        if (!m) return null;

        const x = parseInt(m[1], 10);
        const y = parseInt(m[2], 10);
        if (!Number.isFinite(x) || !Number.isFinite(y)) return null;
        if (x < 0 || x > 24000 || y < 0 || y > 24000) return null;

        let z = 0;
        try {
            const hash = String(doc?.defaultView?.location?.hash || '');
            const hm = hash.match(/#\d+x\d+x[\d.]+x(-?\d{1,2})/i);
            if (hm) {
                const parsedZ = parseInt(hm[1], 10);
                if (Number.isFinite(parsedZ) && parsedZ >= 0 && parsedZ <= 15) {
                    z = parsedZ;
                }
            }
        } catch (_) { }

        return { x, y, z, raw: `${x}x${y}` };
    }

    function parseMapLink(text) {
        if (!text) return null;
        const str = String(text).trim();
        if (!str) return null;

        let m = str.match(/#\/?(\d{1,5})x(\d{1,5})(?:x[\d.]+(?:x(-?\d{1,2}))?)?/i)
            || str.match(/[?&](\d{1,5})x(\d{1,5})(?:x[\d.]+(?:x(-?\d{1,2}))?)?/i);

        if (!m) {
            const xm = str.match(/[?&]x=(\d{1,5})(?:&|$)/i);
            const ym = str.match(/[?&]y=(\d{1,5})(?:&|$)/i);
            if (xm && ym) {
                const zm = str.match(/[?&]z=(-?\d{1,2})(?:&|$)/i);
                m = [str, xm[1], ym[1], zm ? zm[1] : undefined];
            }
        }

        if (!m) {
            const rawMatch = str.match(/(?:^|\b)(\d{1,5})\s*[xX,;\s]\s*(\d{1,5})(?:\s*[xX,;\s]\s*(-?\d{1,2}))?(?:\b|$)/);
            if (rawMatch) {
                m = rawMatch;
            }
        }

        if (!m) return null;

        const rx = parseInt(m[1], 10);
        const ry = parseInt(m[2], 10);
        if (!Number.isFinite(rx) || !Number.isFinite(ry)) return null;

        const x = Math.max(0, Math.min(24000, rx));
        const y = Math.max(0, Math.min(24000, ry));
        let z = 0;
        if (m[3] !== undefined) {
            const pz = parseInt(m[3], 10);
            if (Number.isFinite(pz)) {
                z = Math.max(0, Math.min(15, pz));
            }
        }
        return { x, y, z, raw: `${x}x${y}` };
    }

    function readCoordEl(el, doc) {
        if (!el) return null;
        const clone = el.cloneNode(true);
        clone.querySelectorAll('.coord-dim').forEach((dim) => dim.remove());
        return parseXY(clone.textContent || clone.innerText || '', doc);
    }

    /**
     * Reads live map coordinates from `.coord-text b` / `.coord-text` first,
     * then falls back to `.coord-panel` / `#coordinates` / `.coordinates` / `[class*="coord" i]`
     * and finally URL hash/query (`?XxY` / `#XxYxZ`) for pzmap.org / b42map.com.
     */
    function readExactCoordTextB(doc) {
        if (!doc) return null;

        // 1. Prefer iframe's __pzGetMapCoords() first (it holds live cursor coords even when DOM HUD element is frozen)
        try {
            if (typeof doc.defaultView?.__pzGetMapCoords === 'function') {
                const c = doc.defaultView.__pzGetMapCoords();
                if (c && Number.isFinite(c.x) && Number.isFinite(c.y)) {
                    return { x: c.x, y: c.y, z: c.z ?? 0, raw: `${c.x}x${c.y}` };
                }
            }
        } catch (_) { }

        try {
            const bold = doc.querySelector('.coord-text b, .coord-text strong');
            if (bold) {
                const parsed = parseXY(bold.textContent || bold.innerText || '', doc);
                if (parsed) return parsed;
            }
        } catch (_) { }

        try {
            const span = doc.querySelector('.coord-text');
            if (span) {
                const parsed = readCoordEl(span, doc);
                if (parsed) return parsed;
            }
        } catch (_) { }

        try {
            const fallbackEls = doc.querySelectorAll('.coord-panel, #coordinates, .coordinates, [class*="coord" i]');
            for (let i = 0; i < fallbackEls.length; i++) {
                const parsed = readCoordEl(fallbackEls[i], doc);
                if (parsed) return parsed;
            }
        } catch (_) { }

        try {
            const loc = doc.defaultView?.location;
            const locStr = String(loc?.hash || '') + ' ' + String(loc?.search || '');
            const um = locStr.match(/[?#&](\d{1,5})x(\d{1,5})(?:x[\d.]+(?:x(-?\d{1,2}))?)?/i);
            if (um) {
                const x = parseInt(um[1], 10);
                const y = parseInt(um[2], 10);
                if (Number.isFinite(x) && Number.isFinite(y) && x >= 0 && x <= 24000 && y >= 0 && y <= 24000) {
                    let z = 0;
                    if (um[3] !== undefined) {
                        const pz = parseInt(um[3], 10);
                        if (Number.isFinite(pz) && pz >= 0 && pz <= 15) z = pz;
                    }
                    return { x, y, z, raw: `${x}x${y}` };
                }
            }
        } catch (_) { }

        return null;
    }

    function setVisualValue(el, value, dispatchEvents) {
        if (!el) return;
        const str = String(value);
        if (el.tagName === 'SELECT' && nativeSelectSetter) {
            nativeSelectSetter.call(el, str);
        } else if (el.tagName === 'INPUT' && nativeInputSetter) {
            nativeInputSetter.call(el, str);
        } else {
            el.value = str;
        }
        if (dispatchEvents) {
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    function showMapToast(doc, message, isError) {
        if (!doc || !doc.body) return;
        let toast = doc.getElementById('pz-picker-toast');
        if (!toast) {
            toast = doc.createElement('div');
            toast.id = 'pz-picker-toast';
            toast.style.cssText = 'position:fixed;left:14px;bottom:14px;z-index:2147483647;padding:8px 12px;border-radius:8px;font:600 12px ui-monospace,SFMono-Regular,monospace;color:#f8fafc;pointer-events:none;box-shadow:0 8px 24px rgba(0,0,0,0.65);transition:opacity 180ms ease;';
            doc.body.appendChild(toast);
        }
        toast.style.background = isError ? 'rgba(185,28,28,0.95)' : 'rgba(8,145,178,0.95)';
        toast.textContent = message;
        toast.style.opacity = '1';
        clearTimeout(toast.__timer);
        toast.__timer = setTimeout(() => {
            toast.style.opacity = '0';
        }, 2000);
    }

    function updateCellLabel(x, y) {
        const cellEl = document.getElementById('pz-loc-cell');
        if (!cellEl) return;
        if (Number.isFinite(x) && Number.isFinite(y) && (x > 0 || y > 0)) {
            const nx = Math.max(0, Math.round(x));
            const ny = Math.max(0, Math.round(y));
            cellEl.textContent = `Cell ${Math.floor(nx / 300)},${Math.floor(ny / 300)} · Tile (${nx % 300}, ${ny % 300})`;
        } else {
            cellEl.textContent = 'No coordinates selected · Hover map and press C or middle-click to lock';
        }
    }

    function updateLockIndicators(coords, source) {
        const pickEl = document.getElementById('pz-pick-status');
        const badgeEl = document.getElementById('pz-lock-badge');

        if (state.locked && coords) {
            if (pickEl) {
                clearTimeout(pickEl.__timer);
                pickEl.textContent = source === 'clipboard'
                    ? `Copied & Locked: ${coords.x}, ${coords.y}`
                    : `Locked: ${coords.x}, ${coords.y}`;
                pickEl.style.display = 'inline-block';
                pickEl.style.color = '#34d399';
            }
            if (badgeEl) {
                badgeEl.textContent = `Locked: ${coords.x}, ${coords.y}`;
                badgeEl.style.display = 'inline-flex';
            }
        } else {
            if (pickEl) {
                clearTimeout(pickEl.__timer);
                pickEl.textContent = 'Unlocked';
                pickEl.style.color = '#94a3b8';
                pickEl.style.display = 'inline-block';
                pickEl.__timer = setTimeout(() => {
                    pickEl.style.display = 'none';
                }, 1600);
            }
            if (badgeEl) {
                badgeEl.textContent = 'Unlocked';
                badgeEl.style.display = 'none';
            }
        }
    }

    function renderLockNotification(coords, errorText) {
        const el = document.getElementById('pz-customize-notification');
        if (!el) return;
        clearTimeout(el.__timer);

        if (errorText) {
            el.innerHTML = `
                <div style="display:flex;align-items:center;gap:8px;padding:8px 12px;border-radius:6px;font-size:12px;font-weight:500;background:rgba(127,29,29,0.35);border:1px solid rgba(239,68,68,0.45);color:#fca5a5;">
                    <span>${errorText}</span>
                </div>
            `;
            el.style.display = 'block';
            el.__timer = setTimeout(() => {
                if (!state.locked) el.style.display = 'none';
            }, 4000);
            return;
        }

        if (!state.locked || !coords) {
            el.style.display = 'none';
            el.innerHTML = '';
            return;
        }

        const { x, y } = coords;
        const cellX = Math.floor(x / 300);
        const cellY = Math.floor(y / 300);
        const tileX = x % 300;
        const tileY = y % 300;
        el.innerHTML = `
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 12px;border-radius:6px;font-size:12px;background:rgba(6,78,59,0.45);border:1px solid rgba(52,211,153,0.45);color:#6ee7b7;box-shadow:0 4px 14px rgba(0,0,0,0.35);">
                <div style="min-width:0;line-height:1.35;">
                    <span style="font-weight:600;color:#a7f3d0;">Coordinates Locked:</span>
                    <code style="font-family:monospace;background:rgba(0,0,0,0.35);padding:1px 6px;border-radius:4px;margin-left:4px;color:#f8fafc;font-weight:700;">${x}, ${y}</code>
                    <span style="font-size:11px;color:#a7f3d0;opacity:0.85;margin-left:4px;">(Cell ${cellX},${cellY}, Tile ${tileX},${tileY})</span>
                </div>
                <button type="button" id="pz-unlock-btn" style="font-size:10px;text-transform:uppercase;letter-spacing:0.05em;background:rgba(15,23,42,0.75);border:1px solid rgba(52,211,153,0.5);padding:3px 8px;border-radius:4px;font-weight:700;color:#a7f3d0;flex-shrink:0;cursor:pointer;">
                    Unlock
                </button>
            </div>
        `;
        el.style.display = 'block';
    }

    function updateCursorBadge(text, isError) {
        if (text === state.lastCursorText) return;
        state.lastCursorText = text;
        const el = document.getElementById('pz-live-cursor');
        if (!el) return;
        el.textContent = text;
        el.style.color = isError ? '#f87171' : '#38bdf8';
    }

    function unlockCoords() {
        state.locked = false;
        state.lockedCoords = null;
        renderLockNotification(null, null);
        updateLockIndicators(null);

        try {
            const iframe = document.getElementById('pz-live-map-iframe');
            iframe?.contentWindow?.__pzUnlockCoordElement?.();
        } catch (_) { }

        const xEl = document.getElementById('pz-loc-x');
        const yEl = document.getElementById('pz-loc-y');
        if (!xEl?.value && !yEl?.value) {
            const cellEl = document.getElementById('pz-loc-cell');
            if (cellEl) {
                cellEl.textContent = 'Type coords or Lock from map (C / Middle-click)';
            }
        }
    }

    window.addEventListener('pz-unlock-coords', unlockCoords);

    function lockCoords(coords, iframeDoc, source) {
        const now = Date.now();
        const isClipboard = source === 'clipboard';
        if (!isClipboard && now - state.lastPickAt < 180) {
            return;
        }
        state.lastPickAt = now;

        if (!coords || !Number.isFinite(coords.x) || !Number.isFinite(coords.y)) {
            renderLockNotification(null, 'Move mouse over map first (no coordinates detected)');
            if (iframeDoc) showMapToast(iframeDoc, 'Move mouse over map first (no coordinates detected)', true);
            return;
        }

        const x = Math.max(0, Math.min(24000, Math.round(coords.x)));
        const y = Math.max(0, Math.min(24000, Math.round(coords.y)));
        const z = Math.max(0, Math.min(15, Math.round(Number(coords.z) || 0)));
        const label = `Custom Pin (${x}, ${y})`;

        state.locked = true;
        state.lockedCoords = { x, y, z };

        const xEl = document.getElementById('pz-loc-x');
        const yEl = document.getElementById('pz-loc-y');
        const zEl = document.getElementById('pz-loc-z');
        const nameEl = document.getElementById('pz-loc-name');
        const presetEl = document.getElementById('pz-loc-preset');

        // Dispatch input/change first so deferred wire:model syncs client-side $wire before any wire:model.live switch
        setVisualValue(xEl, x, true);
        setVisualValue(yEl, y, true);
        setVisualValue(zEl, z, true);

        if (nameEl) {
            const currentName = String(nameEl.value || '').trim();
            if (currentName === '' || currentName.startsWith('Custom Pin')) {
                setVisualValue(nameEl, label, true);
            }
        }

        // Select 'custom' only for custom_coords / forced_spawn and update #pz-loc-custom-opt text
        if (presetEl) {
            let customOpt = document.getElementById('pz-loc-custom-opt') || presetEl.querySelector('option[value="custom"]');
            if (!customOpt) {
                customOpt = document.createElement('option');
                customOpt.id = 'pz-loc-custom-opt';
                customOpt.value = 'custom';
                presetEl.prepend(customOpt);
            }
            customOpt.textContent = label;

            const actionEl = document.querySelector('#pz-location-modal-root select[wire\\:model\\.live="locationActionType"], #pz-location-modal-root select[wire\\:model="locationActionType"]');
            const actionVal = actionEl ? actionEl.value : 'custom_coords';
            if ((actionVal === 'custom_coords' || actionVal === 'forced_spawn') && presetEl.value !== 'custom') {
                setVisualValue(presetEl, 'custom', true);
            }
        }

        try {
            const win = iframeDoc?.defaultView || document.getElementById('pz-live-map-iframe')?.contentWindow;
            win?.__pzLockCoordElement?.(state.lockedCoords);
        } catch (_) { }

        updateCellLabel(x, y);
        updateLockIndicators(state.lockedCoords, source);
        renderLockNotification(state.lockedCoords, null);
        if (iframeDoc) {
            const toastMsg = source === 'clipboard'
                ? `Copied & Locked: ${x}, ${y}`
                : `Locked HUD & Coords: ${x}, ${y}`;
            showMapToast(iframeDoc, toastMsg, false);
        }
    }

    function pickFromCurrentIframe() {
        const iframe = document.getElementById('pz-live-map-iframe');
        if (!iframe) return false;

        let doc = null;
        try {
            doc = iframe.contentDocument;
            void doc?.URL;
            state.sameOrigin = true;
        } catch (_) {
            state.sameOrigin = false;
            updateCursorBadge('ERROR: Map iframe redirected cross-origin — cannot read coordinates', true);
            renderLockNotification(null, 'Map iframe is cross-origin (upstream fetch failed). Clear cache & check server access.');
            return false;
        }

        const coords = readExactCoordTextB(doc) || state.lastCoords;
        lockCoords(coords, doc);
        return Boolean(coords);
    }

    function installClipboardInterceptor(win, doc) {
        if (!win || !doc || win.__pzCopyInterceptorInstalled) return;
        win.__pzCopyInterceptorInstalled = true;

        const clip = win.navigator?.clipboard;
        let wrappedClipboard = false;
        if (clip && typeof clip.writeText === 'function') {
            const origWriteText = clip.writeText;
            const wrapped = function (text) {
                let outText = text;
                const parsed = parseMapLink(text);
                if (parsed) {
                    outText = `${parsed.x}, ${parsed.y}`;
                    lockCoords(parsed, doc, 'clipboard');
                }
                return origWriteText.call(this || clip, outText);
            };
            try {
                Object.defineProperty(clip, 'writeText', {
                    configurable: true,
                    writable: true,
                    enumerable: true,
                    value: wrapped,
                });
                wrappedClipboard = (clip.writeText === wrapped);
            } catch (_) { }
        }

        if (!wrappedClipboard && typeof win.Clipboard === 'function' && win.Clipboard.prototype?.writeText) {
            const origProtoWriteText = win.Clipboard.prototype.writeText;
            try {
                Object.defineProperty(win.Clipboard.prototype, 'writeText', {
                    configurable: true,
                    writable: true,
                    enumerable: true,
                    value: function (text) {
                        let outText = text;
                        const parsed = parseMapLink(text);
                        if (parsed) {
                            outText = `${parsed.x}, ${parsed.y}`;
                            lockCoords(parsed, doc, 'clipboard');
                        }
                        return origProtoWriteText.call(this, outText);
                    },
                });
            } catch (_) { }
        }

        if (typeof doc.execCommand === 'function') {
            const origExecCommand = doc.execCommand;
            doc.execCommand = function (cmd) {
                if (typeof cmd === 'string' && cmd.toLowerCase() === 'copy') {
                    const active = doc.activeElement;
                    if (active && (active.tagName === 'TEXTAREA' || active.tagName === 'INPUT')) {
                        const parsed = parseMapLink(active.value);
                        if (parsed) {
                            const coordStr = `${parsed.x}, ${parsed.y}`;
                            active.value = coordStr;
                            active.select?.();
                            try { active.setSelectionRange?.(0, coordStr.length); } catch (_) { }
                            lockCoords(parsed, doc, 'clipboard');
                            return origExecCommand.apply(this, arguments);
                        }
                    } else {
                        const sel = win.getSelection ? win.getSelection() : null;
                        const parsed = parseMapLink(sel ? sel.toString() : '');
                        if (parsed) {
                            const coordStr = `${parsed.x}, ${parsed.y}`;
                            const ta = doc.createElement('textarea');
                            ta.value = coordStr;
                            ta.setAttribute('readonly', '');
                            ta.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;';
                            const host = doc.body || doc.documentElement;
                            const ranges = [];
                            if (sel) {
                                for (let i = 0; i < sel.rangeCount; i++) ranges.push(sel.getRangeAt(i));
                            }
                            host.appendChild(ta);
                            try {
                                ta.select();
                                try { ta.setSelectionRange?.(0, coordStr.length); } catch (_) { }
                                const ok = origExecCommand.apply(this, arguments);
                                lockCoords(parsed, doc, 'clipboard');
                                return ok;
                            } finally {
                                ta.remove();
                                if (sel && ranges.length) {
                                    try {
                                        sel.removeAllRanges();
                                        ranges.forEach((r) => sel.addRange(r));
                                    } catch (_) { }
                                }
                            }
                        }
                    }
                }
                return origExecCommand.apply(this, arguments);
            };
        }
    }

    function hookIframe(iframe) {
        if (!iframe) return;

        let win, doc;
        try {
            win = iframe.contentWindow;
            doc = iframe.contentDocument;
            if (!win || !doc) return;
            void doc.URL;
            state.sameOrigin = true;
        } catch (_) {
            state.sameOrigin = false;
            updateCursorBadge('ERROR: Map iframe redirected cross-origin — cannot read coordinates', true);
            return;
        }

        if (doc.URL === 'about:blank') {
            return;
        }

        if (state.hookedDocs.has(doc)) {
            return;
        }
        state.hookedDocs.add(doc);

        const live = readExactCoordTextB(doc);
        if (live) {
            state.lastCoords = live;
            updateCursorBadge(`Hovering: ${live.x}, ${live.y}`, false);
        }

        installClipboardInterceptor(win, doc);

        // Only attach backup listeners if the iframe's own bridge didn't already bind
        if (!win.__pzIframeCoordReaderV229 && !win.__pzIframeCoordReaderV228 && !win.__pzIframeCoordReaderV227 && !win.__pzIframeCoordReaderV226) {
            win.addEventListener('keydown', (e) => {
                if ((e.key === 'c' || e.key === 'C') && !e.ctrlKey && !e.metaKey && !e.altKey) {
                    const tag = (e.target?.tagName || '').toUpperCase();
                    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.target?.isContentEditable) return;
                    e.preventDefault();
                    e.stopPropagation();
                    lockCoords(readExactCoordTextB(doc) || state.lastCoords, doc);
                }
            }, { capture: true });

            win.addEventListener('mousedown', (e) => {
                if (e.button === 1) {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                    lockCoords(readExactCoordTextB(doc) || state.lastCoords, doc);
                }
            }, { capture: true, passive: false });

            win.addEventListener('auxclick', (e) => {
                if (e.button === 1) {
                    e.preventDefault();
                    e.stopPropagation();
                    e.stopImmediatePropagation();
                }
            }, { capture: true, passive: false });

            let moveRaf = false;
            win.addEventListener('mousemove', () => {
                if (moveRaf) return;
                moveRaf = true;
                requestAnimationFrame(() => {
                    moveRaf = false;
                    const c = readExactCoordTextB(doc);
                    if (c) {
                        state.lastCoords = c;
                        updateCursorBadge(`Hovering: ${c.x}, ${c.y}`, false);
                    }
                });
            }, { passive: true });
        }
    }

    function syncLockedCoordsToMountedInputs() {
        if (!state.locked || !state.lockedCoords) return;
        const xEl = document.getElementById('pz-loc-x');
        const yEl = document.getElementById('pz-loc-y');
        if (!xEl || !yEl) return;
        if (String(xEl.value || '').trim() !== '' || String(yEl.value || '').trim() !== '') return;

        const { x, y, z } = state.lockedCoords;
        const label = `Custom Pin (${x}, ${y})`;
        setVisualValue(xEl, x, true);
        setVisualValue(yEl, y, true);
        setVisualValue(document.getElementById('pz-loc-z'), z, true);
        const nameEl = document.getElementById('pz-loc-name');
        if (nameEl && String(nameEl.value || '').trim() === '') {
            setVisualValue(nameEl, label, true);
        }
        updateCellLabel(x, y);
        updateLockIndicators(state.lockedCoords);
        renderLockNotification(state.lockedCoords, null);
    }

    function scan() {
        syncLockedCoordsToMountedInputs();
        const iframe = document.getElementById('pz-live-map-iframe');
        if (!iframe) return;

        if (!iframe.__pzLoadHooked) {
            iframe.__pzLoadHooked = true;
            iframe.addEventListener('load', () => hookIframe(iframe));
        }
        hookIframe(iframe);
    }

    function scheduleScan() {
        if (state.scanRaf) return;
        state.scanRaf = requestAnimationFrame(() => {
            state.scanRaf = 0;
            scan();
        });
    }

    function applyPastedString(rawText) {
        const parsed = parseMapLink(rawText);
        if (!parsed) return false;
        const iframe = document.getElementById('pz-live-map-iframe');
        let doc = null;
        try { doc = iframe?.contentDocument || null; } catch (_) {}
        lockCoords(parsed, doc, 'clipboard');
        window.dispatchEvent(new CustomEvent('pz-map-jump', { detail: { x: parsed.x, y: parsed.y } }));
        return true;
    }

    // Delegated Unlock button & live #pz-loc-cell calculation
    document.addEventListener('click', (e) => {
        if (e.target && e.target.id === 'pz-unlock-btn') {
            e.preventDefault();
            unlockCoords();
        }
    });

    document.addEventListener('paste', (e) => {
        const modal = document.getElementById('pz-location-modal-root');
        if (!modal || !modal.contains(e.target)) return;
        const pasted = e.clipboardData?.getData('text') || '';
        if (!pasted) return;
        const targetId = e.target?.id || '';
        const tag = (e.target?.tagName || '').toUpperCase();
        if (!parseMapLink(pasted)) return;

        if (targetId === 'pz-loc-x' || targetId === 'pz-loc-y'
            || (tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT')) {
            e.preventDefault();
            applyPastedString(pasted);
        }
    }, { capture: true });

    document.addEventListener('input', (e) => {
        const id = e.target?.id;
        if (id === 'pz-loc-x' || id === 'pz-loc-y' || id === 'pz-loc-z') {
            const xEl = document.getElementById('pz-loc-x');
            const yEl = document.getElementById('pz-loc-y');
            const x = parseInt(xEl?.value || '', 10);
            const y = parseInt(yEl?.value || '', 10);
            updateCellLabel(x, y);
            const customOpt = document.getElementById('pz-loc-custom-opt');
            if (customOpt && Number.isFinite(x) && Number.isFinite(y) && (x > 0 || y > 0)) {
                customOpt.textContent = `Custom Pin (${Math.max(0, x)}, ${Math.max(0, y)})`;
            }
        }
    });

    // Parent window 'C' key listener (when focus is on modal/sidebar rather than inside iframe)
    window.addEventListener('keydown', (e) => {
        if ((e.key === 'c' || e.key === 'C') && !e.ctrlKey && !e.metaKey && !e.altKey) {
            const tag = (e.target?.tagName || '').toUpperCase();
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || e.target?.isContentEditable) return;
            if (!document.getElementById('pz-live-map-iframe')) return;
            e.preventDefault();
            pickFromCurrentIframe();
        }
    }, { capture: true });

    // Synchronous parent bridges called by the iframe script
    window.__pzApplyPopupCoords = function (x, y, z, raw, source) {
        const iframe = document.getElementById('pz-live-map-iframe');
        let doc = null;
        try { doc = iframe?.contentDocument || null; } catch (_) { }
        lockCoords({ x: Number(x), y: Number(y), z: Number(z) || 0, raw: raw ? String(raw) : undefined }, doc, source);
    };

    window.__pzUpdateLiveCursor = function (x, y) {
        const nx = Number(x);
        const ny = Number(y);
        if (Number.isFinite(nx) && Number.isFinite(ny)) {
            state.lastCoords = { x: nx, y: ny, z: 0, raw: `${nx}x${ny}` };
            updateCursorBadge(`Hovering: ${nx}, ${ny}`, false);
        }
    };

    window.__pzChangeMapProvider = function (provider, customBase) {
        window.dispatchEvent(new CustomEvent('pz-provider-change', {
            detail: { provider: provider || 'projectzomboidmap', customBase: String(customBase || '') }
        }));
    };

    window.addEventListener('message', (event) => {
        const data = event.data;
        if (!data || typeof data !== 'object') return;
        if (data.type === 'pz-main-hover' || data.type === 'pz-map-hover') {
            window.__pzUpdateLiveCursor(data.x, data.y);
        } else if (data.type === 'pz-main-middle-pick' || data.type === 'pz-map-middle-pick') {
            window.__pzApplyPopupCoords(data.x, data.y, data.z, data.raw, data.source);
        }
    });

    // rAF-debounced MutationObserver attaches hookIframe only when #pz-live-map-iframe mounts (zero DOM edits inside observer)
    function startObserver() {
        if (!document.body || typeof MutationObserver !== 'function') return;
        const observer = new MutationObserver(() => {
            const iframe = document.getElementById('pz-live-map-iframe');
            const xEl = document.getElementById('pz-loc-x');
            const needsSync = state.locked && xEl && String(xEl.value || '').trim() === '';
            if (needsSync || (iframe && (!iframe.__pzLoadHooked || (iframe.contentDocument && !state.hookedDocs.has(iframe.contentDocument))))) {
                scheduleScan();
            }
        });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    if (document.body) {
        startObserver();
    } else {
        document.addEventListener('DOMContentLoaded', startObserver);
    }

    document.addEventListener('livewire:navigated', scan);
    scan();

    window.PZMapPicker = {
        __version: '2.3.0',
        lock(x, y, z, raw, source) {
            const iframe = document.getElementById('pz-live-map-iframe');
            let doc = null;
            try { doc = iframe?.contentDocument || null; } catch (_) { }
            lockCoords({ x: Number(x), y: Number(y), z: Number(z) || 0, raw: raw ? String(raw) : undefined }, doc, source);
        },
        unlock() {
            unlockCoords();
        },
        apply(x, y, z, raw, source) {
            this.lock(x, y, z, raw, source);
        },
        pickNow() {
            return pickFromCurrentIframe();
        },
        debug() {
            const iframe = document.getElementById('pz-live-map-iframe');
            let doc = null;
            let iframeUrl = null;
            let rawBold = null;
            try {
                doc = iframe?.contentDocument || null;
                iframeUrl = doc?.URL || null;
                rawBold = doc?.querySelector('.coord-text b')?.textContent ?? null;
            } catch (_) {
                iframeUrl = 'CROSS-ORIGIN BLOCKED';
            }
            return {
                version: state.__version,
                locked: state.locked,
                lockedCoords: state.lockedCoords,
                iframeFound: Boolean(iframe),
                iframeSrc: iframe?.getAttribute('src') || null,
                iframeActualUrl: iframeUrl,
                sameOrigin: state.sameOrigin,
                iframeReaderActive: Boolean(
                    doc?.defaultView?.__pzIframeCoordReaderV229
                    || doc?.defaultView?.__pzIframeCoordReaderV228
                    || doc?.defaultView?.__pzIframeCoordReaderV227
                    || doc?.defaultView?.__pzIframeCoordReaderV226
                ),
                rawCoordTextB: rawBold,
                parsedCoords: readExactCoordTextB(doc),
                lastCoords: state.lastCoords,
                modalRootFound: Boolean(document.getElementById('pz-location-modal-root')),
            };
        },
    };
})();
