<script setup>
// "Need to reach us?" — the phone (tap to call) and address of the worker's own branch.
import { ref, computed, onMounted } from 'vue'
import { fetchContact } from '@/api/contact'

const contact = ref(null) // null = not loaded or failed: the card simply does not appear

onMounted(async () => {
  try {
    contact.value = await fetchContact()
  } catch {
    contact.value = null
  }
})

const visible = computed(() => !!contact.value && (contact.value.phone || contact.value.address))

// "Your branch: Berlin" when the phone is the branch's own, otherwise the company's name.
const who = computed(() => {
  const c = contact.value
  if (!c) return ''
  if (c.phone_from === 'branch' || (!c.phone && c.address_from === 'branch')) return c.branch_name ? `Your branch: ${c.branch_name}` : ''
  return c.company_name || ''
})

// tel: links want digits and a leading +.
const telHref = computed(() => `tel:${(contact.value?.phone || '').replace(/[^\d+]/g, '')}`)
</script>

<template>
  <section v-if="visible" class="contact">
    <h2 class="contact-title">Need to reach us?</h2>
    <p v-if="who" class="contact-who">{{ who }}</p>
    <a v-if="contact.phone" :href="telHref" class="call">Call {{ contact.phone }}</a>
    <p v-if="contact.address" class="address">{{ contact.address }}</p>
  </section>
</template>

<style scoped>
.contact {
  display: flex;
  flex-direction: column;
  gap: 0.45rem;
  padding: 1rem 1.1rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 12px;
}

.contact-title {
  margin: 0;
  font-family: var(--font-display);
  font-size: 0.95rem;
  font-weight: 700;
  color: var(--color-ink);
}

.contact-who {
  margin: 0;
  font-size: 0.82rem;
  color: var(--color-slate);
}

.call {
  align-self: flex-start;
  padding: 0.6rem 1.2rem;
  font-size: 0.92rem;
  font-weight: 700;
  color: var(--color-ink);
  text-decoration: none;
  background: var(--color-amber);
  border-radius: 8px;
}

.address {
  margin: 0;
  font-size: 0.85rem;
  line-height: 1.45;
  color: var(--color-slate);
}
</style>
