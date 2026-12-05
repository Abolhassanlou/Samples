<script setup>
// A Google map of an address, without any key: the embedded map of the address as typed, and a link that
// opens it in Google Maps (route planning, street view …). Nothing is stored — only the address is used.
import { computed, ref } from 'vue'

const props = defineProps({
  address: { type: String, default: '' },
  label: { type: String, default: '' },
  // Start closed with a "Show on map" link (a form), or show the map right away.
  collapsed: { type: Boolean, default: true },
  height: { type: Number, default: 240 },
})

const open = ref(!props.collapsed)
const query = computed(() => encodeURIComponent((props.address || '').trim()))
const embedUrl = computed(() => `https://maps.google.com/maps?q=${query.value}&z=15&output=embed`)
const openUrl = computed(() => `https://www.google.com/maps/search/?api=1&query=${query.value}`)
const hasAddress = computed(() => (props.address || '').trim().length > 2)
</script>

<template>
  <div v-if="hasAddress" class="map">
    <div class="map-links">
      <button v-if="collapsed" type="button" class="map-toggle" @click="open = !open">{{ open ? 'Hide map' : `Show ${label || 'it'} on map` }}</button>
      <a :href="openUrl" target="_blank" rel="noopener" class="map-open">Open in Google Maps ↗</a>
    </div>
    <iframe
      v-if="open"
      :src="embedUrl"
      :style="{ height: `${height}px` }"
      class="map-frame"
      loading="lazy"
      referrerpolicy="no-referrer-when-downgrade"
      :title="`Map: ${address}`"
    ></iframe>
  </div>
</template>

<style scoped>
.map-links {
  display: flex;
  flex-wrap: wrap;
  gap: 1rem;
  align-items: center;
  font-size: 0.85rem;
}

.map-toggle {
  padding: 0;
  background: none;
  border: none;
  font: inherit;
  font-weight: 600;
  color: var(--color-amber-dark);
  cursor: pointer;
}

.map-open {
  font-weight: 600;
  color: var(--color-amber-dark);
  text-decoration: none;
}

.map-frame {
  display: block;
  width: 100%;
  margin-top: 0.6rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
}
</style>
