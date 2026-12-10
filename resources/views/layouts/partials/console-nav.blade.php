{{-- The phone's menu. The same menu as the title bar's (App\Support\ConsoleMenu). --}}
<nav class="flex-1 space-y-6 px-3 py-5 text-sm">
    {{-- A body over both sectors works in one panel at a time: never mixed. --}}
    @if (! \App\Support\BodyContext::isSuperAdmin() && \App\Support\Sector::hasPanels())
        @php $sectorPanel = \App\Support\Sector::panel(); @endphp
        <div class="grid grid-cols-2 gap-1 rounded bg-white/10 p-1" role="group" aria-label="{{ __('Panel') }}">
            @foreach ([\App\Support\Sector::SCHOOLS => __('Schools'), \App\Support\Sector::HEALTH => __('Health')] as $panelKey => $panelLabel)
                <form method="POST" action="{{ route('body.panel', $panelKey) }}">
                    @csrf
                    <button class="w-full rounded px-2 py-1.5 text-xs font-semibold {{ $sectorPanel === $panelKey ? 'bg-white text-ink' : 'text-white/75 hover:bg-white/10' }}" @if ($sectorPanel === $panelKey) aria-current="true" @endif>{{ $panelLabel }}</button>
                </form>
            @endforeach
        </div>
    @endif

    @foreach (\App\Support\ConsoleMenu::groups($openFindingCount ?? null) as $group)
        <div>
            <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ $group['label'] }}</p>
            @foreach ($group['items'] as $item)
                <x-nav-link :href="$item['url']" :active="$item['active']" :badge="$item['badge']">
                    <span class="inline-flex items-center gap-2">{!! \App\Support\Icon::svg($item['icon'], 'h-4 w-4 shrink-0 opacity-75') !!}{{ $item['label'] }}</span>
                </x-nav-link>
            @endforeach
        </div>
    @endforeach
</nav>
