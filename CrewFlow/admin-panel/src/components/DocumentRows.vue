<script setup>
// "+ Add document": every press adds a line — a name for the workers and the file itself. As many lines as
// the event needs. v-model = [{ key, title, file }]; lines without a file are ignored when uploading.
import { titleFromFile } from '@/utils/fileTitle'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  max: { type: Number, default: 20 },
})
const emit = defineEmits(['update:modelValue'])

let counter = 0
const add = () => emit('update:modelValue', [...props.modelValue, { key: `d${Date.now()}-${counter++}`, title: '', file: null }])
const patch = (i, change) => emit('update:modelValue', props.modelValue.map((row, k) => (k === i ? { ...row, ...change } : row)))
const drop = (i) => emit('update:modelValue', props.modelValue.filter((_, k) => k !== i))

function pick(i, event) {
  const file = event.target.files[0] || null
  event.target.value = ''
  if (!file) return
  // The name starts as the file's own name; the admin changes it.
  patch(i, { file, title: props.modelValue[i].title.trim() ? props.modelValue[i].title : titleFromFile(file) })
}
</script>

<template>
  <div class="docs">
    <div v-for="(row, i) in modelValue" :key="row.key" class="doc">
      <input
        :value="row.title"
        type="text"
        maxlength="120"
        class="doc-title"
        placeholder="Name, e.g. Route plan"
        @input="patch(i, { title: $event.target.value })"
      />
      <label class="doc-file" :class="{ 'doc-file--set': row.file }">
        <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt" @change="pick(i, $event)" />
        <span class="doc-file-text">{{ row.file ? row.file.name : 'Choose file…' }}</span>
      </label>
      <button type="button" class="doc-drop" aria-label="Remove this line" @click="drop(i)">✕</button>
    </div>
    <button v-if="modelValue.length < max" type="button" class="doc-add" @click="add">+ Add document</button>
  </div>
</template>

<style scoped>
.docs {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  align-items: flex-start;
}

.doc {
  width: 100%;
  display: flex;
  align-items: center;
  gap: 0.6rem;
}

.doc-title {
  flex: 1;
  min-width: 0;
  padding: 0.5rem 0.7rem;
  font: inherit;
  font-size: 0.9rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
}

.doc-file {
  flex: 1;
  min-width: 0;
  padding: 0.5rem 0.7rem;
  font-size: 0.85rem;
  text-align: center;
  color: var(--color-slate);
  border: 1px dashed var(--color-line);
  border-radius: 8px;
  background: #fff;
  cursor: pointer;
}

.doc-file--set {
  border-style: solid;
  color: var(--color-ink);
}

.doc-file-text {
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.hidden {
  display: none;
}

.doc-drop {
  flex-shrink: 0;
  padding: 0.3rem 0.5rem;
  background: none;
  border: none;
  font: inherit;
  color: var(--color-danger);
  cursor: pointer;
}

.doc-add {
  padding: 0.45rem 1rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 700;
  cursor: pointer;
}
</style>
