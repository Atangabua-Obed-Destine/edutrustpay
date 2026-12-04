<nav class="flex-1 space-y-6 px-3 py-5 text-sm">
    @unless ($isOperator)
    @php
        $sectorPanel = \App\Support\Sector::panel();
        $isHealthPanel = $sectorPanel === \App\Support\Sector::HEALTH;
        $words = institution_words();
    @endphp

    {{-- A body over both sectors works in one panel at a time: never mixed. --}}
    @if (\App\Support\Sector::hasPanels())
        <div class="grid grid-cols-2 gap-1 rounded bg-white/10 p-1" role="group" aria-label="{{ __('Panel') }}">
            @foreach ([\App\Support\Sector::SCHOOLS => __('Schools'), \App\Support\Sector::HEALTH => __('Health')] as $panelKey => $panelLabel)
                <form method="POST" action="{{ route('body.panel', $panelKey) }}">
                    @csrf
                    <button class="w-full rounded px-2 py-1.5 text-xs font-semibold {{ $sectorPanel === $panelKey ? 'bg-white text-ink' : 'text-white/75 hover:bg-white/10' }}" @if ($sectorPanel === $panelKey) aria-current="true" @endif>{{ $panelLabel }}</button>
                </form>
            @endforeach
        </div>
    @endif

    <div>
        <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ __('Oversight') }}</p>

        <x-nav-link :href="route('body.dashboard')" :active="request()->routeIs('body.dashboard')">
            {{ __('Overview') }}
        </x-nav-link>

        @can('finding.view')
            <x-nav-link :href="route('body.findings.index')" :active="request()->routeIs('body.findings.*')"
                        :badge="$openFindingCount ?? null">
                {{ __('To look into') }}
            </x-nav-link>
        @endcan

        @can('compliance.view')
            <x-nav-link :href="route('body.compliance.index')" :active="request()->routeIs('body.compliance.*')">
                {{ __('Compliance') }}
            </x-nav-link>
        @endcan
    </div>

    <div>
        <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ $isHealthPanel ? __('Health facilities') : __('Schools') }}</p>

        @can('institution.view')
            <x-nav-link :href="route('body.institutions.index')" :active="request()->routeIs('body.institutions.*') || request()->routeIs('body.manage.institutions.*')">
                {{ __('All :many', ['many' => $words['many']]) }}
            </x-nav-link>
        @endcan

        @can('indicator.view')
            <x-nav-link :href="route('body.indicators.index')" :active="request()->routeIs('body.indicators.*')">
                {{ $isHealthPanel ? __('Statistics (RMA, CHS)') : __('Statistics') }}
            </x-nav-link>
        @endcan

        @if ($isHealthPanel)
            @can('institution.view')
                <x-nav-link :href="route('body.health.diseases')" :active="request()->routeIs('body.health.diseases')">
                    {{ __('Disease alerts') }}
                </x-nav-link>
                <x-nav-link :href="route('body.health.pharmacy')" :active="request()->routeIs('body.health.pharmacy')">
                    {{ __('Pharmacy and stock') }}
                </x-nav-link>
            @endcan
        @endif

        @can('capability.view')
            <x-nav-link :href="route('body.capabilities')" :active="request()->routeIs('body.capabilities')">
                {{ __('What :many send', ['many' => $words['many']]) }}
            </x-nav-link>
        @endcan
    </div>

    {{-- The money is given, not assumed: "See the money" (finance.view). --}}
    @can('finance.view')
        @canany(['consolidation.view', 'daybook.compare'])
            <div>
                <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ __('Finances') }}</p>

                @can('consolidation.view')
                    <x-nav-link :href="route('body.consolidation')" :active="request()->routeIs('body.consolidation')">
                        {{ __('All :many together', ['many' => $words['many']]) }}
                    </x-nav-link>
                @endcan

                @can('daybook.compare')
                    <x-nav-link :href="route('body.daybook.compare')" :active="request()->routeIs('body.daybook.*')">
                        {{ __('Compare :many', ['many' => $words['many']]) }}
                    </x-nav-link>
                @endcan

                @can('consolidation.view')
                    <x-nav-link :href="route('body.budgets.compare')" :active="request()->routeIs('body.budgets.*')">
                        {{ __('Budgets compared') }}
                    </x-nav-link>
                @endcan
            </div>
        @endcanany
    @endcan

    @canany(['user.view', 'role.view', 'audit.view'])
        <div>
            <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ __('Manage') }}</p>

            @can('user.view')
                <x-nav-link :href="route('body.manage.users.index')" :active="request()->routeIs('body.manage.users.*')">
                    {{ __('People') }}
                </x-nav-link>
            @endcan

            @can('role.view')
                <x-nav-link :href="route('body.manage.roles.index')" :active="request()->routeIs('body.manage.roles.*')">
                    {{ __('Roles') }}
                </x-nav-link>
            @endcan

            @can('audit.view')
                <x-nav-link :href="route('body.activity')" :active="request()->routeIs('body.activity')">
                    {{ __('Activity') }}
                </x-nav-link>
            @endcan
        </div>
    @endcanany

    <div>
        <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ __('Help') }}</p>

        <x-nav-link :href="route('body.guide')" :active="request()->routeIs('body.guide')">
            {{ __('How this console works') }}
        </x-nav-link>
    </div>
    @endunless

    @if ($isOperator)
        <div>
            <p class="px-2 pb-2 text-[11px] font-semibold uppercase tracking-wider text-white/45">{{ __('Operator') }}</p>

            <x-nav-link :href="route('admin.dashboard')" :active="request()->routeIs('admin.dashboard')">
                {{ __('Platform overview') }}
            </x-nav-link>
            <x-nav-link :href="route('admin.bodies.index')" :active="request()->routeIs('admin.bodies.*')">
                {{ __('Bodies') }}
            </x-nav-link>
            <x-nav-link :href="route('admin.institutions.index')" :active="request()->routeIs('admin.institutions.*')">
                {{ __('Enrolment') }}
            </x-nav-link>
            <x-nav-link :href="route('admin.users.index')" :active="request()->routeIs('admin.users.*')">
                {{ __('People') }}
            </x-nav-link>
        </div>
    @endif
</nav>
