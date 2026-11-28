<div wire:ignore
     x-data="{
         x: {{ (int) $locTileX }},
         y: {{ (int) $locTileY }},
         provider: @js($liveMapProvider ?? 'projectzomboidmap'),
         customBase: @js($customLiveMapBaseUrl ?? ''),
         iframeUrl: '',

         init() {
             this.updateIframeUrl();
         },

         buildUrl() {
             const cx = (this.x && Number(this.x) > 0) ? Math.round(this.x) : 8130;
             const cy = (this.y && Number(this.y) > 0) ? Math.round(this.y) : 11735;
             const prov = (this.provider || 'projectzomboidmap').replace(/[^A-Za-z0-9_-]/g, '');
             const basePath = `/zomboid-config/live-map-frame/${prov}`;
             const customUrl = (this.customBase || '').trim();
             const hash = `#${cx}x${cy}x5`;
             if (prov === 'custom' && customUrl !== '') {
                 return `${basePath}?${cx}x${cy}&base=${encodeURIComponent(customUrl)}${hash}`;
             }
             return `${basePath}?${cx}x${cy}${hash}`;
         },

         updateIframeUrl() {
             this.iframeUrl = this.buildUrl();
         },

         jumpTo(nx, ny) {
             const tx = Math.max(0, Math.min(24000, Number(nx) || 0));
             const ty = Math.max(0, Math.min(24000, Number(ny) || 0));
             if (tx === this.x && ty === this.y) return;
             this.x = tx;
             this.y = ty;
             this.updateIframeUrl();
         },

         onProviderChange() {
             if (typeof window.__pzChangeMapProvider === 'function') {
                 window.__pzChangeMapProvider(this.provider, this.customBase);
             }
             this.updateIframeUrl();
         }
     }"
     x-on:pz-map-jump.window="jumpTo($event.detail.x, $event.detail.y)"
     class="pz-map-column">

    {{-- Above Map: Map Selector ONLY --}}
    <div class="pz-row">
        <select x-model="provider"
                @change="onProviderChange()"
                class="pz-select"
                aria-label="Choose Map">
            <option value="projectzomboidmap">projectzomboidmap.com (Build 42)</option>
            <option value="pzmap">pzmap.org (Official Build 42)</option>
            <option value="custom">Custom Map Website URL...</option>
        </select>

        <template x-if="provider === 'custom'">
            <input type="text"
                   x-model="customBase"
                   @change="onProviderChange()"
                   placeholder="https://projectzomboidmap.com"
                   class="pz-input font-mono text-xs">
        </template>
    </div>

    {{-- Fluid Full-Width Map Viewport --}}
    <div class="pz-map-viewport pz-map-stage">
        <iframe id="pz-live-map-iframe"
                x-ref="liveIframe"
                :src="iframeUrl"
                title="Project Zomboid Build 42 Interactive Map"
                style="position: absolute; inset: 0; width: 100%; height: 100%; border: 0; display: block; background: #050911;"
                allow="clipboard-read; clipboard-write; fullscreen"></iframe>
    </div>
</div>
