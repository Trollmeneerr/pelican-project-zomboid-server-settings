@php
    $cfg = array_merge([
        'mode' => 'multi',
        'markers' => [],
        'center' => ['x' => 10880, 'y' => 10040],
    ], $getViewData() ?? [], [
        'leafletJs' => route('zomboid-config-manager.asset', ['file' => 'leaflet.js']) . '?v=1.9.4',
        'leafletCss' => route('zomboid-config-manager.asset', ['file' => 'leaflet.css']) . '?v=1.9.4',
        'infoUrl' => route('zomboid-config-manager.map-info'),
        'tilesBase' => config('zomboid-config-manager.map.tiles_base'),
    ]);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-load
        x-load-src="{{ route('zomboid-config-manager.asset', ['file' => 'pz-map.js']) }}?v={{ \ZomboidConfigManager\ZomboidConfigManagerPlugin::VERSION }}"
        x-data="pzMapField({ state: $wire.$entangle(@js($getStatePath())), config: @js($cfg) })"
        x-on:keydown.c.window="if (! ['INPUT', 'TEXTAREA', 'SELECT'].includes($event.target.tagName)) lockHover()"
        wire:ignore.self
        style="display:grid;gap:.6rem"
    >
        <div style="display:flex;flex-wrap:wrap;gap:.5rem;align-items:center">
            <x-filament::input.wrapper style="flex:1 1 16rem">
                <x-filament::input type="text" x-model="goto" x-on:keydown.enter.prevent="jump()" placeholder="Paste a projectzomboidmap.com link or 8130, 11735" />
            </x-filament::input.wrapper>
            <x-filament::button color="gray" size="sm" icon="tabler-crosshair" x-on:click="jump()">Go</x-filament::button>
            <x-filament::input.wrapper style="width:8.5rem">
                <x-filament::input.select x-model.number="floor" x-on:change="setFloor($event.target.value)">
                    @foreach (range(0, 7) as $f)
                        <option value="{{ $f }}">Floor {{ $f }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>

        <div wire:ignore style="position:relative">
            <div x-ref="map" style="height:clamp(16rem,50vh,28rem);border-radius:.5rem;overflow:hidden;background:var(--gray-900);border:1px solid color-mix(in oklab,var(--gray-500) 25%,transparent)"></div>
            <div x-show="hover" x-cloak style="position:absolute;left:.6rem;bottom:.6rem;z-index:500;padding:.2rem .5rem;border-radius:.4rem;background:var(--gray-900);color:var(--gray-100);font:12px/1.4 ui-monospace,monospace;pointer-events:none" x-text="cellText(hover)"></div>
        </div>

        <p x-show="error" x-cloak x-text="error" style="margin:0;font-size:.8rem;color:var(--danger-500)"></p>
        <p style="margin:0;font-size:.8rem;opacity:.7">
            <span x-show="touch">Tap the map to place <span x-text="single() ? 'the point' : 'a pin'"></span>. Drag to move, pinch to zoom.</span>
            <span x-show="! touch">Click the map to place <span x-text="single() ? 'the point' : 'a pin'"></span>, or press <kbd>C</kbd> to use the spot under the cursor. Scroll to zoom.</span>
        </p>

        <template x-if="picks().length">
            <div style="display:flex;flex-wrap:wrap;gap:.4rem">
                <template x-for="(p, idx) in picks()" :key="idx + '-' + p.x + '-' + p.y">
                    <span style="display:inline-flex;align-items:center;gap:.35rem;padding:.15rem .5rem;border-radius:999px;background:color-mix(in oklab,var(--success-500) 15%,transparent);font-size:.8rem">
                        <span x-text="(single() ? '' : '#' + (idx + 1) + ' ') + p.x + ', ' + p.y + (p.z ? ' (floor ' + p.z + ')' : '')"></span>
                        <a x-bind:href="mapUrl(p)" target="_blank" rel="noopener" title="Open on projectzomboidmap.com" aria-label="Open on projectzomboidmap.com" style="padding:.35rem">↗</a>
                        <button type="button" x-on:click="remove(idx)" title="Remove" aria-label="Remove" style="padding:.35rem">✕</button>
                    </span>
                </template>
            </div>
        </template>
    </div>
</x-dynamic-component>
