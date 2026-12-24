{{-- resources/views/partials/_right-account-drawer.blade.php --}}

{{-- RIGHT ACCOUNT DRAWER (desktop+mobile) --}}
<div class="fixed inset-x-0 top-0 z-[90] h-[100dvh] pointer-events-none">
    {{-- overlay --}}
    <div x-show="accountOpen" x-transition.opacity.duration.250ms @click="accountOpen=false"
        class="absolute inset-0 bg-black/40 pointer-events-auto"></div>

    {{-- panel --}}
    <section x-show="accountOpen" x-transition:enter="transform ease-in-out duration-300"
        x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
        x-transition:leave="transform ease-in-out duration-300" x-transition:leave-start="translate-x-0"
        x-transition:leave-end="translate-x-full"
        class="absolute right-0 top-0 flex h-full w-full max-w-md flex-col overflow-hidden bg-[#0B1220] text-gray-200 shadow-2xl ring-1 ring-white/10 pointer-events-auto"
        style="will-change: transform;" @keydown.escape.window="accountOpen=false" @click.away="accountOpen=false"
        aria-modal="true" role="dialog" aria-labelledby="user-drawer-title">

        <div class="flex shrink-0 items-center justify-between border-b border-white/10 px-5 py-4">
            <div class="flex items-center gap-3">
                @php
                    $discordAvatar = auth()->user()?->socialAccounts()?->where('provider','discord')->value('avatar');
                    $avatarUrl = $discordAvatar ?: 'https://www.gravatar.com/avatar/?d=mp&s=64';
                @endphp
                <img src="{{ $avatarUrl }}" class="h-10 w-10 rounded-full ring-2 ring-white/10 object-cover" alt="">
                <div>
                    <h2 id="user-drawer-title" class="text-sm font-semibold">Account</h2>
                    <a href="{{ route('profile.show') }}"
                        class="text-xs text-indigo-300 hover:text-indigo-200">View profile</a>
                </div>
            </div>
            <button @click="accountOpen=false" class="p-2 rounded-lg hover:bg-white/5 focus:outline-none">
                <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                    stroke-width="1.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <div class="min-h-0 flex-1 touch-pan-y overflow-y-auto overscroll-contain px-3 pt-4 pb-[calc(3rem+env(safe-area-inset-bottom))]">
            @php
                $item = fn($href, $label, $icon, $active=false) => '
                <a href="'.$href.'"
                    class="group flex items-center gap-3 px-3 py-2 rounded-xl '.($active?'bg-white/10':'hover:bg-white/5').'">
                    '.$icon.'
                    <span class="text-sm">'.e($label).'</span>
                </a>';
                $ico = fn($d) => '<svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="1.5">
                    <path stroke-linecap="round" stroke-linejoin="round" d="'.$d.'" />
                </svg>';
            @endphp

            {{-- INTEGRATIONS --}}
            <div class="mb-6">
                <h3 class="px-3 mb-2 text-[10px] font-semibold tracking-wider text-gray-400 uppercase">Integrations</h3>
                <div class="space-y-1">
                    @include('nav.partials._fantrax')

                    @php
                        $hasYahoo = auth()->user()?->yahooFantasyConnection?->status === 'connected';
                    @endphp
                    @if($hasYahoo)
                    <div class="flex items-center justify-between px-3 py-2 rounded-xl">
                        <div class="flex items-center gap-3">
                            <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="1.5">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M12 3.75c4.56 0 8.25 3.69 8.25 8.25s-3.69 8.25-8.25 8.25S3.75 16.56 3.75 12 7.44 3.75 12 3.75Zm-3 6.75 3 3 3-3" />
                            </svg>
                            <span class="text-sm">Yahoo</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span
                                class="text-[11px] px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-200 ring-1 ring-emerald-400/20">Connected</span>
                        </div>
                    </div>
                    @else
                    <a
                        href="{{ route('integrations.yahoo.redirect', ['return_to' => request()->getRequestUri(), 'drawer' => 'account']) }}"
                        x-bind:href="`{{ route('integrations.yahoo.redirect') }}?return_to=${encodeURIComponent(window.location.pathname + window.location.search)}&drawer=account`"
                        class="group flex items-center justify-between px-3 py-2 rounded-xl hover:bg-white/5">
                        <div class="flex items-center gap-3">
                            <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="1.5">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M12 3.75c4.56 0 8.25 3.69 8.25 8.25s-3.69 8.25-8.25 8.25S3.75 16.56 3.75 12 7.44 3.75 12 3.75Zm-3 6.75 3 3 3-3" />
                            </svg>
                            <span class="text-sm">Yahoo</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span
                                class="text-[11px] px-2 py-0.5 rounded-full bg-indigo-500/15 text-indigo-200 ring-1 ring-indigo-400/20">Connect</span>
                            <svg class="h-4 w-4 text-gray-400 group-hover:text-gray-300" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="1.5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>
                        </div>
                    </a>
                    @endif

                    <a href="{{ route('discord.join') }}" target="_blank" rel="noopener"
                        class="group flex items-center justify-between px-3 py-2 rounded-xl hover:bg-white/5">
                        <div class="flex items-center gap-3">
                            <img src="{{ asset('images/logo.png') }}" alt="DynastyIQ"
                                class="h-5 w-5 object-contain">
                            <span class="text-sm">Our Discord</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <template x-if="hasDiscord">
                                <span
                                    class="text-[11px] px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-200 ring-1 ring-emerald-400/20">Connected</span>
                            </template>
                            <template x-if="!hasDiscord">
                                <span
                                    class="text-[11px] px-2 py-0.5 rounded-full bg-indigo-500/15 text-indigo-200 ring-1 ring-indigo-400/20">Join</span>
                            </template>
                            <svg class="h-4 w-4 text-gray-400 group-hover:text-gray-300" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="1.5">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                            </svg>
                        </div>
                    </a>
                </div>
            </div>





            {{-- SETTINGS --}}
            <div class="mb-6" x-data="{ notifOpen:false, dmEnabled:true, pcEnabled:false, pcChannel:'' }">
                <h3 class="px-3 mb-2 text-[10px] font-semibold tracking-wider text-gray-400 uppercase">User Settings
                </h3>

                <div class="space-y-1">
                    {!! $item('#','Theme', $ico('M12 3v18M3 12h18')) !!}

                    @include('nav.partials._right-account-drawer-notifications')


                    {!! $item('#','Timezone', $ico('M12 6v6l3 3M21 12a9 9 0 11-18 0 9 9 0 0118 0')) !!}
                </div>
            </div>

            {{-- CONFIG --}}
            <div class="mb-6">
                <h3 class="px-3 mb-2 text-[10px] font-semibold tracking-wider text-gray-400 uppercase">Configuration
                </h3>
                <div class="space-y-1">
                    {!! $item('#','Default Perspective', $ico('M4.5 6.75h15m-15 4.5h15m-15 4.5h15')) !!}
                    {!! $item('#','Table Density', $ico('M3.75 6.75h16.5M3.75 12h16.5M3.75 17.25h16.5')) !!}
                    {!! $item('#','Data Refresh', $ico('M4.5 4.5v6h6M19.5 19.5v-6h-6')) !!}
                </div>
            </div>


            @include('nav.partials._right-account-drawer-org-options')




            {{-- ACCOUNT / SIGN OUT --}}
            <div class="mb-2">
                <h3 class="px-3 mb-2 text-[10px] font-semibold tracking-wider text-gray-400 uppercase">Account</h3>
                <div class="space-y-1">
                    <a href="{{ route('profile.show') }}"
                        class="group flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-white/5">
                        <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="1.5">
                            <path stroke-linecap="round" stroke-linejoin="round"
                                d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.5 20.25a8.25 8.25 0 0115 0" />
                        </svg>
                        <span class="text-sm">Profile</span>
                    </a>

                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit"
                            class="w-full group flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-red-500/10 text-red-300">
                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                stroke-width="1.5">
                                <path stroke-linecap="round" stroke-linejoin="round"
                                    d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6A2.25 2.25 0 005.25 5.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3-3l3-3m-3 3l-3-3m3 3H9" />
                            </svg>
                            <span class="text-sm">Sign out</span>
                        </button>
                    </form>
                </div>
            </div>

            @auth
                @php
                    $canUseAdmin = auth()->user()?->roles()->where('slug', 'super-admin')->exists()
                        || auth()->user()?->roles()->where('level', '>=', 99)->exists();
                @endphp

                @if($canUseAdmin)
                    <div class="mb-2">
                        <h3 class="px-3 mb-2 text-[10px] font-semibold tracking-wider text-gray-400 uppercase">Admin</h3>
                        <div class="space-y-1">
                            <a href="{{ route('admin.dashboard') }}"
                                class="group flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-white/5">
                                <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M12 3.75l7.5 3.75v5.25c0 4.28-4.35 6.9-7.5 7.5-3.15-.6-7.5-3.22-7.5-7.5V7.5L12 3.75z" />
                                </svg>
                                <span class="text-sm">Admin Control Panel</span>
                            </a>
                            <a href="{{ route('admin.nhl-shot-attempts.index') }}"
                                class="group flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-white/5">
                                <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M3.75 12h16.5M12 3.75v16.5M6.75 6.75l10.5 10.5M17.25 6.75l-10.5 10.5" />
                                </svg>
                                <span class="text-sm">Admin Shot Attempts</span>
                            </a>
                            <a href="{{ route('admin.nhl-sat-models.index') }}"
                                class="group flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-white/5">
                                <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M4.5 18.75h15M6.75 15l3.75-3.75 3 3L18 9.75M6 5.25h12" />
                                </svg>
                                <span class="text-sm">SAT Models</span>
                            </a>
                            <a href="{{ route('admin.nhl-sat-engines.index') }}"
                                class="group flex items-center gap-3 rounded-xl px-3 py-2 hover:bg-white/5">
                                <span class="text-sm">SAT Engines</span>
                            </a>
                            <a href="{{ route('admin.nhl-faceoffs.index') }}"
                                class="group flex items-center gap-3 px-3 py-2 rounded-xl hover:bg-white/5">
                                <svg class="h-5 w-5 text-gray-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                    stroke-width="1.5">
                                    <path stroke-linecap="round" stroke-linejoin="round"
                                        d="M7.5 12h9M12 7.5v9M5.25 5.25l13.5 13.5M18.75 5.25L5.25 18.75" />
                                </svg>
                                <span class="text-sm">Admin Faceoffs</span>
                            </a>
                            <a href="{{ route('admin.webhooks.index') }}"
                                class="group flex items-center gap-3 rounded-xl px-3 py-2 hover:bg-white/5">
                                <span class="text-sm">Webhooks</span>
                            </a>
                            @can('manage-diq-bot')
                                <a href="{{ route('admin.dashboard', ['tab' => 'diq']) }}" class="group flex items-center gap-3 rounded-xl px-3 py-2 hover:bg-white/5">
                                    <span class="text-sm">DIQ</span>
                                </a>
                            @endcan
                        </div>
                    </div>
                @endif
            @endauth
        </div>
    </section>
</div>
