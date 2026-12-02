<script setup>
// Accounting settings — placeholder for now; what belongs here (rates, billing, payroll rules …) is decided next.
import AppShell from '@/components/layout/AppShell.vue'
</script>

<template>
  <AppShell>
    <h1 class="page-title">Accounting settings</h1>
    <p class="page-lead">Nothing here yet — this is where the accounting rules of your company will be set.</p>
  </AppShell>
</template>

<style scoped>
.page-title {
  font-family: var(--font-display);
  font-weight: 700;
  margin: 0 0 0.35rem;
}

.page-lead {
  color: var(--color-slate);
  margin: 0 0 2rem;
  max-width: 60ch;
}
</style>
