<section class="my-3 overflow-hidden rounded-lg border border-slate-200" data-shared-draft-picks>
    <h2 class="bg-slate-50 px-3 py-2 text-sm font-semibold text-slate-900">Owned Draft Picks</h2>
    @forelse (collect($ownedDraftPicks)->groupBy(fn (array $pick): string => ($pick['year'] ?? 'Year not recorded') . ' · ' . $pick['draft_name']) as $label => $picks)
        <div class="border-t border-slate-200 px-3 py-2">
            <h3 class="text-xs font-semibold text-slate-600">{{ $label }}</h3>
            <ul class="mt-2 divide-y divide-slate-100 text-sm text-slate-800">
                @foreach ($picks as $pick)
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 py-2">
                        <span>Round {{ $pick['round'] ?? 'TBD' }}</span>
                        @if ($pick['pick'] !== null) <span class="text-slate-500">Pick {{ $pick['pick'] }}</span> @endif
                        @if ($pick['overall_pick'] !== null) <span class="text-slate-500">#{{ $pick['overall_pick'] }} overall</span> @endif
                        @if ($pick['original_team']) <span class="text-xs text-slate-500">Originally {{ $pick['original_team'] }}</span> @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @empty
        <p class="px-3 py-4 text-sm text-slate-500">No owned, unspent draft picks are saved for this team.</p>
    @endforelse
</section>
