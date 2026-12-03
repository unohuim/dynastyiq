<script setup>
defineProps({ source: { type: String, default: 'schedule' } });
const paths = {
    schedule: ['M5 5h14v16H5z', 'M8 2v6', 'M16 2v6', 'M5 10h14', 'M8 13h1m3 0h1m3 0h.1M8 17h1m3 0h1'],
    pbp: ['M2 12h4l2-7 4 14 3-10 2 3h5'],
    boxscore: ['m12 2 9 5v10l-9 5-9-5V7l9-5Z', 'm3 7 9 5 9-5', 'M12 12v10'],
    shifts: ['M9 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z', 'M2 21v-2a7 7 0 0 1 14 0v2H2Z', 'M17 4a4 4 0 0 1 0 8', 'M19 15a6 6 0 0 1 3 4v2h-3'],
    players: ['M3 4h18v16H3z', 'M9 12a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z', 'M5 17a4 4 0 0 1 8 0', 'M15 8h3m-3 4h3m-3 4h3'],
    arenas: ['M3 6a9 4 0 0 1 18 0 9 4 0 0 1-18 0Z', 'M3 6v12a9 4 0 0 0 18 0V6', 'M3 12a9 4 0 0 0 18 0'],
    games: ['M7 6h10a4 4 0 0 1 4 3l1 8a2 2 0 0 1-3 2l-4-3H9l-4 3a2 2 0 0 1-3-2l1-8a4 4 0 0 1 4-3Z', 'M7 9v6m-3-3h6', 'M16 10h.1m3 3h.1'],
};
</script>

<template>
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
        <path v-for="(path, index) in paths[source] ?? paths.schedule" :key="index" :d="path" />
    </svg>
</template>
