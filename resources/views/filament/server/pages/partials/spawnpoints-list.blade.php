@forelse($this->visibleSpawnFiles as $serverFile => $entry)
    @php
        $pins = $entry['pins'] ?? [];
        $regionLabel = $entry['label'] ?? '';
        $regionDisabled = !empty($entry['disabled']);
    @endphp
    <div class="pz-stack-2">
        <div class="pz-row-between">
            <div class="pz-row-tight min-w-0" style="flex-wrap: wrap;">
                <span class="text-xs font-mono text-sky-300 truncate">{{ $serverFile }}</span>
                @if($regionLabel !== '')
                    <span class="text-[11px] text-slate-400 truncate">&middot; {{ $regionLabel }}</span>
                @endif
                @if($regionDisabled)
                    <span class="pz-badge pz-badge-neutral" style="font-size: 10px; padding: 0.1rem 0.4rem;">Disabled in Regions</span>
                @endif
            </div>
            <button type="button" wire:click="openPinForRegion('{{ addslashes($serverFile) }}')" class="pz-btn pz-btn-sm shrink-0">
                + Pin
            </button>
        </div>
        @forelse($pins as $idx => $pt)
            @php
                $tileX = ((int) ($pt['worldX'] ?? 0)) * 300 + ((int) ($pt['posX'] ?? 0));
                $tileY = ((int) ($pt['worldY'] ?? 0)) * 300 + ((int) ($pt['posY'] ?? 0));
                $pinName = trim((string) ($pt['name'] ?? ''));
                $pinEnabled = ($pt['enabled'] ?? true) !== false;
            @endphp
            <div class="pz-list-row" style="align-items: center;">
                <div class="min-w-0" style="flex: 1 1 auto;">
                    <div class="text-sm font-medium {{ $pinEnabled ? 'text-white' : 'text-slate-400' }}">
                        @if($pinName !== '')
                            <span>{{ $pinName }}</span>
                            <span class="pz-badge pz-badge-neutral capitalize ml-1.5">{{ $pt['profession'] }}</span>
                        @else
                            <span class="capitalize">{{ $pt['profession'] }}</span>
                        @endif
                        <span class="text-xs font-mono text-sky-300 ml-2">({{ $tileX }}, {{ $tileY }}, {{ $pt['posZ'] ?? 0 }})</span>
                    </div>
                    <div class="text-[11px] font-mono text-slate-400">
                        Cell {{ $pt['worldX'] }},{{ $pt['worldY'] }} &middot; Tile {{ $pt['posX'] }},{{ $pt['posY'] }}
                    </div>
                    <div class="pz-row-tight" style="gap: 0.35rem; margin-top: 0.4rem;">
                        <button type="button"
                                wire:click="editSpawnPoint('{{ addslashes($serverFile) }}', {{ $idx }})"
                                class="pz-btn pz-btn-sm"
                                style="height: 1.55rem; padding: 0 0.55rem; font-size: 11px;">
                            Edit
                        </button>
                        <button type="button"
                                wire:click="removeSpawnPointFromFile('{{ addslashes($serverFile) }}', {{ $idx }})"
                                class="pz-btn pz-btn-danger pz-btn-sm"
                                style="height: 1.55rem; padding: 0 0.55rem; font-size: 11px;">
                            Delete
                        </button>
                    </div>
                </div>
                <button type="button"
                        wire:click="toggleCustomSpawnPoint('{{ addslashes($serverFile) }}', {{ $idx }})"
                        class="pz-switch {{ $pinEnabled ? 'pz-switch-on' : '' }} shrink-0"
                        style="cursor: pointer; border: 0;"
                        aria-label="Toggle {{ $pinName !== '' ? $pinName : $pt['profession'] }}">
                    <span class="pz-switch-knob"></span>
                </button>
            </div>
        @empty
            <div class="text-[11px] text-slate-400 px-3 py-2 border border-dashed border-slate-800 rounded-lg">
                No locations in <code>{{ $serverFile }}</code> yet.
            </div>
        @endforelse
    </div>
@empty
    <div class="text-xs text-slate-400 text-center py-6 border border-dashed border-slate-800 rounded-lg">
        No custom coordinate spawns configured.
    </div>
@endforelse
