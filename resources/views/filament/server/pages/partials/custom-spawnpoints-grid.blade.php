<div class="pz-grid-4">
    @foreach($visibleSpawnPoints as $sp)
        @php
            $spEnabled = ($sp['enabled'] ?? true) !== false;
            $spFile = (string) $sp['file'];
            $spIdx = (int) $sp['index'];
        @endphp
        <div class="pz-toggle-box" style="align-items: center; gap: 0.75rem; cursor: default;">
            <div class="min-w-0" style="flex: 1 1 auto;">
                <div class="text-sm font-medium {{ $spEnabled ? 'text-white' : 'text-slate-400' }} truncate"
                     title="{{ $sp['label'] }} ({{ $sp['tileX'] }}, {{ $sp['tileY'] }}, {{ $sp['tileZ'] }})">
                    {{ $sp['label'] }}
                </div>
                <div class="pz-row-tight" style="gap: 0.35rem; margin-top: 0.3rem;">
                    <button type="button"
                            wire:click="editSpawnPoint('{{ addslashes($spFile) }}', {{ $spIdx }})"
                            class="pz-btn pz-btn-sm"
                            style="height: 1.45rem; padding: 0 0.5rem; font-size: 11px;">
                        Edit
                    </button>
                    <button type="button"
                            wire:click="removeSpawnPointFromFile('{{ addslashes($spFile) }}', {{ $spIdx }})"
                            class="pz-btn pz-btn-danger pz-btn-sm"
                            style="height: 1.45rem; padding: 0 0.5rem; font-size: 11px;">
                        Delete
                    </button>
                </div>
            </div>
            <button type="button"
                    wire:click="toggleCustomSpawnPoint('{{ addslashes($spFile) }}', {{ $spIdx }})"
                    class="pz-switch {{ $spEnabled ? 'pz-switch-on' : '' }}"
                    style="cursor: pointer; border: 0;"
                    aria-label="Toggle {{ $sp['label'] }}">
                <span class="pz-switch-knob"></span>
            </button>
        </div>
    @endforeach
</div>
