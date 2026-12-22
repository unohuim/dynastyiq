<div class="space-y-5 py-3" data-shared-roster-stats>
    @include('leagues._shared-roster-picks')
    <div>
        <h2 class="text-base font-semibold text-slate-950">Player stats</h2>
        <p class="mt-1 text-xs text-slate-500">
            {{ substr($rosterStats['season'], 0, 4) }}–{{ substr($rosterStats['season'], 6, 2) }} · Regular season totals.
            NHL totals describe the player’s season, not points earned while on this fantasy roster.
            Saved provider totals are labelled where available. Minor League shows current-season totals for each league and team. — means unavailable.
        </p>
        @if (! $rosterStats['configured'])
            <p class="mt-2 text-sm text-slate-600">League scoring categories are not configured or mapped yet.</p>
        @endif
    </div>
    @foreach ($rosterStats['groups'] as $group)
        <section class="overflow-hidden rounded-lg border border-slate-200" aria-label="{{ $group['label'] }}">
            <h3 class="bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-900">{{ $group['label'] }}</h3>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="border-y border-slate-200 bg-slate-50 text-xs text-slate-600">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-left">Player</th>
                            @foreach ($group['headings'] as $heading)
                                <th scope="col" class="whitespace-nowrap px-3 py-2 text-right">{{ $heading['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($group['players'] as $player)
                            <tr>
                                <th scope="row" class="min-w-44 px-3 py-2 text-left font-normal">
                                    <div class="font-medium text-slate-900">{{ $player['name'] }}</div>
                                    <div class="text-[11px] text-slate-500">
                                        {{ $player['roster_slot'] ?: $player['position'] }}
                                        @if (! empty($player['league'])) · {{ $player['league'] }} @endif
                                        @if (! empty($player['team'])) · {{ $player['team'] }} @endif
                                        @if ($player['source'] === 'provider') · Provider totals @endif
                                    </div>
                                </th>
                                @foreach ($group['headings'] as $heading)
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-slate-700">{{ $heading['key'] === 'cap_hit' ? $player['cap_hit_label'] : (isset($heading['decimals']) && is_numeric($player['stats'][$heading['key']] ?? null) ? number_format($player['stats'][$heading['key']], $heading['decimals']) : ($player['stats'][$heading['key']] ?? '—')) }}</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($group['headings']) + 1 }}" class="px-3 py-4 text-slate-500">{{ str_starts_with($group['key'], 'minor') ? 'No ' . ($group['key'] === 'minor_goalie' ? 'minor-league goalies' : 'minor-league skaters') . ' on this roster.' : 'No ' . strtolower($group['label']) . ' on this roster.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
</div>
