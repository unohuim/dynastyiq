<section class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" data-shared-draft-picks>
    <header class="flex items-center justify-between gap-3 border-b border-[#254052] bg-[#102a3b] px-3 py-2.5 sm:px-4">
        <h2 class="text-xs font-semibold text-slate-100 sm:text-sm">Owned Draft Picks</h2>
        <span class="rounded-md bg-cyan-200/10 px-2 py-0.5 text-[10px] font-medium tabular-nums text-cyan-200">{{ count($ownedDraftPicks) }}</span>
    </header>
    <div class="divide-y divide-[#1c3546]">
        @forelse (collect($ownedDraftPicks)->groupBy(fn (array $pick): string => ($pick['year'] ?? 'Year not recorded') . ' · ' . $pick['draft_name']) as $label => $picks)
            <div class="px-3 py-3 sm:px-4">
                <h3 class="mb-2 break-words text-[10px] font-medium text-slate-400">{{ $label }}</h3>
                <ul class="flex flex-wrap gap-2">
                    @foreach ($picks as $pick)
                        <li class="max-w-full rounded-lg border border-[#2a4a5f] bg-[#102b3d] px-2.5 py-1.5 text-[11px]">
                            <span class="font-semibold text-cyan-100">Round {{ $pick['round'] ?? 'TBD' }}</span>
                            @if ($pick['pick'] !== null) <span class="ml-1 text-slate-400">Pick {{ $pick['pick'] }}</span> @endif
                            @if ($pick['overall_pick'] !== null) <span class="ml-1 text-slate-400">#{{ $pick['overall_pick'] }} overall</span> @endif
                            @if ($pick['original_team']) <span class="mt-0.5 block break-words text-[9px] text-slate-400">Originally {{ $pick['original_team'] }}</span> @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @empty
            <p class="px-3 py-4 text-xs text-slate-400 sm:px-4">No owned, unspent draft picks are saved for this team.</p>
        @endforelse
    </div>
</section>
