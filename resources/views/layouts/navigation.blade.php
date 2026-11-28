<nav x-data="{ open: false }" class="bg-white border-b border-gray-100">
    <!-- Primary Navigation Menu -->
    <div class="max-w-[1536px] mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex justify-between h-16">
            <div class="flex">
                <!-- Logo -->
                <div class="shrink-0 flex items-center">
                    <a href="{{ route('dashboard') }}">
                        <x-application-logo class="block h-9 w-auto fill-current text-gray-800" />
                    </a>
                </div>

                <!-- Navigation Links -->
                <div class="hidden space-x-8 sm:-my-px sm:ms-10 sm:flex">
                    <x-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                        {{ __('Dashboard') }}
                    </x-nav-link>
                    <x-nav-link :href="route('management-groups.index')" :active="request()->routeIs('management-groups.*')">
                        {{ __('Verwaltungsgruppen') }}
                    </x-nav-link>
                    <x-nav-link :href="route('leases.index')" :active="request()->routeIs('leases.*')">
                        {{ __('Mietverträge') }}
                    </x-nav-link>
                    <x-nav-link :href="route('tenants.index')" :active="request()->routeIs('tenants.*')">
                        {{ __('Mieter') }}
                    </x-nav-link>
                    <x-nav-link :href="route('invoices.index')" :active="request()->routeIs('invoices.*')">
                        {{ __('Rechnungen') }}
                    </x-nav-link>
                    <x-nav-link :href="route('invoice-series.index')" :active="request()->routeIs('invoice-series.*')">
                        {{ __('Serien') }}
                    </x-nav-link>
                    <x-nav-link :href="route('open-payments.index')" :active="request()->routeIs('open-payments.*')">
                        {{ __('Offene Zahlungen') }}
                    </x-nav-link>
                    <x-nav-link :href="route('unassigned-bookings.index')" :active="request()->routeIs('unassigned-bookings.*')">
                        {{ __('Nicht zugeordnet') }}
                    </x-nav-link>
                    <x-nav-link :href="route('missing-documents.index')" :active="request()->routeIs('missing-documents.*')">
                        {{ __('Fehlende Dokumente') }}
                    </x-nav-link>
                </div>
            </div>

            <!-- Settings Dropdown -->
            <div class="hidden sm:flex sm:items-center sm:gap-3 sm:ms-6">
                <x-language-switcher />

                <x-dropdown align="right" width="48">
                    <x-slot name="trigger">
                        <button class="inline-flex items-center px-3 py-2 border border-transparent text-sm leading-4 font-medium rounded-md text-gray-500 bg-white hover:text-gray-700 focus:outline-none transition ease-in-out duration-150">
                            <div>{{ Auth::user()->name }}</div>

                            <div class="ms-1">
                                <svg class="fill-current h-4 w-4" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                </svg>
                            </div>
                        </button>
                    </x-slot>

                    <x-slot name="content">
                        <x-dropdown-link :href="route('profile.edit')">
                            {{ __('Profile') }}
                        </x-dropdown-link>

                        <x-dropdown-link :href="route('invoice-issuers.index')">
                            {{ __('Rechnungssteller') }}
                        </x-dropdown-link>
                        <x-dropdown-link :href="route('cost-categories.index')">
                            {{ __('Kostenkategorien') }}
                        </x-dropdown-link>
                        <x-dropdown-link :href="route('billing-templates.index')">
                            {{ __('Abrechnungs-Templates') }}
                        </x-dropdown-link>
                        <x-dropdown-link :href="route('themes.index')">
                            {{ __('Themes') }}
                        </x-dropdown-link>
                        <x-dropdown-link :href="route('groups.index')">
                            {{ __('Gruppen') }}
                        </x-dropdown-link>
                        @can('viewAny', App\Models\User::class)
                            <x-dropdown-link :href="route('users.index')">
                                {{ __('Benutzer') }}
                            </x-dropdown-link>
                        @endcan
                        <x-dropdown-link :href="route('help')" target="_blank">
                            {{ __('Hilfe') }}
                        </x-dropdown-link>

                        <!-- Authentication -->
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf

                            <x-dropdown-link :href="route('logout')"
                                    onclick="event.preventDefault();
                                                this.closest('form').submit();">
                                {{ __('Log Out') }}
                            </x-dropdown-link>
                        </form>
                    </x-slot>
                </x-dropdown>
            </div>

            <!-- Hamburger -->
            <div class="-me-2 flex items-center sm:hidden">
                <button @click="open = ! open" class="inline-flex items-center justify-center p-2 rounded-md text-gray-400 hover:text-gray-500 hover:bg-gray-100 focus:outline-none focus:bg-gray-100 focus:text-gray-500 transition duration-150 ease-in-out">
                    <svg class="h-6 w-6" stroke="currentColor" fill="none" viewBox="0 0 24 24">
                        <path :class="{'hidden': open, 'inline-flex': ! open }" class="inline-flex" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                        <path :class="{'hidden': ! open, 'inline-flex': open }" class="hidden" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
        </div>
    </div>

    <!-- Responsive Navigation Menu -->
    <div :class="{'block': open, 'hidden': ! open}" class="hidden sm:hidden">
        <div class="pt-2 pb-3 space-y-1">
            <x-responsive-nav-link :href="route('dashboard')" :active="request()->routeIs('dashboard')">
                {{ __('Dashboard') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('management-groups.index')" :active="request()->routeIs('management-groups.*')">
                {{ __('Verwaltungsgruppen') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('leases.index')" :active="request()->routeIs('leases.*')">
                {{ __('Mietverträge') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('tenants.index')" :active="request()->routeIs('tenants.*')">
                {{ __('Mieter') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('invoices.index')" :active="request()->routeIs('invoices.*')">
                {{ __('Rechnungen') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('invoice-series.index')" :active="request()->routeIs('invoice-series.*')">
                {{ __('Serien') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('open-payments.index')" :active="request()->routeIs('open-payments.*')">
                {{ __('Offene Zahlungen') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('unassigned-bookings.index')" :active="request()->routeIs('unassigned-bookings.*')">
                {{ __('Nicht zugeordnet') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('missing-documents.index')" :active="request()->routeIs('missing-documents.*')">
                {{ __('Fehlende Dokumente') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('invoice-issuers.index')" :active="request()->routeIs('invoice-issuers.*')">
                {{ __('Rechnungssteller') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('cost-categories.index')" :active="request()->routeIs('cost-categories.*')">
                {{ __('Kostenkategorien') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('billing-templates.index')" :active="request()->routeIs('billing-templates.*')">
                {{ __('Abrechnungs-Templates') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('themes.index')" :active="request()->routeIs('themes.*')">
                {{ __('Themes') }}
            </x-responsive-nav-link>
            <x-responsive-nav-link :href="route('groups.index')" :active="request()->routeIs('groups.*')">
                {{ __('Gruppen') }}
            </x-responsive-nav-link>
            @can('viewAny', App\Models\User::class)
                <x-responsive-nav-link :href="route('users.index')" :active="request()->routeIs('users.*')">
                    {{ __('Benutzer') }}
                </x-responsive-nav-link>
            @endcan
            <x-responsive-nav-link :href="route('help')" target="_blank">
                {{ __('Hilfe') }}
            </x-responsive-nav-link>
        </div>

        <!-- Responsive Settings Options -->
        <div class="pt-4 pb-1 border-t border-gray-200">
            <div class="px-4">
                <div class="font-medium text-base text-gray-800">{{ Auth::user()->name }}</div>
                <div class="font-medium text-sm text-gray-500">{{ Auth::user()->email }}</div>
            </div>

            <div class="mt-3 px-4">
                <x-language-switcher full-width />
            </div>

            <div class="mt-3 space-y-1">
                <x-responsive-nav-link :href="route('profile.edit')">
                    {{ __('Profile') }}
                </x-responsive-nav-link>

                <!-- Authentication -->
                <form method="POST" action="{{ route('logout') }}">
                    @csrf

                    <x-responsive-nav-link :href="route('logout')"
                            onclick="event.preventDefault();
                                        this.closest('form').submit();">
                        {{ __('Log Out') }}
                    </x-responsive-nav-link>
                </form>
            </div>
        </div>
    </div>
</nav>
