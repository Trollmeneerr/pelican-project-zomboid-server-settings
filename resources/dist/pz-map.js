// Zomboid Config Manager: map picker field (Alpine component, loaded with x-load).
// Renders the projectzomboidmap.com DeepZoom tiles with Leaflet and converts between
// image pixels and Project Zomboid world tiles (isometric, from pzmap2dzi):
//   px = x0 + (wx - wy) * sqr / 2
//   py = y0 + (wx + wy) * sqr / 4 - 1.5 * sqr * floor

const loaded = {};

function loadScript(src) {
    if (window.L) return Promise.resolve();
    return (loaded[src] ??= new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = src;
        s.onload = resolve;
        s.onerror = () => { delete loaded[src]; reject(new Error('Could not load ' + src)); };
        document.head.appendChild(s);
    }));
}

function loadCss(href) {
    if (document.querySelector(`link[data-zcm="${href}"]`)) return;
    const l = document.createElement('link');
    l.rel = 'stylesheet';
    l.href = href;
    l.dataset.zcm = href;
    document.head.appendChild(l);
}

const infoCache = {};

function parseCoords(raw) {
    const s = String(raw || '').trim();
    let m = s.match(/[#?](\d{2,5})x(\d{2,5})(?:x(\d+(?:\.\d+)?))?(?:x(-?\d{1,2}))?/i);
    if (m) return { x: +m[1], y: +m[2], z: m[4] !== undefined ? Math.max(0, +m[4]) : null };
    m = s.match(/\b(\d{2,5})\s*[xX,;\s]\s*(\d{2,5})(?:\s*[xX,;\s]\s*(\d{1,2}))?\b/);
    if (m) return { x: +m[1], y: +m[2], z: m[3] !== undefined ? +m[3] : null };
    return null;
}

const clamp = (v, max) => Math.max(0, Math.min(max, Math.round(+v || 0)));

export default function pzMapField({ state, config }) {
    return {
        state,
        config,
        map: null,
        info: null,
        floor: 0,
        cursor: null,
        hover: null,
        touch: window.matchMedia('(pointer: coarse)').matches,
        goto: '',
        error: null,
        layers: {},
        markerLayer: null,
        pickLayer: null,

        async init() {
            try {
                loadCss(config.leafletCss);
                await loadScript(config.leafletJs);
                this.info = await (infoCache[config.infoUrl] ??= fetch(config.infoUrl, { headers: { Accept: 'application/json' } }).then((r) => {
                    if (!r.ok) throw new Error('map info ' + r.status);
                    return r.json();
                }));
            } catch (e) {
                delete infoCache[config.infoUrl];
                this.error = 'The map could not be loaded (' + e.message + '). You can still type coordinates.';
                return;
            }
            const start = this.single() && this.state ? this.state : config.center;
            this.floor = this.single() && this.state && this.state.z ? +this.state.z : 0;
            this.$nextTick(() => this.build(start));
            this.$watch('state', () => this.drawPicks());
        },

        destroy() {
            this.map?.remove();
            this.map = null;
        },

        single() {
            return this.config.mode === 'single';
        },

        picks() {
            if (this.single()) return this.state && this.state.x !== undefined && this.state.x !== null && this.state.x !== '' ? [this.state] : [];
            return Array.isArray(this.state) ? this.state : [];
        },

        // world tile <-> Leaflet latlng (CRS.Simple, zoom == DZI level, full resolution at maxLevel)
        toLatLng(x, y, z = 0) {
            const i = this.info;
            const px = i.x0 + (x - y) * i.sqr / 2;
            const py = i.y0 + (x + y) * i.sqr / 4 - 1.5 * i.sqr * z;
            const k = Math.pow(2, i.maxLevel);
            return [-py / k, px / k];
        },

        toWorld(latlng, z = 0) {
            const i = this.info;
            const k = Math.pow(2, i.maxLevel);
            const a = latlng.lng * k - i.x0;
            const b = -latlng.lat * k - i.y0 + 1.5 * i.sqr * z;
            return { x: clamp(a / i.sqr + 2 * b / i.sqr, 24000), y: clamp(2 * b / i.sqr - a / i.sqr, 24000) };
        },

        build(start) {
            const L = window.L;
            const i = this.info;
            const el = this.$refs.map;
            if (!el || this.map) return;

            const k = Math.pow(2, i.maxLevel);
            const bounds = L.latLngBounds([-i.h / k, 0], [0, i.w / k]);
            this.map = L.map(el, {
                crs: L.CRS.Simple,
                minZoom: i.maxLevel - 12,
                maxZoom: i.maxLevel + 1,
                zoomSnap: 0.5,
                attributionControl: true,
                maxBounds: bounds.pad(0.1),
                keyboard: false,
            });
            this.map.attributionControl.setPrefix(false).addAttribution('Map tiles: <a href="https://projectzomboidmap.com" target="_blank" rel="noopener">projectzomboidmap.com</a>');

            this.setFloorLayers();
            this.markerLayer = L.layerGroup().addTo(this.map);
            this.pickLayer = L.layerGroup().addTo(this.map);

            for (const m of this.config.markers || []) {
                L.circleMarker(this.toLatLng(m.x, m.y, m.z || 0), { radius: 5, color: '#64748b', weight: 2, fillOpacity: 0.6 })
                    .bindTooltip(m.label || `${m.x}, ${m.y}`)
                    .addTo(this.markerLayer);
            }

            this.map.setView(this.toLatLng(start?.x ?? 10880, start?.y ?? 10040, 0), i.maxLevel - 3);
            if (! this.touch) this.map.on('mousemove', (e) => { this.hover = this.toWorld(e.latlng, this.floor); });
            this.map.on('mouseout', () => { this.hover = null; });
            this.map.on('click', (e) => this.pick(this.toWorld(e.latlng, this.floor)));
            this.drawPicks();
            setTimeout(() => this.map?.invalidateSize(), 150);
        },

        tileLayer(floor) {
            const L = window.L;
            const i = this.info;
            const base = this.config.tilesBase.replace(/\/+$/, '');
            const Layer = L.TileLayer.extend({
                getTileUrl: (c) => {
                    const scale = Math.pow(2, c.z - i.maxLevel);
                    const cols = Math.ceil(Math.ceil(i.w * scale) / i.tileSize);
                    const rows = Math.ceil(Math.ceil(i.h * scale) / i.tileSize);
                    if (c.x < 0 || c.y < 0 || c.x >= cols || c.y >= rows) return 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';
                    return `${base}/layer${floor}_files/${c.z}/${c.x}_${c.y}.${i.format}`;
                },
            });
            return new Layer('', {
                tileSize: i.tileSize,
                minNativeZoom: 0,
                maxNativeZoom: i.maxLevel,
                noWrap: true,
                errorTileUrl: 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==',
                referrerPolicy: 'no-referrer',
            });
        },

        setFloorLayers() {
            if (!this.map) return;
            for (const key of Object.keys(this.layers)) {
                if (+key !== 0 && +key !== this.floor) {
                    this.map.removeLayer(this.layers[key]);
                    delete this.layers[key];
                }
            }
            this.layers[0] ??= this.tileLayer(0).addTo(this.map);
            if (this.floor > 0 && !this.layers[this.floor]) this.layers[this.floor] = this.tileLayer(this.floor).addTo(this.map);
        },

        setFloor(f) {
            this.floor = clamp(f, 7);
            this.setFloorLayers();
            if (this.single() && this.picks().length) this.state = { ...this.state, z: this.floor };
        },

        pick(w) {
            const p = { x: w.x, y: w.y, z: this.floor };
            if (this.single()) this.state = p;
            else this.state = [...this.picks(), p];
        },

        lockHover() {
            if (this.hover) this.pick(this.hover);
        },

        remove(index) {
            if (this.single()) { this.state = null; return; }
            const next = [...this.picks()];
            next.splice(index, 1);
            this.state = next;
        },

        jump() {
            const c = parseCoords(this.goto);
            if (!c) { this.error = 'Paste a map link (…/#8130x11735x5) or coordinates like 8130, 11735.'; return; }
            this.error = null;
            if (c.z !== null) this.setFloor(c.z);
            this.map?.setView(this.toLatLng(c.x, c.y, this.floor), Math.max(this.map.getZoom(), this.info.maxLevel - 2));
            this.pick({ x: clamp(c.x, 24000), y: clamp(c.y, 24000) });
            this.goto = '';
        },

        drawPicks() {
            if (!this.map || !this.pickLayer) return;
            const L = window.L;
            this.pickLayer.clearLayers();
            this.picks().forEach((p, idx) => {
                L.circleMarker(this.toLatLng(+p.x, +p.y, +(p.z || 0)), { radius: 7, color: '#10b981', weight: 3, fillOpacity: 0.9 })
                    .bindTooltip(this.single() ? `${p.x}, ${p.y}` : `#${idx + 1}: ${p.x}, ${p.y}`)
                    .addTo(this.pickLayer);
            });
        },

        cellText(p) {
            return p ? `${p.x}, ${p.y} · cell ${Math.floor(p.x / 256)},${Math.floor(p.y / 256)}` : '';
        },

        mapUrl(p) {
            return `https://projectzomboidmap.com/#${p.x}x${p.y}x5`;
        },
    };
}
