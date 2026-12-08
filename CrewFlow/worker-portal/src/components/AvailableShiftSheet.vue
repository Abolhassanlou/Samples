<script setup>
import { formatDateRange, rateLabel } from '@/utils/shiftFormat'

defineProps({
  shift: { type: Object, default: null }, // an available shift to show, or null (closed)
  busyKey: { type: String, default: null }, // `${shiftId}-${positionId | 'none'}` while that request is in flight
  error: { type: String, default: '' },
})

// `interest` carries (shift, positionId?) — the parent does the request, so
// Jobs and Calendar both go through their own reload afterwards.
const emit = defineEmits(['close', 'interest'])
</script>

<template>
<div v-if="shift" class="detail-overlay" @click.self="emit('close')">
  <div class="detail-sheet">
    <div class="detail-header">
      <h2 class="detail-title">{{ shift.title }}</h2>
      <button class="detail-close" @click="emit('close')">✕</button>
    </div>

    <dl class="detail-list">
      <div class="detail-row">
        <dt>When</dt>
        <dd>{{ formatDateRange(shift) }}</dd>
      </div>
      <div v-if="shift.location_address" class="detail-row">
        <dt>Location</dt>
        <dd>{{ shift.location_address }}</dd>
      </div>
      <div v-if="rateLabel(shift)" class="detail-row">
        <dt>Rate</dt>
        <dd>{{ rateLabel(shift) }}</dd>
      </div>
      <div v-if="shift.internal_contact_name" class="detail-row">
        <dt>Contact</dt>
        <dd>
          {{ shift.internal_contact_name }}
          <span v-if="shift.internal_contact_phone"> · {{ shift.internal_contact_phone }}</span>
        </dd>
      </div>
      <div v-if="shift?.branch && (shift.branch.phone || shift.branch.address)" class="detail-row">
        <dt>Branch</dt>
        <dd>
          {{ shift.branch.name }}
          <a v-if="shift.branch.phone" :href="`tel:${shift.branch.phone.replace(/[^\d+]/g, '')}`" class="branch-call"> · {{ shift.branch.phone }}</a>
          <span v-if="shift.branch.address" class="branch-address">{{ shift.branch.address }}</span>
        </dd>
      </div>
      <div v-if="shift.description" class="detail-row detail-row--wide">
        <dt>Description</dt>
        <dd class="detail-description">{{ shift.description }}</dd>
      </div>
    </dl>

    <p v-if="error" class="error-banner error-banner--in-sheet" role="alert">{{ error }}</p>

    <div class="detail-actions">
      <template v-if="shift.positions?.length > 0">
        <div v-for="position in shift.positions" :key="position.id" class="position-row">
          <span class="position-name">
            {{ position.role_name }}
            <span class="position-count">({{ position.confirmed_count }}/{{ position.quantity_needed }})</span>
          </span>
          <button
            class="interest-button"
            :disabled="busyKey === `${shift.id}-${position.id}`"
            @click="emit('interest', shift, position.id)"
          >
            {{ busyKey === `${shift.id}-${position.id}` ? 'Applying…' : 'Express interest' }}
          </button>
        </div>
      </template>
      <button
        v-else
        class="interest-button interest-button--full"
        :disabled="busyKey === `${shift.id}-none`"
        @click="emit('interest', shift)"
      >
        {{ busyKey === `${shift.id}-none` ? 'Applying…' : 'Express interest' }}
      </button>
    </div>
  </div>
</div>
</template>

<style scoped>
.detail-overlay {
  position: fixed;
  inset: 0;
  background: rgba(28, 37, 48, 0.5);
  display: flex;
  align-items: flex-end;
  z-index: 30;
}

.detail-sheet {
  width: 100%;
  max-height: 85vh;
  overflow-y: auto;
  background: var(--color-paper);
  border-radius: 16px 16px 0 0;
  padding: 1.25rem 1.25rem calc(1.5rem + env(safe-area-inset-bottom));
}

.detail-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
  margin-bottom: 0.6rem;
}

.detail-title {
  font-family: var(--font-display);
  font-weight: 700;
  font-size: 1.15rem;
  margin: 0;
  color: var(--color-ink);
}

.detail-close {
  flex-shrink: 0;
  width: 30px;
  height: 30px;
  border-radius: 50%;
  border: none;
  background: rgba(74, 90, 106, 0.12);
  color: var(--color-slate);
  font-size: 0.9rem;
  cursor: pointer;
}

.detail-list {
  margin: 1rem 0;
  display: flex;
  flex-direction: column;
  gap: 0.7rem;
}

.detail-row dt {
  font-size: 0.72rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  color: var(--color-slate);
  margin: 0 0 0.2rem;
}

.detail-row dd {
  font-size: 0.88rem;
  color: var(--color-ink);
  margin: 0;
}

.detail-description {
  white-space: pre-wrap;
  line-height: 1.5;
}

.detail-actions {
  margin-top: 1.25rem;
  padding-top: 1rem;
  border-top: 1px solid var(--color-line);
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
}

.position-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.6rem;
}

.position-name {
  font-size: 0.85rem;
  font-weight: 600;
}

.position-count {
  font-size: 0.75rem;
  font-weight: 400;
  color: var(--color-slate);
}

.interest-button {
  flex-shrink: 0;
  font-size: 0.78rem;
  font-weight: 600;
  padding: 0.4rem 0.8rem;
  color: var(--color-ink);
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}

.interest-button--full {
  width: 100%;
  padding: 0.65rem;
}

.error-banner--in-sheet {
  margin: 0 0 1rem;
}

.branch-call {
  font-weight: 600;
  color: var(--color-amber-dark);
  text-decoration: none;
}

.branch-address {
  display: block;
  color: var(--color-slate);
}
</style>
