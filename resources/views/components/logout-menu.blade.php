@props(['compact' => false])

{{--
    Logout button + menu listing the devices this account is signed in on.
    The plain "Log out" form (no scope) is the fallback whenever the list is
    unavailable, so it keeps the original behaviour: administrators sign out
    everywhere, other roles on this device.
--}}
<div
    {{ $attributes->merge(['class' => 'relative']) }}
    x-data="logoutMenu(@js(route('account.sessions')))"
    @click.outside="close()"
    @keydown.escape.window="close()"
>
    <button
        type="button"
        title="Logout"
        @click="toggle()"
        :aria-expanded="open"
        aria-haspopup="true"
        class="{{ $compact ? 'p-1.5 text-rose-500' : 'p-2 text-rose-400 hover:text-rose-600' }} rounded-full hover:bg-rose-50 transition focus:outline-none focus:ring-2 focus:ring-rose-200"
    >
        <span class="sr-only">Logout</span>
        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15m3 0l3-3m0 0l-3-3m3 3H9" />
        </svg>
    </button>

    <div
        x-cloak
        x-show="open"
        x-transition.opacity.duration.150ms
        class="absolute right-0 top-full z-[70] mt-2 w-80 max-w-[calc(100vw-1.5rem)] overflow-hidden rounded-xl border border-slate-200 bg-white text-left shadow-xl shadow-slate-900/10"
        role="dialog"
        aria-label="Signed-in devices"
    >
        <div class="border-b border-slate-100 px-4 py-3">
            <p class="text-sm font-semibold text-slate-900" x-text="heading">Signed in</p>
            <p class="mt-0.5 truncate text-xs text-slate-500">{{ auth()->user()->email }}</p>
        </div>

        <div class="max-h-72 overflow-y-auto">
            <p x-show="loading && !loaded" class="px-4 py-4 text-sm text-slate-500">Loading devices…</p>
            <p x-show="failed" x-cloak class="px-4 py-4 text-sm text-slate-500">Couldn't load devices.</p>

            <ul x-show="loaded && supported && sessions.length" x-cloak class="divide-y divide-slate-100">
                <template x-for="(s, i) in sessions" :key="i">
                    <li class="flex items-start gap-3 px-4 py-3">
                        <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg" :class="s.is_current ? 'bg-emerald-50 text-emerald-600' : 'bg-slate-100 text-slate-500'">
                            <svg x-show="s.device === 'desktop'" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9 17.25v1.007a3 3 0 01-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0115 18.257V17.25m6-12V15a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 15V5.25m18 0A2.25 2.25 0 0018.75 3H5.25A2.25 2.25 0 003 5.25m18 0V12a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 12V5.25" />
                            </svg>
                            <svg x-show="s.device !== 'desktop'" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 1.5H8.25A2.25 2.25 0 006 3.75v16.5a2.25 2.25 0 002.25 2.25h7.5A2.25 2.25 0 0018 20.25V3.75a2.25 2.25 0 00-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-3 18.75h3" />
                            </svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="flex items-center gap-1.5 text-sm font-medium text-slate-900">
                                <span class="truncate" x-text="`${s.browser} on ${s.platform}`"></span>
                                <span x-show="s.is_current" class="shrink-0 rounded-full bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-emerald-700">This device</span>
                            </p>
                            <p class="truncate text-xs text-slate-500">
                                <span x-text="s.last_active"></span><span x-show="s.ip_address"> · </span><span x-text="s.ip_address || ''"></span>
                            </p>
                        </div>
                    </li>
                </template>
            </ul>
        </div>

        <div class="space-y-2 border-t border-slate-100 bg-slate-50/70 px-4 py-3">
            {{-- List not ready, failed, or not supported: original behaviour. --}}
            <template x-if="!loaded || !supported">
                <form action="{{ route('logout') }}" method="post">
                    @csrf
                    <button type="submit" class="w-full rounded-lg bg-rose-600 px-3 py-2 text-sm font-semibold text-white hover:bg-rose-700 focus:outline-none focus:ring-2 focus:ring-rose-300">Log out</button>
                </form>
            </template>

            {{-- Administrators: logout always ends every device. --}}
            <template x-if="loaded && supported && logsOutEverywhere">
                <form action="{{ route('logout') }}" method="post">
                    @csrf
                    <input type="hidden" name="scope" value="all">
                    <button type="submit" class="w-full rounded-lg bg-rose-600 px-3 py-2 text-sm font-semibold text-white hover:bg-rose-700 focus:outline-none focus:ring-2 focus:ring-rose-300" x-text="otherCount > 0 ? 'Log out all devices' : 'Log out'"></button>
                </form>
            </template>

            {{-- Other roles: this device, plus all devices when there are others. --}}
            <template x-if="loaded && supported && !logsOutEverywhere">
                <div class="space-y-2">
                    <form action="{{ route('logout') }}" method="post">
                        @csrf
                        <input type="hidden" name="scope" value="device">
                        <button type="submit" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-800 hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-slate-200" :class="otherCount > 0 ? '' : '!border-rose-600 !bg-rose-600 !text-white hover:!bg-rose-700'">Log out</button>
                    </form>
                    <form x-show="otherCount > 0" action="{{ route('logout') }}" method="post">
                        @csrf
                        <input type="hidden" name="scope" value="all">
                        <button type="submit" class="w-full rounded-lg bg-rose-600 px-3 py-2 text-sm font-semibold text-white hover:bg-rose-700 focus:outline-none focus:ring-2 focus:ring-rose-300">Log out all devices</button>
                    </form>
                </div>
            </template>
        </div>
    </div>
</div>
