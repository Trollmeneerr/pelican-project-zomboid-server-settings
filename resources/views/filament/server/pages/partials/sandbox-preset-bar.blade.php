<div class="pz-row-tight" style="position: relative;" x-data="{ creatingPreset: false }">
    <div style="width: 14.5rem;">
        <select wire:model.live="selectedPreset" class="pz-select pz-header-dropdown text-xs" aria-label="SandboxVars Preset">
            <option value="">Choose Preset...</option>
            @if(!empty($customSandboxPresets))
                <optgroup label="Custom Saved Presets">
                    @foreach($customSandboxPresets as $presetName)
                        <option value="custom:{{ $presetName }}">{{ $presetName }}</option>
                    @endforeach
                </optgroup>
            @endif
            <optgroup label="Built-in B42 Presets">
                <option value="default">Default (Vanilla B42)</option>
                <option value="goobers">Goobers (Custom B42)</option>
                <option value="apocalypse">Apocalypse</option>
                <option value="survivor">Survivor (Multi-Hit)</option>
                <option value="builder">Builder (Low Pop)</option>
                <option value="sprinters">Hardcore Sprinters</option>
            </optgroup>
        </select>
    </div>

    <button type="button" wire:click="applySandboxPreset" class="pz-btn pz-btn-sm">
        Apply
    </button>

    @if(str_starts_with($selectedPreset, 'custom:'))
        <button type="button"
                wire:click="deleteSelectedSandboxPreset"
                class="pz-btn pz-btn-danger pz-btn-sm"
                title="Delete selected custom preset">
            Delete
        </button>
    @endif

    <button type="button" @click="creatingPreset = !creatingPreset" class="pz-btn pz-btn-primary pz-btn-sm">
        + Save Preset
    </button>

    <div x-show="creatingPreset"
         x-cloak
         @click.outside="creatingPreset = false"
         class="pz-dropdown-menu"
         style="left: auto; right: 0; min-width: 18rem; padding: 0.85rem;">
        <div class="pz-stack-3">
            <div>
                <div class="text-xs font-semibold text-white">Save Current SandboxVars as Preset</div>
                <p class="text-[11px] text-slate-400 mt-0.5">Reusable across all saves on this server.</p>
            </div>
            <input type="text"
                   wire:model="newSandboxPresetName"
                   wire:keydown.enter.prevent="saveCurrentAsSandboxPreset"
                   @keydown.enter="creatingPreset = false"
                   placeholder="e.g. Hardcore Modded B42"
                   class="pz-input text-xs">
            <div class="pz-row" style="justify-content: flex-end; gap: 0.5rem;">
                <button type="button" @click="creatingPreset = false" class="pz-btn pz-btn-sm">Cancel</button>
                <button type="button"
                        wire:click="saveCurrentAsSandboxPreset"
                        @click="creatingPreset = false"
                        class="pz-btn pz-btn-primary pz-btn-sm">
                    Save Preset
                </button>
            </div>
        </div>
    </div>
</div>
