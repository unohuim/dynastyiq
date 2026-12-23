<script setup>
import RosterSheet from "./RosterSheet.vue";
defineProps({ state: { type: Object, required: true } });
</script>

<template>
    <RosterSheet :state="state" show-summary show-header />
</template>
