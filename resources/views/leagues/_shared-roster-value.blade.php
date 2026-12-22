@php($value = $player['stats'][$heading['key']] ?? null)
@if ($heading['key'] === 'cap_hit')
    {{ $player['cap_hit_label'] ?? '—' }}
@elseif (isset($heading['decimals']) && is_numeric($value))
    {{ number_format($value, $heading['decimals']) }}
@else
    {{ $value ?? '—' }}
@endif
