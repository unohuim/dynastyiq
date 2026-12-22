<div class="min-w-0 space-y-4" data-shared-roster-stats>
    @include('leagues._shared-roster-picks')
    <div class="px-1">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-semibold tracking-tight text-white sm:text-base">Player stats</h2>
            <span class="text-[10px] font-medium tabular-nums text-cyan-200">{{ substr($rosterStats['season'], 0, 4) }}–{{ substr($rosterStats['season'], 6, 2) }} · Regular season</span>
        </div>
        <p class="mt-1 text-[10px] leading-relaxed text-slate-400 sm:text-xs">Scouting totals, not roster-earned points. Provider totals labelled. Minor stats retain their league/team. — means unavailable.</p>
        @if (! $rosterStats['configured'])
            <p class="mt-2 text-xs text-amber-200">League scoring categories are not configured or mapped yet.</p>
        @endif
    </div>
    @foreach ($rosterStats['groups'] as $group)
        @php
            $hasCap = in_array('cap_hit', array_column($group['headings'], 'key'), true);
            $mobileHeadings = array_filter($group['headings'], static fn (array $heading): bool => $heading['key'] !== 'cap_hit');
            $emptyText = str_starts_with($group['key'], 'minor')
                ? 'No ' . ($group['key'] === 'minor_goalie' ? 'minor-league goalies' : 'minor-league skaters') . ' on this roster.'
                : 'No ' . strtolower($group['label']) . ' on this roster.';
        @endphp
        <section class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" aria-label="{{ $group['label'] }}" data-roster-group="{{ $group['key'] }}">
            <header class="flex items-center justify-between gap-3 border-b border-[#254052] bg-[#102a3b] px-3 py-2.5 sm:px-4">
                <h3 class="text-xs font-semibold tracking-wide text-slate-100 sm:text-sm">{{ $group['label'] }}</h3>
                <span class="rounded-md bg-cyan-200/10 px-2 py-0.5 text-[10px] font-medium tabular-nums text-cyan-200">{{ count(array_unique(array_column($group['players'], 'id'))) }} players</span>
            </header>
            <div class="hidden min-w-0 overflow-x-auto md:block" data-roster-desktop>
                <table class="w-full text-xs">
                    <thead class="border-b border-[#254052] bg-[#0d2332] text-[10px] uppercase tracking-wide text-slate-400">
                        <tr>
                            <th scope="col" class="sticky left-0 z-10 bg-[#0d2332] px-4 py-2.5 text-left">Player</th>
                            <th scope="col" class="px-3 py-2.5 text-right">Age</th>
                            @foreach ($group['headings'] as $heading)
                                <th scope="col" class="whitespace-nowrap px-3 py-2.5 text-right">{{ $heading['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#1c3546]">
                        @forelse ($group['players'] as $player)
                            <tr class="group transition-colors duration-150 hover:bg-[#102a3a]" data-player-id="{{ $player['id'] }}">
                                <th scope="row" class="sticky left-0 z-10 min-w-52 bg-[#0b1e2b] px-4 py-2.5 text-left font-normal group-hover:bg-[#102a3a]">
                                    <div class="flex items-center gap-2.5">
                                        <span class="inline-flex min-w-7 shrink-0 items-center justify-center rounded border border-cyan-300/15 bg-cyan-200/5 px-1 py-1 text-[9px] font-semibold text-cyan-200">{{ $player['roster_slot'] ?: $player['position'] }}</span>
                                        <div>
                                            <div class="font-medium text-slate-100">{{ $player['name'] }}</div>
                                            <div class="mt-0.5 text-[10px] text-slate-400">{{ implode(' · ', array_filter([$player['league'] ?? null, $player['team'] ?? null, $player['source'] === 'provider' ? 'Provider totals' : null])) }}</div>
                                        </div>
                                    </div>
                                </th>
                                <td class="px-3 py-2.5 text-right tabular-nums text-slate-400">{{ $player['age'] ?? '—' }}</td>
                                @foreach ($group['headings'] as $heading)
                                    <td class="whitespace-nowrap px-3 py-2.5 text-right tabular-nums {{ $heading['key'] === 'cap_hit' ? 'text-cyan-200' : 'text-slate-200' }}">@include('leagues._shared-roster-value')</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($group['headings']) + 2 }}" class="px-4 py-5 text-slate-400">{{ $emptyText }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <ul class="divide-y divide-[#254052] md:hidden" data-roster-mobile>
                @forelse ($group['players'] as $player)
                    <li class="min-w-0 px-3 py-3" data-player-id="{{ $player['id'] }}">
                        <div class="flex min-w-0 items-start justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <div class="flex min-w-0 items-start gap-2">
                                    <span class="inline-flex min-w-6 shrink-0 items-center justify-center rounded border border-cyan-300/15 bg-cyan-200/5 px-1 py-0.5 text-[9px] font-semibold text-cyan-200">{{ $player['roster_slot'] ?: $player['position'] }}</span>
                                    <span class="min-w-0 break-words text-xs font-semibold leading-5 text-slate-100">{{ $player['name'] }}</span>
                                </div>
                                <p class="mt-1 break-words text-[10px] leading-4 text-slate-400">{{ implode(' · ', array_filter([$player['league'] ?? null, $player['team'] ?? null, $player['source'] === 'provider' ? 'Provider totals' : null])) }}</p>
                            </div>
                            <dl class="flex shrink-0 gap-3 text-right text-[9px]" data-roster-player-context>
                                <div><dt class="uppercase tracking-wide text-slate-400">Age</dt><dd class="mt-0.5 text-xs font-medium tabular-nums text-slate-300">{{ $player['age'] ?? '—' }}</dd></div>
                                @if ($hasCap)
                                    <div><dt class="uppercase tracking-wide text-slate-400">Cap Hit</dt><dd class="mt-0.5 text-xs font-medium tabular-nums text-cyan-200">{{ $player['cap_hit_label'] }}</dd></div>
                                @endif
                            </dl>
                        </div>
                        @if ($mobileHeadings !== [])
                            <dl class="mt-2 grid grid-cols-3 gap-x-3 gap-y-2 border-t border-[#1c3546] pt-2 min-[420px]:grid-cols-4" data-roster-stat-grid>
                                @foreach ($mobileHeadings as $heading)
                                    <div class="min-w-0"><dt class="break-words text-[9px] font-medium leading-3 text-slate-400">{{ $heading['label'] }}</dt><dd class="mt-0.5 text-xs font-semibold tabular-nums text-slate-200">@include('leagues._shared-roster-value')</dd></div>
                                @endforeach
                            </dl>
                        @endif
                    </li>
                @empty
                    <li class="px-3 py-4 text-xs text-slate-400">{{ $emptyText }}</li>
                @endforelse
            </ul>
        </section>
    @endforeach
</div>
