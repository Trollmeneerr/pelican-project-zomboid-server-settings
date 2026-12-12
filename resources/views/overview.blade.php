<x-filament-panels::page>
    {{-- Styles live inside the page component: a sibling root element breaks Livewire's DOM diffing. --}}
    <style>
        .zcm-stats{display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(13rem,1fr))}
        .zcm-stat-label{font-size:.75rem;text-transform:uppercase;letter-spacing:.05em;opacity:.6;margin:0}
        .zcm-stat-value{font-size:1.35rem;font-weight:700;line-height:1.25;margin:.2rem 0 0;overflow-wrap:anywhere}
        .zcm-stat-sub{font-size:.8rem;opacity:.65;margin:.15rem 0 0}
        .zcm-check{display:flex;gap:.75rem;align-items:flex-start;padding:.7rem 0;border-top:1px solid rgba(128,128,128,.15)}
        .zcm-check:first-child{border-top:0;padding-top:0}
        .zcm-check-icon{width:1.35rem;height:1.35rem;flex:none;margin-top:.1rem}
        .zcm-check-title{font-weight:600;font-size:.9rem;margin:0}
        .zcm-check-detail{font-size:.8rem;opacity:.7;margin:.1rem 0 0}
        .zcm-links{display:grid;gap:.75rem;grid-template-columns:repeat(auto-fill,minmax(14rem,1fr))}
        .zcm-link{display:flex;gap:.75rem;align-items:flex-start;padding:.85rem 1rem;border:1px solid rgba(128,128,128,.2);border-radius:.75rem;transition:border-color .15s,background-color .15s}
        .zcm-link:hover{border-color:var(--primary-500);background:color-mix(in oklab,var(--primary-500) 6%,transparent)}
        .zcm-link-icon{width:1.4rem;height:1.4rem;flex:none;color:var(--primary-500)}
        .zcm-link-title{font-weight:600;font-size:.9rem;margin:0}
        .zcm-link-text{font-size:.8rem;opacity:.65;margin:.15rem 0 0}
        .zcm-chips{display:flex;flex-wrap:wrap;gap:.35rem;margin-top:.5rem}
    </style>

    @if ($nodeError)
        <x-filament::section icon="tabler-plug-connected-x" icon-color="danger" heading="Can't reach the game server">
            <p style="margin:0;font-size:.9rem">{{ $nodeError }}</p>
            <x-slot name="footer">
                <x-filament::button icon="tabler-refresh" color="gray" onclick="window.location.reload()">Try again</x-filament::button>
            </x-slot>
        </x-filament::section>
    @else
        @php($s = $summary)

        @if ($s)
            <div class="zcm-stats" wire:init="loadPower">
                <x-filament::section compact>
                    <p class="zcm-stat-label">Server</p>
                    <p class="zcm-stat-value">{{ $s['name'] !== '' ? $s['name'] : $save }}</p>
                    <p class="zcm-stat-sub">
                        Status:
                        @if ($power === null)
                            checking…
                        @else
                            {{ ucfirst($power) }}
                        @endif
                    </p>
                </x-filament::section>
                <x-filament::section compact>
                    <p class="zcm-stat-label">Players</p>
                    <p class="zcm-stat-value">{{ $s['maxPlayers'] !== '' ? $s['maxPlayers'] . ' max' : 'Default' }}</p>
                    <p class="zcm-stat-sub">{{ $s['pvp'] ? 'PVP on' : 'PVP off' }} · {{ $s['open'] ? 'open join' : 'whitelist' }}{{ $s['password'] ? ' · password' : '' }}{{ $s['public'] ? ' · listed' : '' }}</p>
                </x-filament::section>
                <x-filament::section compact>
                    <p class="zcm-stat-label">Mods</p>
                    <p class="zcm-stat-value">{{ $s['mods'] }} {{ \Illuminate\Support\Str::plural('mod', $s['mods']) }}</p>
                    <p class="zcm-stat-sub">{{ $s['workshop'] }} workshop {{ \Illuminate\Support\Str::plural('item', $s['workshop']) }} · {{ count($s['maps']) }} {{ \Illuminate\Support\Str::plural('map', count($s['maps'])) }}</p>
                </x-filament::section>
                <x-filament::section compact>
                    <p class="zcm-stat-label">Spawns</p>
                    <p class="zcm-stat-value">{{ $s['forcedSpawn'] ? 'Forced point' : $s['regions'] . ' ' . \Illuminate\Support\Str::plural('region', $s['regions']) }}</p>
                    <p class="zcm-stat-sub">{{ $s['forcedSpawn'] ?: implode(', ', $s['regionNames']) }}</p>
                </x-filament::section>
            </div>
        @endif

        @php($checks = $this->checks())
        @if ($checks)
            <x-filament::section icon="tabler-list-check" heading="Status">
                @foreach ($checks as $c)
                    <div class="zcm-check">
                        @if ($c['ok'])
                            <x-filament::icon icon="tabler-circle-check" class="zcm-check-icon" style="color:var(--success-500)" />
                        @elseif (($c['level'] ?? null) === 'info')
                            <x-filament::icon icon="tabler-info-circle" class="zcm-check-icon" style="color:var(--info-500)" />
                        @else
                            <x-filament::icon icon="tabler-alert-triangle" class="zcm-check-icon" style="color:var(--warning-500)" />
                        @endif
                        <div>
                            <p class="zcm-check-title">{{ $c['title'] }}</p>
                            <p class="zcm-check-detail">{{ $c['detail'] }}</p>
                        </div>
                    </div>
                @endforeach
            </x-filament::section>
        @endif

        @if ($s)
            <x-filament::section icon="tabler-layout-grid" heading="Configure">
                <div class="zcm-links">
                    @foreach ($this->links() as $l)
                        <a href="{{ $l['url'] }}" wire:navigate class="zcm-link">
                            <x-filament::icon :icon="$l['icon']" class="zcm-link-icon" />
                            <div>
                                <p class="zcm-link-title">{{ $l['title'] }}</p>
                                <p class="zcm-link-text">{{ $l['text'] }}</p>
                            </div>
                        </a>
                    @endforeach
                </div>
                <x-slot name="footer">
                    <span style="font-size:.8rem;opacity:.65">Files live in <code>{{ $s['dir'] }}/</code> · maps: {{ implode('; ', $s['maps']) }}</span>
                </x-slot>
            </x-filament::section>
        @endif
    @endif
</x-filament-panels::page>
