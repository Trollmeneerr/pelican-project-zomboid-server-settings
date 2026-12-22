<x-filament-panels::page>
    {{-- Styles live inside the page component: a sibling root element breaks Livewire's DOM diffing. --}}
    <style>
        .zcm-check{display:flex;gap:.75rem;align-items:flex-start;padding:.7rem 0;border-top:1px solid color-mix(in oklab,var(--gray-500) 20%,transparent)}
        .zcm-check:first-child{border-top:0;padding-top:0}
        .zcm-check-icon{width:1.35rem;height:1.35rem;flex:none;margin-top:.1rem}
        .zcm-check-title{font-weight:600;font-size:.9rem;margin:0}
        .zcm-check-detail{font-size:.8rem;opacity:.7;margin:.1rem 0 0}
        .zcm-links{display:grid;gap:.75rem;grid-template-columns:repeat(auto-fill,minmax(min(100%,17rem),1fr))}
    </style>

    {{ $this->offlineNotice }}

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
            <div wire:init="loadPower">
                {{ $this->stats }}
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
                        <a href="{{ $l['url'] }}" wire:navigate>
                            <x-filament::section compact :icon="$l['icon']" icon-color="primary" :heading="$l['title']" :description="$l['text']" />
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
