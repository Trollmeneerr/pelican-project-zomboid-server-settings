<x-filament-panels::page>
    <script defer src="/zomboid-config/picker.js?v=2.3.0"></script>

    <style>
        /* Solid Deep-Navy Palette + Explicit Scoped Layout & Spacing System */
        .pz-pelican-ui {
            --pz-bg: #050911;
            --pz-surface: #0a101d;
            --pz-surface-header: #0e1729;
            --pz-surface-inset: #060b14;
            --pz-border: #1e293b;
            --pz-border-hover: #334155;
            --pz-primary: #0d8cf1;
            --pz-primary-hover: #38bdf8;
            --pz-primary-soft: #0f2544;
            --pz-primary-ring: rgba(13, 140, 241, 0.38);
            --pz-text: #f1f5f9;
            --pz-muted: #94a3b8;
            color: var(--pz-text);
        }

        /* Explicit Vertical Stacks (Guaranteed Gaps Independent of Tailwind Purge) */
        .pz-stack-6 { display: flex; flex-direction: column; gap: 1.5rem; }
        .pz-stack-5 { display: flex; flex-direction: column; gap: 1.25rem; }
        .pz-stack-4 { display: flex; flex-direction: column; gap: 1rem; }
        .pz-stack-3 { display: flex; flex-direction: column; gap: 0.75rem; }
        .pz-stack-2 { display: flex; flex-direction: column; gap: 0.5rem; }

        /* Explicit Flex Rows */
        .pz-row { display: flex; align-items: center; gap: 0.75rem; }
        .pz-row-wrap { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; }
        .pz-row-tight { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
        .pz-row-between { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem; }

        /* Explicit Responsive Grids (Guaranteed Columns & Gaps) */
        .pz-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1.25rem; }
        .pz-grid-3 { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1.25rem; }
        .pz-grid-3-sm { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.75rem; }
        .pz-grid-4 { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1.25rem; }
        .pz-grid-5 { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 1rem; }
        .pz-span-3 { grid-column: span 3 / span 3; }
        .pz-span-full { grid-column: 1 / -1; }

        @media (max-width: 1280px) {
            .pz-grid-4 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .pz-grid-5 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .pz-span-3 { grid-column: 1 / -1; }
        }
        @media (max-width: 1024px) {
            .pz-grid-3, .pz-grid-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .pz-grid-2 { grid-template-columns: 1fr; }
        }
        @media (max-width: 640px) {
            .pz-grid-3, .pz-grid-4, .pz-grid-5 { grid-template-columns: 1fr; }
        }

        /* Side-by-Side Map + Config Popup Split (Map width & height adjust smoothly with sidebar & popup) */
        .pz-modal-split {
            display: grid;
            grid-template-columns: minmax(0, 1fr) clamp(19rem, 27%, 22.5rem);
            gap: 1.5rem;
            align-items: stretch;
        }
        .pz-map-column {
            display: flex;
            flex-direction: column;
            gap: 0.75rem;
            width: 100%;
            height: 100%;
            min-width: 0;
        }
        .pz-map-stage {
            position: relative;
            width: 100%;
            flex: 1 1 auto;
            min-height: clamp(460px, 62vh, 720px);
            background-color: #050911;
        }
        @media (max-width: 960px) {
            .pz-modal-split {
                grid-template-columns: 1fr;
            }
            .pz-map-stage {
                min-height: 440px;
            }
        }

        .pz-card {
            background-color: var(--pz-surface);
            border: 1px solid var(--pz-border);
            border-radius: 0.75rem;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.45);
            overflow: hidden;
        }

        .pz-card-header {
            padding: 1.125rem 1.5rem;
            border-bottom: 1px solid var(--pz-border);
            background-color: var(--pz-surface-header);
        }

        .pz-card-body {
            padding: 1.5rem;
            background-color: var(--pz-surface);
        }

        .pz-inset-box {
            background-color: var(--pz-surface-inset);
            border: 1px solid var(--pz-border);
            border-radius: 0.625rem;
            padding: 0.875rem 1rem;
        }

        .pz-list-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            background-color: var(--pz-surface-inset);
            border: 1px solid var(--pz-border);
            border-radius: 0.5rem;
            padding: 0.625rem 0.875rem;
        }

        /* Solid Dark Modal Backdrop & 70vw Popup Panel */
        .pz-modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 9999;
            display: flex;
            align-items: center;
            justify-content: center;
            background-color: rgba(2, 4, 10, 0.92);
            padding: 1.25rem;
            overflow-y: auto;
        }

        .pz-modal-panel {
            background-color: #090f1c;
            border: 1px solid #263a5c;
            border-radius: 0.875rem;
            box-shadow: 0 28px 80px rgba(0, 0, 0, 0.95);
            overflow: hidden;
            width: 100%;
            margin: auto;
        }

        .pz-map-modal-panel {
            width: 70vw;
            max-width: 70vw;
        }
        @media (max-width: 1100px) {
            .pz-map-modal-panel {
                width: 94vw;
                max-width: 94vw;
            }
        }

        .pz-create-modal-panel {
            max-width: 28rem;
        }

        .pz-modal-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 1.125rem 1.5rem;
            background-color: #0d1628;
            border-bottom: 1px solid #1e2d4a;
        }

        .pz-modal-body {
            padding: 1.5rem;
            background-color: #090f1c;
        }

        .pz-modal-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding-top: 1.25rem;
            margin-top: 0.25rem;
            border-top: 1px solid #1e293b;
        }

        /* Mode Switcher Segmented Control */
        .pz-mode-pill {
            display: inline-flex;
            align-items: center;
            padding: 0.25rem;
            background-color: var(--pz-surface-inset);
            border: 1px solid var(--pz-border);
            border-radius: 0.625rem;
            gap: 0.25rem;
        }

        .pz-mode-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.425rem 0.9rem;
            border-radius: 0.45rem;
            font-size: 0.8125rem;
            font-weight: 600;
            color: var(--pz-muted);
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .pz-mode-btn:hover { color: #ffffff; }
        .pz-mode-btn-active {
            background-color: var(--pz-primary);
            color: #ffffff;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.45);
        }

        /* Form Controls */
        .pz-field-label {
            display: block;
            font-size: 0.8125rem;
            font-weight: 500;
            line-height: 1.25rem;
            color: #e2e8f0;
            margin-bottom: 0.4rem;
        }

        .pz-field-hint {
            font-size: 0.75rem;
            color: var(--pz-muted);
            margin-top: 0.35rem;
        }

        .pz-input,
        .pz-select,
        .pz-textarea {
            display: block;
            width: 100%;
            background-color: var(--pz-surface-inset);
            border: 1px solid #233046;
            border-radius: 0.5rem;
            color: #f8fafc;
            font-size: 0.875rem;
            line-height: 1.25rem;
            padding: 0.5625rem 0.875rem;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }

        .pz-input,
        .pz-select { height: 2.5rem; }

        .pz-input:hover,
        .pz-select:hover,
        .pz-textarea:hover { border-color: #3b4f70; }

        .pz-input:focus,
        .pz-select:focus,
        .pz-textarea:focus {
            outline: none;
            border-color: var(--pz-primary);
            box-shadow: 0 0 0 3px var(--pz-primary-ring);
        }

        .pz-select {
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;
            padding: 0.5625rem 2.75rem 0.5625rem 1rem;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%2394a3b8'%3E%3Cpath fill-rule='evenodd' d='M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z' clip-rule='evenodd'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 0.9rem center;
            background-size: 1.15rem 1.15rem;
            cursor: pointer;
        }

        .pz-header-dropdown,
        .pz-card-header .pz-select {
            height: auto;
            min-height: 2.55rem;
            padding: 0.55rem 2.85rem 0.55rem 1.1rem;
            background-position: right 0.95rem center;
            line-height: 1.35;
        }

        .pz-select option,
        .pz-select optgroup {
            background-color: #090f1c;
            color: #f8fafc;
        }

        /* Solid Buttons */
        .pz-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
            height: 2.375rem;
            padding: 0 0.95rem;
            border-radius: 0.5rem;
            font-size: 0.84rem;
            font-weight: 600;
            line-height: 1;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.15s ease;
            border: 1px solid #26354d;
            background-color: #111b2e;
            color: #f1f5f9;
        }

        .pz-btn:hover { background-color: #182640; border-color: #3b5278; }
        .pz-btn:active { transform: translateY(0.5px); }
        .pz-btn-sm { height: 2rem; padding: 0 0.75rem; font-size: 0.8125rem; }

        .pz-btn-primary {
            background-color: var(--pz-primary);
            border-color: #2196f3;
            color: #ffffff;
            box-shadow: 0 2px 6px rgba(13, 140, 241, 0.32);
        }
        .pz-btn-primary:hover { background-color: var(--pz-primary-hover); border-color: #7dd3fc; }

        .pz-btn-success {
            background-color: #059669;
            border-color: #10b981;
            color: #ffffff;
            box-shadow: 0 2px 6px rgba(5, 150, 105, 0.3);
        }
        .pz-btn-success:hover { background-color: #10b981; border-color: #34d399; }

        .pz-btn-danger {
            background-color: #2a1019;
            border-color: #6b2136;
            color: #fda4af;
        }
        .pz-btn-danger:hover { background-color: #3f1624; border-color: #9f1239; color: #ffe4e6; }

        /* Tab Navigation Bar */
        .pz-tabs-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            padding: 0.5rem 0.625rem;
            background-color: var(--pz-surface);
            border: 1px solid var(--pz-border);
            border-radius: 0.75rem;
        }

        .pz-tab {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.55rem 0.95rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            font-weight: 500;
            color: var(--pz-muted);
            background: transparent;
            border: 1px solid transparent;
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .pz-tab:hover { color: #f8fafc; background-color: #111b2e; }
        .pz-tab-active {
            color: #ffffff;
            font-weight: 600;
            background-color: var(--pz-primary-soft);
            border-color: #1d4ed8;
        }

        .pz-subtabs-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }

        .pz-subtab {
            display: inline-flex;
            align-items: center;
            gap: 0.375rem;
            padding: 0.4375rem 0.85rem;
            border-radius: 0.5rem;
            font-size: 0.8125rem;
            font-weight: 500;
            color: var(--pz-muted);
            background-color: #0b1322;
            border: 1px solid var(--pz-border);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .pz-subtab:hover { color: #f8fafc; background-color: #132038; border-color: var(--pz-border-hover); }
        .pz-subtab-active {
            color: #ffffff;
            font-weight: 600;
            background-color: var(--pz-primary-soft);
            border-color: var(--pz-primary);
        }

        /* Badges */
        .pz-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            padding: 0.2rem 0.625rem;
            border-radius: 0.375rem;
            font-size: 0.75rem;
            font-weight: 600;
            line-height: 1rem;
            background-color: #0f2544;
            border: 1px solid #1e40af;
            color: #7dd3fc;
        }
        .pz-badge-success { background-color: #082f23; border-color: #065f46; color: #6ee7b7; }
        .pz-badge-warning { background-color: #332107; border-color: #78350f; color: #fcd34d; }
        .pz-badge-neutral { background-color: #131c2e; border-color: #26354d; color: #cbd5e1; }

        /* Toggle Switch Row */
        .pz-toggle-box {
            display: flex;
            width: 100%;
            box-sizing: border-box;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            min-height: 2.5rem;
            padding: 0.5rem 0.875rem;
            background-color: var(--pz-surface-inset);
            border: 1px solid #233046;
            border-radius: 0.5rem;
            cursor: pointer;
            transition: border-color 0.15s ease;
        }
        .pz-toggle-box:hover { border-color: #3b4f70; }

        .pz-switch {
            position: relative;
            display: inline-flex;
            flex-shrink: 0;
            width: 2.35rem;
            height: 1.3rem;
            border-radius: 9999px;
            background-color: #25334d;
            transition: background-color 0.15s ease;
        }
        .pz-switch-on { background-color: var(--pz-primary); }
        .pz-switch-knob {
            position: absolute;
            top: 0.15rem;
            left: 0.15rem;
            width: 1rem;
            height: 1rem;
            border-radius: 9999px;
            background-color: #ffffff;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.5);
            transition: transform 0.15s ease;
        }
        .pz-switch-on .pz-switch-knob { transform: translateX(1.05rem); }

        /* Alerts */
        .pz-alert {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 0.875rem 1.25rem;
            border-radius: 0.75rem;
            font-size: 0.875rem;
        }
        .pz-alert-danger { background-color: #270e17; border: 1px solid #7f1d1d; color: #fecdd3; }
        .pz-alert-warning { background-color: #291c08; border: 1px solid #78350f; color: #fde68a; }

        /* Map Frame */
        .pz-map-viewport {
            border: 1px solid #23334d;
            border-radius: 0.75rem;
            overflow: hidden;
            user-select: none;
        }

        /* Dropdown Menu */
        .pz-dropdown-menu {
            position: absolute;
            left: 0;
            top: calc(100% + 0.4rem);
            z-index: 60;
            min-width: 15.5rem;
            background-color: #090f1c;
            border: 1px solid #263a5c;
            border-radius: 0.625rem;
            padding: 0.5rem;
            box-shadow: 0 16px 40px rgba(0, 0, 0, 0.85);
        }
        .pz-dropdown-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            width: 100%;
            text-align: left;
            padding: 0.625rem 0.95rem;
            border-radius: 0.4rem;
            font-size: 0.8125rem;
            font-weight: 500;
            color: #e2e8f0;
            transition: background-color 0.12s ease, color 0.12s ease;
            cursor: pointer;
        }
        .pz-dropdown-item:hover { background-color: #13223d; color: #ffffff; }
    </style>



    <div class="pz-pelican-ui pz-stack-5">
        {{-- Streamlined Top Command Header --}}
        <div class="pz-card" style="overflow: visible;">
            <div class="pz-card-body pz-row-between" style="padding: 1rem 1.25rem;">
                {{-- Left: Save Selector & Status --}}
                <div class="pz-row-wrap">
                    <div style="width: 14.5rem;">
                        <select wire:model.live="selectedSave" class="pz-select pz-header-dropdown font-semibold" aria-label="Select World Save">
                            @if(empty($availableSaves))
                                <option value="">No world saves</option>
                            @else
                                @foreach($availableSaves as $save)
                                    <option value="{{ $save }}">{{ $save }}.ini</option>
                                @endforeach
                            @endif
                        </select>
                    </div>

                    <div class="pz-row-tight">
                        @if($selectedSave !== '')
                            @if($selectedSave === $eggServerName)
                                <span class="pz-badge pz-badge-success">Active Boot Save</span>
                            @else
                                <span class="pz-badge pz-badge-warning">Preset (Boot: {{ $eggServerName }})</span>
                            @endif
                        @endif

                        @if($serverPowerState === 'running')
                            <span class="pz-badge pz-badge-warning">Running</span>
                        @elseif($serverPowerState === 'offline')
                            <span class="pz-badge pz-badge-neutral">Offline</span>
                        @endif
                    </div>
                </div>

                {{-- Right: Easy/Expert Toggle + Save Actions --}}
                <div class="pz-row-wrap">
                    <div class="pz-mode-pill" role="group" aria-label="Configuration Mode">
                        <button type="button" wire:click="setUiMode('easy')"
                                class="pz-mode-btn {{ $uiMode === 'easy' ? 'pz-mode-btn-active' : '' }}">
                            Easy
                        </button>
                        <button type="button" wire:click="setUiMode('expert')"
                                class="pz-mode-btn {{ $uiMode === 'expert' ? 'pz-mode-btn-active' : '' }}">
                            Expert
                        </button>
                    </div>

                    @if($selectedSave !== '')
                        <button type="button" wire:click="saveConfigs" class="pz-btn pz-btn-primary">
                            Save
                        </button>

                        <button type="button" wire:click="saveAndRestart" class="pz-btn pz-btn-success">
                            Save &amp; Restart
                        </button>
                    @endif
                </div>
            </div>
        </div>

        {{-- Wings Node Unreachable Banner --}}
        @if($nodeUnreachable)
            <div class="pz-alert pz-alert-danger">
                <div class="pz-stack-2">
                    <div class="font-semibold text-rose-200">Wings Daemon Unreachable</div>
                    <p class="text-xs text-rose-200/80">
                        Could not connect to the node hosting this server to read <code>{{ $serverConfigDir }}/</code>.
                        @if($nodeError !== '')
                            <span class="block mt-1 font-mono opacity-80">{{ $nodeError }}</span>
                        @endif
                    </p>
                </div>
                <button type="button" wire:click="refreshFromNode" class="pz-btn pz-btn-sm shrink-0">
                    Retry
                </button>
            </div>
        @elseif($serverPowerState === 'running' && !empty($availableSaves))
            <div class="pz-alert pz-alert-warning">
                <div class="text-xs leading-relaxed">
                    <strong class="font-semibold">Server is running:</strong> Project Zomboid caches configs in memory and overwrites them on shutdown. Use <strong>Save &amp; Restart</strong> so changes persist cleanly.
                </div>
            </div>
        @endif

        {{-- Empty State --}}
        @if(!$nodeUnreachable && empty($availableSaves))
            <div class="pz-card">
                <div class="pz-card-body pz-stack-4 text-center" style="padding: 3rem 1.5rem; align-items: center;">
                    <h3 class="text-base font-semibold text-white">No World Saves Found in <code>{{ $serverConfigDir }}/</code></h3>
                    <p class="text-sm text-slate-400" style="max-width: 30rem;">
                        Choose a preset to generate <code>.ini</code>, <code>_SandboxVars.lua</code>, <code>_spawnregions.lua</code>, and <code>_spawnpoints.lua</code>.
                    </p>
                    <div class="pz-row-wrap" style="justify-content: center;">
                        <button type="button" wire:click="createPresetSaveQuick('default')" class="pz-btn pz-btn-primary">
                            + Default Build 42 ({{ $eggServerName }})
                        </button>
                        <button type="button" wire:click="createPresetSaveQuick('goobers')" class="pz-btn">
                            + Goobers Preset
                        </button>
                    </div>
                </div>
            </div>
        @elseif(!empty($availableSaves))

            {{-- Primary 4-Tab Bar (Visible in Both Easy & Expert Modes) --}}
            <div class="pz-tabs-bar">
                <div class="pz-row-tight">
                    <button type="button" wire:click="$set('activeTab', 'ini')"
                            class="pz-tab {{ $activeTab === 'ini' ? 'pz-tab-active' : '' }}">
                        <span>{{ $selectedSave }}.ini</span>
                    </button>

                    <button type="button" wire:click="$set('activeTab', 'sandbox')"
                            class="pz-tab {{ $activeTab === 'sandbox' ? 'pz-tab-active' : '' }}">
                        <span>SandboxVars.lua</span>
                    </button>

                    <a href="{{ $this->manageModsUrl }}"
                       class="pz-tab"
                       style="text-decoration: none;">
                        <span>Manage Mods</span>
                        <span class="pz-badge pz-badge-neutral">{{ count($modIds) }}</span>
                    </a>

                    <button type="button" wire:click="$set('activeTab', 'spawn')"
                            class="pz-tab {{ $activeTab === 'spawn' ? 'pz-tab-active' : '' }}">
                        <span>Spawns &amp; Locations</span>
                        <span class="pz-badge pz-badge-neutral">{{ count($spawnRegions) }}</span>
                    </button>
                </div>

                @if($uiMode === 'expert')
                    <div class="pz-row-tight">
                        @if(($activeTab === 'ini' && !$rawIniMode) || ($activeTab === 'sandbox' && !$rawSandboxMode))
                            <div style="width: 13rem;">
                                <input type="text" wire:model.live.debounce.200ms="searchQuery"
                                       placeholder="Filter settings..." class="pz-input text-xs" style="height: 2rem;">
                            </div>
                        @endif

                        @if($activeTab === 'ini')
                            <button type="button" wire:click="toggleRawIni" class="pz-btn pz-btn-sm">
                                {{ $rawIniMode ? 'Visual Editor' : 'Raw .ini' }}
                            </button>
                        @elseif($activeTab === 'sandbox')
                            <button type="button" wire:click="toggleRawSandbox" class="pz-btn pz-btn-sm">
                                {{ $rawSandboxMode ? 'Visual Editor' : 'Raw .lua' }}
                            </button>
                        @elseif($activeTab === 'spawn')
                            <button type="button" wire:click="toggleRawSpawn" class="pz-btn pz-btn-sm">
                                {{ $rawSpawnMode ? 'Visual Regions' : 'Raw Regions' }}
                            </button>
                            <button type="button" wire:click="toggleRawSpawnPoints" class="pz-btn pz-btn-sm">
                                {{ $rawSpawnPointsMode ? 'Visual Points' : 'Raw Points' }}
                            </button>
                        @endif
                    </div>
                @endif
            </div>

            {{-- ========================================================= --}}
            {{-- TAB 1: <SaveName>.ini                                     --}}
            {{-- ========================================================= --}}
            @if($activeTab === 'ini')
                @if($uiMode === 'easy')
                    <div class="pz-card">
                        <div class="pz-card-header">
                            <h3 class="text-sm font-semibold text-white">Server Settings (<code>{{ $selectedSave }}.ini</code>)</h3>
                        </div>
                        <div class="pz-card-body pz-grid-4">
                            <div>
                                <label class="pz-field-label">Server Name</label>
                                <input type="text" wire:model="iniData.PublicName" class="pz-input">
                            </div>
                            <div>
                                <label class="pz-field-label">Join Password</label>
                                <input type="text" wire:model="iniData.Password" placeholder="(No password)" class="pz-input">
                            </div>
                            <div>
                                <label class="pz-field-label">Max Players</label>
                                <input type="number" min="1" max="254" wire:model="iniData.MaxPlayers" class="pz-input">
                            </div>
                            <div>
                                <label class="pz-field-label">Autosave Interval (Min)</label>
                                <input type="number" min="0" wire:model="iniData.SaveWorldEveryMinutes" class="pz-input">
                            </div>

                            <div>
                                <label class="pz-field-label">Open Join (No Whitelist)</label>
                                <select wire:model="iniData.Open" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Whitelist Only (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Public Server Browser</label>
                                <select wire:model="iniData.Public" class="pz-select">
                                    <option value="true">Listed (true)</option>
                                    <option value="false">Unlisted (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Pause When Empty</label>
                                <select wire:model="iniData.PauseEmpty" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">PVP Combat</label>
                                <select wire:model="iniData.PVP" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>

                            <div>
                                <label class="pz-field-label">PVP Safety Skull Toggle</label>
                                <select wire:model="iniData.SafetySystem" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Player Safehouses</label>
                                <select wire:model="iniData.PlayerSafehouse" class="pz-select">
                                    <option value="true">Allowed (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Sleep Allowed</label>
                                <select wire:model="iniData.SleepAllowed" class="pz-select">
                                    <option value="true">Allowed (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Sleep Required</label>
                                <select wire:model="iniData.SleepNeeded" class="pz-select">
                                    <option value="true">Required (true)</option>
                                    <option value="false">Not Needed (false)</option>
                                </select>
                            </div>

                            <div>
                                <label class="pz-field-label">Announce Player Deaths</label>
                                <select wire:model="iniData.AnnounceDeath" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">In-Game VOIP</label>
                                <select wire:model="iniData.VoiceEnable" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Map Player Markers</label>
                                <select wire:model="iniData.MapRemotePlayerVisibility" class="pz-select">
                                    <option value="1">1 - Hidden</option>
                                    <option value="2">2 - Friends</option>
                                    <option value="3">3 - Friends &amp; Nearby</option>
                                    <option value="4">4 - Everyone</option>
                                </select>
                            </div>
                            <div>
                                <label class="pz-field-label">Global Chat</label>
                                <select wire:model="iniData.GlobalChat" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>

                            <div>
                                <label class="pz-field-label">UPnP Port Forwarding</label>
                                <select wire:model="iniData.UPnP" class="pz-select">
                                    <option value="true">Enabled (true)</option>
                                    <option value="false">Disabled (false)</option>
                                </select>
                            </div>

                            <div class="pz-span-3">
                                <label class="pz-field-label">Server Welcome Message</label>
                                <input type="text" wire:model="iniData.ServerWelcomeMessage" class="pz-input">
                            </div>
                        </div>
                    </div>
                @else
                    <div class="pz-card">
                        @if($rawIniMode)
                            <div class="pz-card-header">
                                <h3 class="text-sm font-semibold text-white">Raw {{ $selectedSave }}.ini</h3>
                            </div>
                            <div class="pz-card-body">
                                <textarea wire:model="rawIniContent" rows="26" class="pz-textarea font-mono text-xs leading-relaxed"></textarea>
                            </div>
                        @else
                            <div class="pz-card-header">
                                <div class="pz-subtabs-bar">
                                    @foreach([
                                        'general' => 'General & Access',
                                        'gameplay' => 'Gameplay & Safehouses',
                                        'network' => 'Network, RCON & Backups',
                                        'anticheat' => 'Anti-Cheat (B42)',
                                        'all' => 'All INI Keys (' . count($iniData) . ')',
                                    ] as $subKey => $subLabel)
                                        <button type="button" wire:click="$set('activeIniSubTab', '{{ $subKey }}')"
                                                class="pz-subtab {{ $activeIniSubTab === $subKey ? 'pz-subtab-active' : '' }}">
                                            {{ $subLabel }}
                                        </button>
                                    @endforeach
                                </div>
                            </div>

                            @php $q = strtolower(trim($searchQuery)); @endphp

                            <div class="pz-card-body">
                                @if($activeIniSubTab === 'general')
                                    <div class="pz-grid-3">
                                        @foreach([
                                            ['PublicName', 'Server Name (PublicName)', 'text'],
                                            ['Password', 'Server Join Password', 'text'],
                                            ['MaxPlayers', 'Max Players', 'number'],
                                            ['Public', 'Public Server Browser', 'bool'],
                                            ['Open', 'Open Join (No Whitelist Required)', 'bool'],
                                            ['PauseEmpty', 'Pause When Empty', 'bool'],
                                            ['GlobalChat', 'Global Chat', 'bool'],
                                            ['ChatStreams', 'Enabled Chat Streams', 'text'],
                                            ['DisplayUserName', 'Display Username Overhead', 'bool'],
                                            ['ShowFirstAndLastName', 'Show Character First & Last Name', 'bool'],
                                            ['VoiceEnable', 'In-Game VOIP', 'bool'],
                                            ['Voice3D', '3D Positional VOIP', 'bool'],
                                            ['VoiceMinDistance', 'VOIP Min Distance', 'text'],
                                            ['VoiceMaxDistance', 'VOIP Max Distance', 'text'],
                                            ['AllowCoop', 'Allow Splitscreen Co-op', 'bool'],
                                        ] as [$key, $label, $type])
                                            @if($q === '' || str_contains(strtolower($key . ' ' . $label), $q))
                                                <div>
                                                    <label class="pz-field-label">{{ $label }}</label>
                                                    @if($type === 'bool')
                                                        <select wire:model="iniData.{{ $key }}" class="pz-select">
                                                            <option value="true">Enabled (true)</option>
                                                            <option value="false">Disabled (false)</option>
                                                        </select>
                                                    @else
                                                        <input type="{{ $type }}" wire:model="iniData.{{ $key }}" class="pz-input">
                                                    @endif
                                                </div>
                                            @endif
                                        @endforeach

                                        @if($q === '' || str_contains('publicdescription description', $q))
                                            <div class="pz-span-full">
                                                <label class="pz-field-label">Public Description</label>
                                                <input type="text" wire:model="iniData.PublicDescription" class="pz-input">
                                            </div>
                                        @endif

                                        @if($q === '' || str_contains('serverwelcomemessage welcome', $q))
                                            <div class="pz-span-full">
                                                <label class="pz-field-label">Server Welcome Message</label>
                                                <input type="text" wire:model="iniData.ServerWelcomeMessage" class="pz-input">
                                                <p class="pz-field-hint">Use <code>&lt;LINE&gt;</code> for line breaks.</p>
                                            </div>
                                        @endif
                                    </div>
                                @elseif($activeIniSubTab === 'gameplay')
                                    <div class="pz-grid-3">
                                        @foreach([
                                            ['PVP', 'PVP Enabled', 'bool'],
                                            ['SafetySystem', 'PVP Safety System', 'bool'],
                                            ['ShowSafety', 'Show Safety Skull Icon', 'bool'],
                                            ['SafetyToggleTimer', 'Safety Toggle Timer (sec)', 'number'],
                                            ['SafetyCooldownTimer', 'Safety Cooldown Timer (sec)', 'number'],
                                            ['SafetyDisconnectDelay', 'Safety Disconnect Delay (sec)', 'number'],
                                            ['PlayerBumpPlayer', 'Player Collision / Bumping', 'bool'],
                                            ['KnockedDownAllowed', 'Allow Player Knockdown', 'bool'],
                                            ['SneakModeHideFromOtherPlayers', 'Sneak Hides From Players', 'bool'],
                                            ['SleepAllowed', 'Sleep Allowed', 'bool'],
                                            ['SleepNeeded', 'Sleep Needed', 'bool'],
                                            ['FastForwardMultiplier', 'Sleep Fast-Forward Multiplier', 'text'],
                                            ['SpawnPoint', 'Forced Spawn Coords (x,y,z)', 'text'],
                                            ['SpawnItems', 'Starter Spawn Items (comma-sep)', 'text'],
                                            ['NoFire', 'Disable Fire', 'bool'],
                                            ['AnnounceDeath', 'Announce Player Deaths', 'bool'],
                                            ['AnnounceAnimalDeath', 'Announce Animal Deaths (B42)', 'bool'],
                                            ['DropOffWhiteListAfterDeath', 'Remove From Whitelist on Death', 'bool'],
                                            ['PlayerSafehouse', 'Allow Player Safehouses', 'bool'],
                                            ['AdminSafehouse', 'Admin-Only Safehouses', 'bool'],
                                            ['SafehouseAllowTrepass', 'Allow Safehouse Trespass', 'bool'],
                                            ['SafehouseAllowFire', 'Allow Fire in Safehouses', 'bool'],
                                            ['SafehouseAllowLoot', 'Allow Looting in Safehouses', 'bool'],
                                            ['SafehouseAllowRespawn', 'Respawn in Safehouse', 'bool'],
                                            ['SafehouseDaySurvivedToClaim', 'Days Survived to Claim Safehouse', 'number'],
                                            ['SafeHouseRemovalTime', 'Inactive Safehouse Removal (Hours)', 'number'],
                                            ['SafehouseAllowNonResidential', 'Allow Non-Residential Safehouses', 'bool'],
                                            ['DisableSafehouseWhenOwnerConnected', 'Disable Safehouse When Owner Online', 'bool'],
                                            ['AllowDestructionBySledgehammer', 'Allow Sledgehammer Destruction', 'bool'],
                                            ['SledgehammerOnlyInSafehouse', 'Sledgehammer Only in Safehouse', 'bool'],
                                            ['Faction', 'Enable Factions', 'bool'],
                                            ['FactionDaySurvivedToCreate', 'Days Survived to Create Faction', 'number'],
                                            ['SafehousePreventsLootRespawn', 'Safehouse Prevents Loot Respawn', 'bool'],
                                            ['SpeedLimit', 'Vehicle Speed Limit', 'text'],
                                            ['Seed', 'Worldgen Seed', 'text'],
                                        ] as [$key, $label, $type])
                                            @if($q === '' || str_contains(strtolower($key . ' ' . $label), $q))
                                                <div>
                                                    <label class="pz-field-label">{{ $label }}</label>
                                                    @if($type === 'bool')
                                                        <select wire:model="iniData.{{ $key }}" class="pz-select">
                                                            <option value="true">Enabled (true)</option>
                                                            <option value="false">Disabled (false)</option>
                                                        </select>
                                                    @else
                                                        <input type="{{ $type }}" wire:model="iniData.{{ $key }}" class="pz-input">
                                                    @endif
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                @elseif($activeIniSubTab === 'network')
                                    <div class="pz-grid-3">
                                        @foreach([
                                            ['DefaultPort', 'Game Port (UDP)', 'number'],
                                            ['UDPPort', 'Direct Query UDP Port', 'number'],
                                            ['RCONPort', 'RCON Port (TCP)', 'number'],
                                            ['RCONPassword', 'RCON Password', 'text'],
                                            ['PingLimit', 'Ping Kick Limit (ms, 0 = Off)', 'number'],
                                            ['MaxAccountsPerUser', 'Max Accounts Per Steam User', 'number'],
                                            ['LoginQueueEnabled', 'Login Queue Enabled', 'bool'],
                                            ['LoginQueueConnectTimeout', 'Login Queue Timeout (sec)', 'number'],
                                            ['SteamScoreboard', 'Steam Scoreboard Visibility', 'bool'],
                                            ['SteamVAC', 'Steam VAC Enabled', 'bool'],
                                            ['UPnP', 'UPnP Port Forwarding', 'bool'],
                                            ['SaveWorldEveryMinutes', 'Autosave Interval (Minutes)', 'number'],
                                            ['BackupsCount', 'Rolling Backup Count', 'number'],
                                            ['BackupsOnStart', 'Backup on Server Start', 'bool'],
                                            ['BackupsOnVersionChange', 'Backup on Version Change', 'bool'],
                                            ['BackupsPeriod', 'Periodic Backup (Minutes, 0 = Off)', 'number'],
                                            ['ResetID', 'World Reset ID', 'text'],
                                            ['ServerPlayerID', 'Server Player ID', 'text'],
                                            ['DiscordEnable', 'Discord Bridge Enabled', 'bool'],
                                            ['DiscordToken', 'Discord Bot Token', 'text'],
                                            ['DiscordChatChannel', 'Discord Chat Channel', 'text'],
                                            ['DiscordLogChannel', 'Discord Log Channel', 'text'],
                                        ] as [$key, $label, $type])
                                            @if($q === '' || str_contains(strtolower($key . ' ' . $label), $q))
                                                <div>
                                                    <label class="pz-field-label">{{ $label }}</label>
                                                    @if($type === 'bool')
                                                        <select wire:model="iniData.{{ $key }}" class="pz-select">
                                                            <option value="true">Enabled (true)</option>
                                                            <option value="false">Disabled (false)</option>
                                                        </select>
                                                    @else
                                                        <input type="{{ $type }}" wire:model="iniData.{{ $key }}" class="pz-input">
                                                    @endif
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                @elseif($activeIniSubTab === 'anticheat')
                                    <div class="pz-stack-5">
                                        <div class="pz-grid-2">
                                            @foreach([
                                                ['DoLuaChecksum', 'Do Lua Checksum'],
                                                ['DenyLoginOnOverloadedServer', 'Deny Login on Overloaded Server'],
                                            ] as [$key, $label])
                                                <div>
                                                    <label class="pz-field-label">{{ $label }}</label>
                                                    <select wire:model="iniData.{{ $key }}" class="pz-select">
                                                        <option value="true">Enabled (true)</option>
                                                        <option value="false">Disabled (false)</option>
                                                    </select>
                                                </div>
                                            @endforeach
                                        </div>

                                        <div class="pz-stack-4" style="border-top: 1px solid #1e293b; padding-top: 1.25rem;">
                                            <div>
                                                <h4 class="text-sm font-semibold text-white">Build 42 Anti-Cheat Modules</h4>
                                                <p class="text-xs text-slate-400">1 = Kick &amp; Ban, 2 = Kick, 3 = Log Only, 4 = Disabled.</p>
                                            </div>
                                            <div class="pz-grid-5">
                                                @foreach([
                                                    ['AntiCheatSafety', 'Safety System'],
                                                    ['AntiCheatSpeed', 'Movement Speed'],
                                                    ['AntiCheatNoClip', 'No-Clip'],
                                                    ['AntiCheatHit', 'Combat Hit'],
                                                    ['AntiCheatPacketException', 'Packet Exception'],
                                                    ['AntiCheatPermission', 'Permissions'],
                                                    ['AntiCheatXP', 'XP Gain'],
                                                    ['AntiCheatSafeHouse', 'Safehouse'],
                                                    ['AntiCheatPlayer', 'Player State'],
                                                    ['AntiCheatChecksum', 'File Checksum'],
                                                ] as [$acKey, $acLabel])
                                                    <div>
                                                        <label class="pz-field-label text-xs">{{ $acLabel }}</label>
                                                        <select wire:model="iniData.{{ $acKey }}" class="pz-select text-xs">
                                                            <option value="1">1 - Kick &amp; Ban</option>
                                                            <option value="2">2 - Kick</option>
                                                            <option value="3">3 - Log Only</option>
                                                            <option value="4">4 - Disabled</option>
                                                        </select>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                @elseif($activeIniSubTab === 'all')
                                    <div class="pz-grid-3">
                                        @foreach($iniData as $k => $v)
                                            @if($q === '' || str_contains(strtolower((string) $k), $q))
                                                <div>
                                                    <label class="pz-field-label font-mono text-xs text-sky-300">{{ $k }}</label>
                                                    <input type="text" wire:model="iniData.{{ $k }}" class="pz-input font-mono text-xs">
                                                </div>
                                            @endif
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif
            @endif

            {{-- ========================================================= --}}
            {{-- TAB 2: <SaveName>_SandboxVars.lua                         --}}
            {{-- ========================================================= --}}
            @if($activeTab === 'sandbox')
                @if($uiMode === 'easy')
                    <div class="pz-stack-5">
                        <div class="pz-card" style="overflow: visible;">
                            <div class="pz-card-header pz-row-between" style="overflow: visible;">
                                <h3 class="text-sm font-semibold text-white">Gameplay &amp; World Settings</h3>
                                @include('zomboid-config-manager::filament.server.pages.partials.sandbox-preset-bar')
                            </div>

                            <div class="pz-card-body pz-grid-4">
                                <div>
                                    <label class="pz-field-label">Zombie Count</label>
                                    <select wire:model="sandboxData.Zombies" class="pz-select">
                                        <option value="1">1 - Insane</option>
                                        <option value="2">2 - Very High</option>
                                        <option value="3">3 - High</option>
                                        <option value="4">4 - Normal</option>
                                        <option value="5">5 - Low</option>
                                        <option value="6">6 - None</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="pz-field-label">Population Multiplier</label>
                                    <input type="number" step="0.05" wire:model="sandboxData.ZombieConfig.PopulationMultiplier" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Peak Population Multiplier</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.ZombieConfig.PopulationPeakMultiplier" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Zombie Respawn Hours (0 = Off)</label>
                                    <input type="number" step="1" wire:model="sandboxData.ZombieConfig.RespawnHours" class="pz-input">
                                </div>

                                <div>
                                    <label class="pz-field-label">Zombie Speed</label>
                                    <select wire:model="sandboxData.ZombieLore.Speed" class="pz-select">
                                        <option value="1">1 - Sprinters</option>
                                        <option value="2">2 - Fast Shamblers</option>
                                        <option value="3">3 - Shamblers</option>
                                        <option value="4">4 - Random</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="pz-field-label">Knox Virus Transmission</label>
                                    <select wire:model="sandboxData.ZombieLore.Transmission" class="pz-select">
                                        <option value="1">1 - Blood + Saliva</option>
                                        <option value="2">2 - Saliva Only</option>
                                        <option value="3">3 - Everyone's Infected</option>
                                        <option value="4">4 - None</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="pz-field-label">Day Length</label>
                                    <select wire:model="sandboxData.DayLength" class="pz-select">
                                        <option value="1">1 - 15 Minutes</option>
                                        <option value="2">2 - 30 Minutes</option>
                                        <option value="3">3 - 1 Hour</option>
                                        <option value="4">4 - 1 Hour, 30 Minutes</option>
                                        <option value="5">5 - 2 Hours</option>
                                        <option value="6">6 - 3 Hours</option>
                                        <option value="7">7 - 4 Hours</option>
                                        <option value="8">8 - 5 Hours</option>
                                        <option value="15">15 - 12 Hours</option>
                                        <option value="27">27 - Real-time</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="pz-field-label">Helicopter Event</label>
                                    <select wire:model="sandboxData.Helicopter" class="pz-select">
                                        <option value="1">1 - Never</option>
                                        <option value="2">2 - Once</option>
                                        <option value="3">3 - Sometimes</option>
                                        <option value="4">4 - Often</option>
                                    </select>
                                </div>

                                <div>
                                    <label class="pz-field-label">Water Shutoff</label>
                                    <select wire:model="sandboxData.WaterShut" class="pz-select">
                                        <option value="1">1 - Instant</option>
                                        <option value="2">2 - 0-30 Days</option>
                                        <option value="3">3 - 0-2 Months</option>
                                        <option value="4">4 - 0-6 Months</option>
                                        <option value="9">9 - Disabled</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="pz-field-label">Electricity Shutoff</label>
                                    <select wire:model="sandboxData.ElecShut" class="pz-select">
                                        <option value="1">1 - Instant</option>
                                        <option value="2">2 - 0-30 Days</option>
                                        <option value="3">3 - 0-2 Months</option>
                                        <option value="4">4 - 0-6 Months</option>
                                        <option value="9">9 - Disabled</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="pz-field-label">Free Trait Points</label>
                                    <input type="number" step="1" wire:model="sandboxData.CharacterFreePoints" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Minutes Per Book Page</label>
                                    <input type="number" step="0.05" wire:model="sandboxData.MinutesPerPage" class="pz-input">
                                </div>

                                <div>
                                    <label class="pz-field-label">Weapon Multi-Hit</label>
                                    @php $mh = (bool) data_get($sandboxData, 'MultiHitZombies'); @endphp
                                    <button type="button" wire:click="toggleSandboxBool('MultiHitZombies')" class="pz-toggle-box text-left">
                                        <span class="text-xs font-medium text-slate-200">{{ $mh ? 'Enabled' : 'Disabled' }}</span>
                                        <span class="pz-switch {{ $mh ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                    </button>
                                </div>
                                <div>
                                    <label class="pz-field-label">Spawn With Starter Kit</label>
                                    @php $sk = (bool) data_get($sandboxData, 'StarterKit'); @endphp
                                    <button type="button" wire:click="toggleSandboxBool('StarterKit')" class="pz-toggle-box text-left">
                                        <span class="text-xs font-medium text-slate-200">{{ $sk ? 'Enabled' : 'Disabled' }}</span>
                                        <span class="pz-switch {{ $sk ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                    </button>
                                </div>
                                <div>
                                    <label class="pz-field-label">Allow World Map</label>
                                    @php $wm = (bool) data_get($sandboxData, 'Map.AllowWorldMap'); @endphp
                                    <button type="button" wire:click="toggleSandboxBool('Map.AllowWorldMap')" class="pz-toggle-box text-left">
                                        <span class="text-xs font-medium text-slate-200">{{ $wm ? 'Enabled' : 'Disabled' }}</span>
                                        <span class="pz-switch {{ $wm ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                    </button>
                                </div>
                                <div>
                                    <label class="pz-field-label">Allow Mini-Map</label>
                                    @php $mm = (bool) data_get($sandboxData, 'Map.AllowMiniMap'); @endphp
                                    <button type="button" wire:click="toggleSandboxBool('Map.AllowMiniMap')" class="pz-toggle-box text-left">
                                        <span class="text-xs font-medium text-slate-200">{{ $mm ? 'Enabled' : 'Disabled' }}</span>
                                        <span class="pz-switch {{ $mm ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <div class="pz-card">
                            <div class="pz-card-header">
                                <h3 class="text-sm font-semibold text-white">XP &amp; Loot Multipliers</h3>
                            </div>
                            <div class="pz-card-body pz-grid-4">
                                <div>
                                    <label class="pz-field-label">Global XP Multiplier</label>
                                    <input type="number" step="0.5" wire:model="sandboxData.MultiplierConfig.Global" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Fitness XP Multiplier</label>
                                    <input type="number" step="0.5" wire:model="sandboxData.MultiplierConfig.Fitness" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Strength XP Multiplier</label>
                                    <input type="number" step="0.5" wire:model="sandboxData.MultiplierConfig.Strength" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Muscle Strain Factor</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.MuscleStrainFactor" class="pz-input">
                                </div>

                                <div>
                                    <label class="pz-field-label">Fresh Food Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.FoodLootNew" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Canned Food Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.CannedFoodLootNew" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Melee Weapons Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.WeaponLootNew" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Ranged Weapons Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.RangedWeaponLootNew" class="pz-input">
                                </div>

                                <div>
                                    <label class="pz-field-label">Ammunition Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.AmmoLootNew" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Medical Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.MedicalLootNew" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Mechanics Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.MechanicsLootNew" class="pz-input">
                                </div>
                                <div>
                                    <label class="pz-field-label">Skill Books Loot</label>
                                    <input type="number" step="0.1" wire:model="sandboxData.SkillBookLoot" class="pz-input">
                                </div>
                            </div>
                        </div>

                        @php
                            $detectedMods = $this->detectedSandboxMods;
                            $currentModKey = isset($detectedMods[$activeSandboxModTab]) ? $activeSandboxModTab : (array_key_first($detectedMods) ?? '');
                            $currentMod = $currentModKey !== '' ? ($detectedMods[$currentModKey] ?? null) : null;
                        @endphp
                        @if(!empty($detectedMods))
                            <div class="pz-card">
                                <div class="pz-card-header pz-stack-3">
                                    <div class="pz-row-between">
                                        <div>
                                            <h3 class="text-sm font-semibold text-white">Mod Sandbox Settings</h3>
                                            <p class="text-xs text-slate-400">Auto-detected from <code>{{ $selectedSave }}_SandboxVars.lua</code> — one tab per mod.</p>
                                        </div>
                                        <span class="pz-badge">{{ count($detectedMods) }} {{ count($detectedMods) === 1 ? 'mod' : 'mods' }}</span>
                                    </div>
                                    <div class="pz-subtabs-bar">
                                        @foreach($detectedMods as $modKey => $mod)
                                            <button type="button"
                                                    wire:click="$set('activeSandboxModTab', '{{ addslashes($modKey) }}')"
                                                    class="pz-subtab {{ $currentModKey === $modKey ? 'pz-subtab-active' : '' }}">
                                                <span>{{ $mod['label'] }}</span>
                                                <span class="text-[11px] opacity-75">({{ count($mod['fields']) }})</span>
                                            </button>
                                        @endforeach
                                    </div>
                                </div>

                                @if($currentMod)
                                    <div class="pz-card-body pz-grid-4">
                                        @foreach($currentMod['fields'] as $mField)
                                            @php
                                                $fKey = $mField['fullKey'];
                                                $fType = $mField['type'];
                                            @endphp
                                            <div>
                                                <label class="pz-field-label" title="{{ $fKey }}">{{ $mField['label'] }}</label>
                                                @if($fType === 'bool')
                                                    @php $isOn = (bool) data_get($sandboxData, $fKey); @endphp
                                                    <button type="button" wire:click="toggleSandboxBool('{{ addslashes($fKey) }}')" class="pz-toggle-box text-left">
                                                        <span class="text-xs font-medium text-slate-200">{{ $isOn ? 'Enabled' : 'Disabled' }}</span>
                                                        <span class="pz-switch {{ $isOn ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                                    </button>
                                                @elseif($fType === 'int')
                                                    <input type="number" step="1" wire:model="sandboxData.{{ $fKey }}" class="pz-input">
                                                @elseif($fType === 'float')
                                                    <input type="number" step="0.01" wire:model="sandboxData.{{ $fKey }}" class="pz-input">
                                                @else
                                                    <input type="text" wire:model="sandboxData.{{ $fKey }}" class="pz-input text-xs">
                                                @endif
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                @else
                    <div class="pz-card" style="overflow: visible;">
                        @if($rawSandboxMode)
                            <div class="pz-card-header">
                                <h3 class="text-sm font-semibold text-white">Raw {{ $selectedSave }}_SandboxVars.lua</h3>
                            </div>
                            <div class="pz-card-body">
                                <textarea wire:model="rawSandboxContent" rows="28" class="pz-textarea font-mono text-xs leading-relaxed"></textarea>
                            </div>
                        @else
                            <div class="pz-card-header pz-row-between" style="overflow: visible;">
                                <div class="pz-subtabs-bar">
                                    @foreach($this->sandboxSchema as $catKey => $cat)
                                        <button type="button" wire:click="$set('activeSandboxSubTab', '{{ $catKey }}')"
                                                class="pz-subtab {{ $activeSandboxSubTab === $catKey ? 'pz-subtab-active' : '' }}">
                                            {{ $cat['label'] }}
                                        </button>
                                    @endforeach
                                    <button type="button" wire:click="$set('activeSandboxSubTab', 'custom')"
                                            class="pz-subtab {{ $activeSandboxSubTab === 'custom' ? 'pz-subtab-active' : '' }}">
                                        Modded Keys ({{ count($this->customSandboxKeys) }})
                                    </button>
                                </div>

                                @include('zomboid-config-manager::filament.server.pages.partials.sandbox-preset-bar')
                            </div>

                            @php $q = strtolower(trim($searchQuery)); @endphp

                            <div class="pz-card-body">
                                @if($activeSandboxSubTab === 'custom')
                                    @if(empty($this->customSandboxKeys))
                                        <div class="text-sm text-slate-400 py-6 text-center">No extra modded keys found in SandboxVars.lua.</div>
                                    @else
                                        <div class="pz-grid-3">
                                            @foreach($this->customSandboxKeys as $fullKey => $val)
                                                @if($q === '' || str_contains(strtolower($fullKey), $q))
                                                    <div>
                                                        <label class="pz-field-label font-mono text-xs text-sky-300">{{ $fullKey }}</label>
                                                        @if(is_bool($val))
                                                            @php $isOn = (bool) data_get($sandboxData, $fullKey); @endphp
                                                            <button type="button" wire:click="toggleSandboxBool('{{ addslashes($fullKey) }}')" class="pz-toggle-box text-left">
                                                                <span class="text-xs font-medium text-slate-200">{{ $isOn ? 'Enabled' : 'Disabled' }}</span>
                                                                <span class="pz-switch {{ $isOn ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                                            </button>
                                                        @else
                                                            <input type="text" wire:model="sandboxData.{{ $fullKey }}" class="pz-input font-mono text-xs">
                                                        @endif
                                                    </div>
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif
                                @else
                                    @php $currentGroup = $this->sandboxSchema[$activeSandboxSubTab] ?? null; @endphp
                                    @if($currentGroup)
                                        <div class="pz-grid-3">
                                            @foreach($currentGroup['fields'] as $field)
                                                @php $fKey = $field['key']; @endphp
                                                @if($q === '' || str_contains(strtolower($fKey . ' ' . $field['label']), $q))
                                                    <div>
                                                        <label class="pz-field-label">{{ $field['label'] }}</label>
                                                        @if($field['type'] === 'select')
                                                            <select wire:model="sandboxData.{{ $fKey }}" class="pz-select">
                                                                @foreach($field['options'] as $optVal => $optLabel)
                                                                    <option value="{{ $optVal }}">{{ $optLabel }}</option>
                                                                @endforeach
                                                            </select>
                                                        @elseif($field['type'] === 'bool')
                                                            @php $isOn = (bool) data_get($sandboxData, $fKey); @endphp
                                                            <button type="button" wire:click="toggleSandboxBool('{{ addslashes($fKey) }}')" class="pz-toggle-box text-left">
                                                                <span class="text-xs font-medium text-slate-200">{{ $isOn ? 'Enabled' : 'Disabled' }}</span>
                                                                <span class="pz-switch {{ $isOn ? 'pz-switch-on' : '' }}"><span class="pz-switch-knob"></span></span>
                                                            </button>
                                                        @elseif($field['type'] === 'float')
                                                            <input type="number" step="{{ $field['step'] ?? '0.1' }}" wire:model="sandboxData.{{ $fKey }}" class="pz-input">
                                                        @else
                                                            <input type="number" step="1" wire:model="sandboxData.{{ $fKey }}" class="pz-input">
                                                        @endif
                                                    </div>
                                                @endif
                                            @endforeach
                                        </div>
                                    @endif
                                @endif
                            </div>
                        @endif
                    </div>
                @endif
            @endif

            {{-- ========================================================= --}}
            {{-- TAB 4: Spawns & Locations                                 --}}
            {{-- ========================================================= --}}
            @if($activeTab === 'spawn')
                @if($uiMode === 'easy')
                    <div class="pz-stack-5">
                        <div class="pz-card">
                            <div class="pz-card-header pz-row-between">
                                <div>
                                    <h3 class="text-sm font-semibold text-white">Spawn Towns &amp; Locations</h3>
                                    <p class="text-xs text-slate-400">Toggle vanilla &amp; Build 42 spawn towns, or add custom spawn regions &amp; pins from the map.</p>
                                </div>
                                <div class="pz-row-tight">
                                    <button type="button" wire:click="openLocationModal('spawn_region')" class="pz-btn">
                                        + Spawn Region
                                    </button>
                                    <button type="button" wire:click="openLocationModal('custom_coords')" class="pz-btn pz-btn-primary">
                                        + Custom Location
                                    </button>
                                </div>
                            </div>

                            <div class="pz-card-body pz-stack-5">
                                @php
                                    $activeRegionNames = array_map(
                                        fn($r) => (string) ($r['name'] ?? ''),
                                        array_filter($spawnRegions, fn($r) => ($r['enabled'] ?? true) !== false)
                                    );
                                    $quickTowns = [
                                        'Muldraugh, KY',
                                        'West Point, KY',
                                        'Rosewood, KY',
                                        'Riverside, KY',
                                        'Echo Creek, KY',
                                        'Irvington, KY',
                                        'Brandenburg, KY',
                                        'Ekron, KY',
                                    ];
                                    $customRegions = [];
                                    foreach ($spawnRegions as $rIdx => $r) {
                                        if (!in_array($r['name'] ?? '', $quickTowns, true) || ($r['type'] ?? '') === 'serverfile') {
                                            $customRegions[$rIdx] = $r;
                                        }
                                    }
                                @endphp

                                <div class="pz-grid-4">
                                    @foreach($quickTowns as $town)
                                        @php $isEnabled = in_array($town, $activeRegionNames, true); @endphp
                                        <button type="button"
                                                wire:click="toggleSpawnRegionTown('{{ $town }}')"
                                                class="pz-toggle-box text-left">
                                            <span class="text-sm font-medium {{ $isEnabled ? 'text-white' : 'text-slate-400' }}">
                                                {{ $town }}
                                            </span>
                                            <span class="pz-switch {{ $isEnabled ? 'pz-switch-on' : '' }}">
                                                <span class="pz-switch-knob"></span>
                                            </span>
                                        </button>
                                    @endforeach
                                </div>

                                @if(!empty($customRegions))
                                    <div class="pz-stack-2" style="border-top: 1px solid #1e293b; padding-top: 1rem;">
                                        <div class="text-xs font-semibold text-slate-300">Custom Spawn Regions</div>
                                        <div class="pz-grid-4">
                                            @foreach($customRegions as $idx => $region)
                                                @php
                                                    $isEnabled = ($region['enabled'] ?? true) !== false;
                                                @endphp
                                                <div class="pz-toggle-box" style="align-items: center; gap: 0.75rem; cursor: default;">
                                                    <div class="min-w-0" style="flex: 1 1 auto;">
                                                        <div class="text-sm font-medium {{ $isEnabled ? 'text-white' : 'text-slate-400' }} truncate">
                                                            {{ $region['name'] }}
                                                        </div>
                                                        <div class="pz-row-tight" style="gap: 0.35rem; margin-top: 0.3rem;">
                                                            <button type="button"
                                                                    wire:click="editSpawnRegion({{ $idx }})"
                                                                    class="pz-btn pz-btn-sm"
                                                                    style="height: 1.45rem; padding: 0 0.5rem; font-size: 11px;">
                                                                Edit
                                                            </button>
                                                            <button type="button"
                                                                    wire:click="removeSpawnRegion({{ $idx }})"
                                                                    class="pz-btn pz-btn-danger pz-btn-sm"
                                                                    style="height: 1.45rem; padding: 0 0.5rem; font-size: 11px;">
                                                                Delete
                                                            </button>
                                                        </div>
                                                    </div>
                                                    <button type="button"
                                                            wire:click="toggleCustomSpawnRegion({{ $idx }})"
                                                            class="pz-switch {{ $isEnabled ? 'pz-switch-on' : '' }}"
                                                            style="cursor: pointer; border: 0;"
                                                            aria-label="Toggle {{ $region['name'] }}">
                                                        <span class="pz-switch-knob"></span>
                                                    </button>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                @php $visibleSpawnPoints = $this->visibleSpawnPoints; @endphp
                                @if(!empty($visibleSpawnPoints))
                                    <div class="pz-stack-2" style="border-top: 1px solid #1e293b; padding-top: 1rem;">
                                        <div class="text-xs font-semibold text-slate-300">Custom Spawn Locations</div>
                                        @include('zomboid-config-manager::filament.server.pages.partials.custom-spawnpoints-grid', ['visibleSpawnPoints' => $visibleSpawnPoints])
                                    </div>
                                @endif

                                {{-- Forced Global Spawn Row --}}
                                <div class="pz-inset-box pz-row-between">
                                    <div>
                                        <div class="text-xs font-semibold text-slate-200">Forced Global Spawn</div>
                                        <div class="text-xs text-slate-400 mt-0.5">
                                            @if(($iniData['SpawnPoint'] ?? '0,0,0') === '0,0,0' || trim((string) ($iniData['SpawnPoint'] ?? '')) === '')
                                                Off (<code>0,0,0</code>) — players spawn in their selected town.
                                            @else
                                                Active: <code class="text-amber-300 font-mono">{{ $iniData['SpawnPoint'] }}</code>
                                            @endif
                                        </div>
                                    </div>
                                    @if(($iniData['SpawnPoint'] ?? '0,0,0') !== '0,0,0' && trim((string) ($iniData['SpawnPoint'] ?? '')) !== '')
                                        <button type="button" wire:click="clearForcedSpawnPoint" class="pz-btn pz-btn-danger pz-btn-sm">
                                            Clear
                                        </button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @else
                    {{-- EXPERT MODE: Spawn Regions & Coordinates Lists --}}
                    <div class="pz-card">
                        <div class="pz-card-header pz-row-between">
                            <div>
                                <h3 class="text-sm font-semibold text-white">Spawn Regions &amp; Coordinates</h3>
                                <p class="text-xs text-slate-400">
                                    Forced INI Spawn: <code class="text-sky-300">{{ $iniData['SpawnPoint'] ?? '0,0,0' }}</code>
                                </p>
                            </div>
                            <div class="pz-row-tight">
                                <button type="button" wire:click="openLocationModal('spawn_region')" class="pz-btn">
                                    + Spawn Region
                                </button>
                                <button type="button" wire:click="openLocationModal('custom_coords')" class="pz-btn pz-btn-primary">
                                    + Custom Location
                                </button>
                            </div>
                        </div>

                        <div class="pz-card-body pz-grid-2">
                            <div class="pz-stack-3">
                                <div class="pz-row-between">
                                    <span class="text-xs font-semibold uppercase tracking-wider text-slate-300">
                                        Spawn Regions (<code>{{ $selectedSave }}_spawnregions.lua</code>)
                                    </span>
                                </div>

                                @if($rawSpawnMode)
                                    <textarea wire:model="rawSpawnContent" rows="16" class="pz-textarea font-mono text-xs leading-relaxed"></textarea>
                                @else
                                    @php
                                        $vanillaTownNames = [
                                            'Muldraugh, KY',
                                            'West Point, KY',
                                            'Rosewood, KY',
                                            'Riverside, KY',
                                            'Echo Creek, KY',
                                            'Irvington, KY',
                                            'Brandenburg, KY',
                                            'Ekron, KY',
                                        ];
                                    @endphp
                                    <div class="pz-stack-2">
                                        @forelse($spawnRegions as $idx => $region)
                                            @php
                                                $isEnabled = ($region['enabled'] ?? true) !== false;
                                                $isCustomRegion = !in_array($region['name'] ?? '', $vanillaTownNames, true)
                                                    || ($region['type'] ?? '') === 'serverfile';
                                            @endphp
                                            <div class="pz-list-row" style="align-items: center;">
                                                <div class="min-w-0" style="flex: 1 1 auto;">
                                                    <div class="text-sm font-medium {{ $isEnabled ? 'text-white' : 'text-slate-400' }} truncate">
                                                        {{ $region['name'] }}
                                                    </div>
                                                    <div class="text-[11px] font-mono text-slate-400 truncate">
                                                        {{ $region['type'] }}: {{ $region['path'] }}
                                                    </div>
                                                    <div class="pz-row-tight" style="gap: 0.35rem; margin-top: 0.4rem;">
                                                        @if(($region['type'] ?? '') === 'serverfile')
                                                            <button type="button"
                                                                    wire:click="openPinForRegion('{{ addslashes($region['path']) }}')"
                                                                    class="pz-btn pz-btn-sm"
                                                                    style="height: 1.55rem; padding: 0 0.55rem; font-size: 11px;">
                                                                + Pin
                                                            </button>
                                                        @endif
                                                        <button type="button"
                                                                wire:click="editSpawnRegion({{ $idx }})"
                                                                class="pz-btn pz-btn-sm"
                                                                style="height: 1.55rem; padding: 0 0.55rem; font-size: 11px;">
                                                            Edit
                                                        </button>
                                                        <button type="button"
                                                                wire:click="removeSpawnRegion({{ $idx }})"
                                                                class="pz-btn pz-btn-danger pz-btn-sm"
                                                                style="height: 1.55rem; padding: 0 0.55rem; font-size: 11px;">
                                                            Delete
                                                        </button>
                                                    </div>
                                                </div>

                                                @if($isCustomRegion)
                                                    <button type="button"
                                                            wire:click="toggleCustomSpawnRegion({{ $idx }})"
                                                            class="pz-switch {{ $isEnabled ? 'pz-switch-on' : '' }} shrink-0"
                                                            style="cursor: pointer; border: 0;"
                                                            aria-label="Toggle {{ $region['name'] }}">
                                                        <span class="pz-switch-knob"></span>
                                                    </button>
                                                @endif
                                            </div>
                                        @empty
                                            <div class="text-xs text-slate-400 text-center py-6 border border-dashed border-slate-800 rounded-lg">
                                                No spawn regions configured.
                                            </div>
                                        @endforelse
                                    </div>
                                @endif
                            </div>

                            <div class="pz-stack-3">
                                <div class="pz-row-between">
                                    <span class="text-xs font-semibold uppercase tracking-wider text-slate-300">
                                        Spawn Coordinates (<code>serverfile</code>)
                                    </span>
                                </div>

                                @if($rawSpawnPointsMode)
                                    <select wire:model.live="rawSpawnPointsFile" class="pz-select font-mono text-xs" style="height: 2rem;">
                                        @foreach($this->serverSpawnFileOptions as $fileOpt)
                                            <option value="{{ $fileOpt }}">{{ $fileOpt }}</option>
                                        @endforeach
                                    </select>
                                    <textarea wire:model="rawSpawnPointsContent" rows="16" class="pz-textarea font-mono text-xs leading-relaxed"></textarea>
                                @else
                                    <div class="pz-stack-3">
                                        @include('zomboid-config-manager::filament.server.pages.partials.spawnpoints-list')
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endif
            @endif
        @endif

        {{-- ================================================================= --}}
        {{-- SIDE-BY-SIDE CUSTOM LOCATION PICKER & SPAWN REGION MODAL (v2.2.7) --}}
        {{-- ================================================================= --}}
        @if($showLocationModal)
            <div id="pz-location-modal-root"
                 wire:key="pz-location-modal"
                 x-data
                 x-init="if (!window.PZMapPicker || window.PZMapPicker.__version !== '2.3.0') { const s = document.createElement('script'); s.src = '/zomboid-config/picker.js?v=2.3.0'; document.head.appendChild(s); }"
                 x-on:keydown.escape.window="$wire.closeLocationModal()"
                 x-on:pz-provider-change.window="$wire.set('liveMapProvider', $event.detail.provider); $wire.set('customLiveMapBaseUrl', $event.detail.customBase)"
                 wire:click.self="closeLocationModal"
                 class="pz-modal-backdrop">
                <div class="pz-modal-panel pz-map-modal-panel">
                    <div class="pz-modal-header">
                        <h3 class="text-base font-semibold text-white">
                            @if($editingPinFile !== null)
                                Edit Custom Pin
                            @elseif($editingRegionIndex !== null)
                                Edit Spawn Region
                            @else
                                Custom Location &amp; Map
                            @endif
                        </h3>
                        <button type="button" wire:click="closeLocationModal" class="pz-btn pz-btn-sm" style="padding: 0 0.65rem;" aria-label="Close popup">
                            ✕
                        </button>
                    </div>

                    <div class="pz-modal-body pz-stack-5">
                        {{-- Side-by-Side Split: Map on Left, Config Controls Next To It on Right --}}
                        <div class="pz-modal-split">
                            <div style="min-width: 0; height: 100%;">
                                @include('zomboid-config-manager::filament.server.pages.partials.knox-svg-map')
                            </div>

                            <div class="pz-stack-4">
                                <div class="pz-inset-box text-xs text-slate-300 leading-relaxed pz-stack-2">
                                    <div class="pz-row-between" style="gap: 0.5rem;">
                                        <span>Type coords or <strong class="text-sky-300">Lock</strong> from map (<kbd class="px-1 py-0.5 rounded bg-[#0e1729] border border-slate-700 font-mono text-[11px] text-sky-200">C</kbd> / Middle-click).</span>
                                        <span id="pz-pick-status" style="display:none;font-size:12px;color:#22c55e;font-weight:600;"></span>
                                    </div>
                                    <div id="pz-live-cursor" style="font-size:12px;margin-top:4px;color:#38bdf8;"></div>
                                </div>

                                <div>
                                    <label class="pz-field-label">Action</label>
                                    <select wire:model.live="locationActionType" class="pz-select">
                                        <option value="custom_coords">Add Custom Spawn (_spawnpoints.lua)</option>
                                        <option value="forced_spawn">Set Forced Spawn (SpawnPoint=x,y,z)</option>
                                        <option value="spawn_region">Add Spawn Region (_spawnregions.lua)</option>
                                        <option value="mod_map">Enable Modded Map (Map= &amp; Spawns)</option>
                                    </select>
                                </div>

                                <div>
                                    <label class="pz-field-label">Search Presets</label>
                                    <input type="text" wire:model.live.debounce.150ms="locationPresetSearch"
                                           placeholder="Town, landmark, or modded map..." class="pz-input">
                                </div>

                                <div>
                                    <label class="pz-field-label">Location Preset</label>
                                    <select id="pz-loc-preset" wire:model.live="locationPresetChoice" class="pz-select">
                                        <optgroup label="Custom">
                                            <option id="pz-loc-custom-opt" value="custom">
                                                {{ ((int) $locTileX > 0 || (int) $locTileY > 0) ? "Custom Pin ({$locTileX}, {$locTileY})" : 'Custom Pin (Empty)' }}
                                            </option>
                                        </optgroup>
                                        @foreach($this->filteredLocationPresets as $groupLabel => $items)
                                            <optgroup label="{{ $groupLabel }}">
                                                @foreach($items as $item)
                                                    <option value="{{ $item['id'] }}">{{ $item['label'] }}</option>
                                                @endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                </div>

                                @if($locationActionType === 'forced_spawn' || $locationActionType === 'custom_coords')
                                    <div class="pz-grid-3-sm">
                                        <div>
                                            <label class="pz-field-label text-xs">Tile X</label>
                                            <input id="pz-loc-x" type="number" wire:model="locTileX" placeholder="e.g. 8130" class="pz-input font-mono text-xs">
                                        </div>
                                        <div>
                                            <label class="pz-field-label text-xs">Tile Y</label>
                                            <input id="pz-loc-y" type="number" wire:model="locTileY" placeholder="e.g. 11735" class="pz-input font-mono text-xs">
                                        </div>
                                        <div>
                                            <label class="pz-field-label text-xs">Floor Z</label>
                                            <input id="pz-loc-z" type="number" min="0" max="15" wire:model="locTileZ" placeholder="0" class="pz-input font-mono text-xs">
                                        </div>
                                    </div>

                                    @if($locationActionType === 'custom_coords')
                                        <div class="pz-stack-3">
                                            <div>
                                                <label class="pz-field-label text-xs">Display Name</label>
                                                <input id="pz-loc-name" type="text" wire:model="locDisplayName" placeholder="Custom Pin (or Lock on map)" class="pz-input text-xs">
                                            </div>
                                            <div>
                                                <label class="pz-field-label text-xs">Profession</label>
                                                <select wire:model="locProfession" class="pz-select text-xs">
                                                    <option value="unemployed">Unemployed (Default / All)</option>
                                                    <option value="fireofficer">Fire Officer</option>
                                                    <option value="policeofficer">Police Officer</option>
                                                    <option value="parkranger">Park Ranger</option>
                                                    <option value="constructionworker">Construction Worker</option>
                                                    <option value="securityguard">Security Guard</option>
                                                    <option value="carpenter">Carpenter</option>
                                                    <option value="burglar">Burglar</option>
                                                    <option value="chef">Chef</option>
                                                    <option value="repairman">Repairman</option>
                                                    <option value="farmer">Farmer</option>
                                                    <option value="fisherman">Fisherman</option>
                                                    <option value="doctor">Doctor</option>
                                                    <option value="veteran">Veteran</option>
                                                    <option value="nurse">Nurse</option>
                                                    <option value="lumberjack">Lumberjack</option>
                                                    <option value="electrician">Electrician</option>
                                                    <option value="engineer">Engineer</option>
                                                    <option value="metalworker">Metalworker</option>
                                                    <option value="mechanics">Mechanic</option>
                                                    <option value="tailor">Tailor</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="pz-field-label text-xs">Spawn Region File (<code>serverfile</code>)</label>
                                                <select wire:model="locTargetServerFile" class="pz-select font-mono text-xs">
                                                    @foreach($this->serverSpawnFileOptions as $fileOpt)
                                                        <option value="{{ $fileOpt }}">{{ $fileOpt }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>
                                    @endif
                                @elseif($locationActionType === 'spawn_region')
                                    <div class="pz-stack-3">
                                        <div>
                                            <label class="pz-field-label text-xs">Region Source Type</label>
                                            <select wire:model.live="locSourceType" class="pz-select text-xs">
                                                <option value="serverfile">Custom Region (serverfile in Server/)</option>
                                                <option value="file">Map Folder (media/maps/.../spawnpoints.lua)</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="pz-field-label text-xs">Display Name</label>
                                            <input type="text" wire:model="locDisplayName"
                                                   placeholder="{{ $locSourceType === 'serverfile' ? 'e.g. Louisville Safehouse' : 'e.g. Raven Creek' }}"
                                                   class="pz-input text-xs">
                                        </div>

                                        @if($locSourceType === 'serverfile')
                                            <div>
                                                <label class="pz-field-label text-xs">Server Lua Filename</label>
                                                <input type="text" wire:model="locLuaPath"
                                                       placeholder="{{ $selectedSave }}_custom_spawnpoints.lua"
                                                       class="pz-input font-mono text-xs">
                                                <p class="pz-field-hint">Leave blank to auto-generate from Display Name.</p>
                                            </div>

                                             <div class="pz-inset-box pz-stack-2">
                                                 <div class="pz-row-between">
                                                     <span class="text-xs font-semibold text-sky-300">
                                                         {{ $editingStagedPinIndex !== null ? 'Edit Region Spawn Location' : 'Add Spawn Location to Region' }}
                                                     </span>
                                                 </div>
                                                 <div>
                                                     <label class="pz-field-label text-xs">Pin Label (Optional)</label>
                                                     <input id="pz-loc-name" type="text" wire:model="locPinName" placeholder="e.g. Gatehouse or Lock on map" class="pz-input text-xs">
                                                 </div>
                                                 <div class="pz-grid-3-sm">
                                                     <div>
                                                         <label class="pz-field-label text-xs">Tile X</label>
                                                         <input id="pz-loc-x" type="number" wire:model="locTileX" placeholder="e.g. 8130" class="pz-input font-mono text-xs">
                                                     </div>
                                                     <div>
                                                         <label class="pz-field-label text-xs">Tile Y</label>
                                                         <input id="pz-loc-y" type="number" wire:model="locTileY" placeholder="e.g. 11735" class="pz-input font-mono text-xs">
                                                     </div>
                                                     <div>
                                                         <label class="pz-field-label text-xs">Floor Z</label>
                                                         <input id="pz-loc-z" type="number" min="0" max="15" wire:model="locTileZ" placeholder="0" class="pz-input font-mono text-xs">
                                                     </div>
                                                 </div>
                                                 <div class="pz-row">
                                                     <select wire:model="locProfession" class="pz-select text-xs" style="flex: 1 1 auto;">
                                                         <option value="unemployed">Unemployed (Default / All)</option>
                                                         <option value="fireofficer">Fire Officer</option>
                                                         <option value="policeofficer">Police Officer</option>
                                                         <option value="parkranger">Park Ranger</option>
                                                         <option value="constructionworker">Construction Worker</option>
                                                         <option value="securityguard">Security Guard</option>
                                                         <option value="carpenter">Carpenter</option>
                                                         <option value="burglar">Burglar</option>
                                                         <option value="chef">Chef</option>
                                                         <option value="repairman">Repairman</option>
                                                         <option value="farmer">Farmer</option>
                                                         <option value="fisherman">Fisherman</option>
                                                         <option value="doctor">Doctor</option>
                                                         <option value="veteran">Veteran</option>
                                                         <option value="nurse">Nurse</option>
                                                         <option value="lumberjack">Lumberjack</option>
                                                         <option value="electrician">Electrician</option>
                                                         <option value="engineer">Engineer</option>
                                                         <option value="metalworker">Metalworker</option>
                                                         <option value="mechanics">Mechanic</option>
                                                         <option value="tailor">Tailor</option>
                                                     </select>
                                                     <button type="button" wire:click="addPinToStagingRegion" class="pz-btn pz-btn-sm pz-btn-primary shrink-0">
                                                         {{ $editingStagedPinIndex !== null ? 'Save Pin' : '+ Add Location' }}
                                                     </button>
                                                 </div>

                                                 @if(!empty($locRegionPins))
                                                     <div class="pz-stack-2" style="max-height: 9.5rem; overflow-y: auto; padding-top: 0.25rem;">
                                                         @foreach($locRegionPins as $sIdx => $sPin)
                                                             @php
                                                                 $sx = ((int) ($sPin['worldX'] ?? 0)) * 300 + ((int) ($sPin['posX'] ?? 0));
                                                                 $sy = ((int) ($sPin['worldY'] ?? 0)) * 300 + ((int) ($sPin['posY'] ?? 0));
                                                                 $sName = trim((string) ($sPin['name'] ?? ''));
                                                             @endphp
                                                             <div class="pz-list-row" style="padding: 0.45rem 0.6rem;">
                                                                 <div class="min-w-0" style="flex: 1 1 auto;">
                                                                     <div class="text-xs font-medium text-white truncate">
                                                                         {{ $sName !== '' ? $sName : ucfirst((string) ($sPin['profession'] ?? 'unemployed')) }}
                                                                         <span class="font-mono text-sky-300 ml-1">({{ $sx }}, {{ $sy }}, {{ $sPin['posZ'] ?? 0 }})</span>
                                                                     </div>
                                                                     @if($sName !== '')
                                                                         <div class="text-[10px] text-slate-400 capitalize">{{ $sPin['profession'] ?? 'unemployed' }}</div>
                                                                     @endif
                                                                     <div class="pz-row-tight" style="gap: 0.35rem; margin-top: 0.3rem;">
                                                                         <button type="button" wire:click="editStagedRegionPin({{ $sIdx }})" class="pz-btn pz-btn-sm" style="height: 1.45rem; padding: 0 0.5rem; font-size: 11px;">Edit</button>
                                                                         <button type="button" wire:click="removeStagedRegionPin({{ $sIdx }})" class="pz-btn pz-btn-danger pz-btn-sm" style="height: 1.45rem; padding: 0 0.5rem; font-size: 11px;">Delete</button>
                                                                     </div>
                                                                 </div>
                                                             </div>
                                                         @endforeach
                                                     </div>
                                                 @endif
                                             </div>
                                        @else
                                            <div>
                                                <label class="pz-field-label text-xs">Map Folder (<code>Map=</code>)</label>
                                                <input type="text" wire:model="locMapFolder" placeholder="e.g. RavenCreek" class="pz-input font-mono text-xs">
                                            </div>
                                            <div>
                                                <label class="pz-field-label text-xs">Spawnpoints Lua Path</label>
                                                <input type="text" wire:model="locLuaPath" placeholder="media/maps/RavenCreek/spawnpoints.lua" class="pz-input font-mono text-xs">
                                            </div>
                                            <button type="button"
                                                    wire:click="$toggle('locAlsoAddMapFolder')"
                                                    class="pz-toggle-box text-left"
                                                    style="padding: 0.5rem 0.75rem;">
                                                <span class="text-xs text-slate-200">Sync <code>Map=</code> &amp; <code>_spawnregions.lua</code></span>
                                                <span class="pz-switch {{ $locAlsoAddMapFolder ? 'pz-switch-on' : '' }}">
                                                    <span class="pz-switch-knob"></span>
                                                </span>
                                            </button>
                                            <button type="button" wire:click="scanForModdedMaps" class="pz-btn pz-btn-sm" style="width: 100%;">
                                                Auto-Detect Modded Maps ({{ count($detectedModMaps) }})
                                            </button>
                                        @endif
                                    </div>
                                @else
                                    <div class="pz-stack-3">
                                        <div>
                                            <label class="pz-field-label text-xs">Display Name</label>
                                            <input type="text" wire:model="locDisplayName" placeholder="e.g. Raven Creek" class="pz-input text-xs">
                                        </div>
                                        <div>
                                            <label class="pz-field-label text-xs">Map Folder (<code>Map=</code>)</label>
                                            <input type="text" wire:model="locMapFolder" placeholder="e.g. RavenCreek" class="pz-input font-mono text-xs">
                                        </div>
                                        <button type="button"
                                                wire:click="$toggle('locAlsoAddMapFolder')"
                                                class="pz-toggle-box text-left"
                                                style="padding: 0.5rem 0.75rem;">
                                            <span class="text-xs text-slate-200">Sync <code>Map=</code> &amp; <code>_spawnregions.lua</code></span>
                                            <span class="pz-switch {{ $locAlsoAddMapFolder ? 'pz-switch-on' : '' }}">
                                                <span class="pz-switch-knob"></span>
                                            </span>
                                        </button>
                                        <button type="button" wire:click="scanForModdedMaps" class="pz-btn pz-btn-sm" style="width: 100%;">
                                            Auto-Detect Modded Maps ({{ count($detectedModMaps) }})
                                        </button>
                                    </div>
                                @endif

                                {{-- Lock status / notification in the bottom part of the customize section --}}
                                <div id="pz-customize-notification" style="display: none; margin-top: auto; padding-top: 0.25rem;"></div>
                            </div>
                        </div>

                        <div class="pz-modal-footer">
                            <span id="pz-loc-cell" class="text-xs font-mono text-slate-400">
                                @if((int) $locTileX > 0 || (int) $locTileY > 0)
                                    Cell {{ intdiv(max(0, (int) $locTileX), 300) }},{{ intdiv(max(0, (int) $locTileY), 300) }} &middot; Tile ({{ max(0, (int) $locTileX) % 300 }}, {{ max(0, (int) $locTileY) % 300 }})
                                @else
                                    Type coords or Lock from map (<kbd class="px-1 py-0.5 rounded bg-[#0e1729] border border-slate-700 font-mono text-[10px] text-sky-200">C</kbd> / Middle-click)
                                @endif
                            </span>
                            <div class="pz-row-tight">
                                <button type="button" wire:click="closeLocationModal" class="pz-btn">Cancel</button>
                                <button type="button" wire:click="applyLocationModalAction" class="pz-btn pz-btn-primary">
                                    @if($editingPinFile !== null)
                                        Save Pin
                                    @elseif($editingRegionIndex !== null)
                                        Save Region
                                    @else
                                        Add to Config
                                    @endif
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- ================================================================= --}}
        {{-- CREATE / CLONE SAVE POPUP                                         --}}
        {{-- ================================================================= --}}
        @if($showCreateModal)
            <div wire:key="pz-create-modal"
                 x-data
                 x-on:keydown.escape.window="$wire.closeCreateModal()"
                 wire:click.self="closeCreateModal"
                 class="pz-modal-backdrop">
                <div class="pz-modal-panel pz-create-modal-panel">
                    <div class="pz-modal-header">
                        <h3 class="text-base font-semibold text-white">
                            {{ $cloneFromSave !== '' ? "Clone Save: {$cloneFromSave}" : 'Create New World Save' }}
                        </h3>
                        <button type="button" wire:click="closeCreateModal" class="pz-btn pz-btn-sm" style="padding: 0 0.65rem;" aria-label="Close popup">
                            ✕
                        </button>
                    </div>
                    <div class="pz-modal-body pz-stack-4">
                        @if($cloneFromSave === '')
                            <div>
                                <label class="pz-field-label">Preset Template</label>
                                <select wire:model.live="newSavePreset" class="pz-select">
                                    <option value="default">Default (Vanilla Build 42)</option>
                                    <option value="goobers">Goobers (Custom B42 Preset)</option>
                                    @if($selectedSave !== '')
                                        <option value="current">Current Active Edits</option>
                                    @endif
                                </select>
                            </div>
                        @endif
                        <div>
                            <label class="pz-field-label">World Save Name</label>
                            <input type="text" wire:model="newSaveName" wire:keydown.enter.prevent="createSaveAction"
                                   placeholder="e.g. {{ $eggServerName }}" class="pz-input">
                        </div>
                        <div class="pz-row" style="justify-content: flex-end; padding-top: 0.5rem;">
                            <button type="button" wire:click="closeCreateModal" class="pz-btn">Cancel</button>
                            <button type="button" wire:click="createSaveAction" class="pz-btn pz-btn-primary">Create Save</button>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
