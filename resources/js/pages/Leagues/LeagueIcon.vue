<script setup>
defineProps({ name: String });
const paths = {
    search: ['M10 3a7 7 0 1 0 0 14 7 7 0 0 0 0-14Z', 'm15 15 6 6'],
    filters: ['M3 6h18', 'M3 12h18', 'M3 18h18', 'M8 3v6', 'M16 9v6', 'M10 15v6'],
    league: ['m12 2 9 5v10l-9 5-9-5V7l9-5Z', 'm3 7 9 5 9-5', 'M12 12v10', 'm7 4 10 15', 'M17 4 7 19'],
    teams: ['M8 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z', 'M2 22v-4a6 6 0 0 1 12 0v4', 'M17 4a4 4 0 0 1 0 8', 'M17 15a5 5 0 0 1 5 5v2'],
    coins: ['M12 8c4 0 8-1.3 8-3s-4-3-8-3-8 1.3-8 3 4 3 8 3Z', 'M4 5v6c0 4 16 4 16 0V5', 'M4 11v6c0 4 16 4 16 0v-6'],
    trend: ['m2 18 7-7 4 4 9-11', 'M16 4h6v6'],
    trophy: ['M7 2h10v8a5 5 0 0 1-10 0V2Z', 'M7 5H3v3a4 4 0 0 0 4 4', 'M17 5h4v3a4 4 0 0 1-4 4', 'M12 15v7', 'M7 22h10'],
    shield: ['m12 2 9 4-2 10-7 6-7-6L3 6l9-4Z', 'm8 12 3 3 6-7'],
    activity: ['M13 2 3 14h8l-1 8 11-13h-8l1-7Z'],
};
</script>
<template><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path v-for="(path, index) in paths[name] ?? paths.league" :key="index" :d="path"/></svg></template>
