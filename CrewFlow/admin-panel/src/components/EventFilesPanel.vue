<script setup>
// The files of an event: instructions, photos, a plan of the place. Add or remove them here; the
// workers see them in their app once their place on the event is confirmed.
import { ref, computed, onMounted } from 'vue'
import { fetchEventFiles, uploadEventFile, renameEventFile, deleteEventFile, downloadEventFile, viewEventFile } from '@/api/eventFiles'
import DocumentRows from '@/components/DocumentRows.vue'
import { askConfirm } from '@/utils/confirm'

const props = defineProps({
  eventId: { type: [Number, String], required: true },
  // How many files of a just created event could not be uploaded (the form passes it on).
  failed: { type: Number, default: 0 },
})

const files = ref([])
const loading = ref(true)
const busy = ref(false)
const error = ref(props.failed ? `${props.failed} file${props.failed === 1 ? '' : 's'} could not be added. Add ${props.failed === 1 ? 'it' : 'them'} again here.` : '')

const size = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`)

async function load() {
  try {
    files.value = await fetchEventFiles(props.eventId)
  } catch {
    error.value = 'Could not load the files. Check your connection and try again.'
  } finally {
    loading.value = false
  }
}

// New documents: lines of "name + file" that are uploaded together.
const drafts = ref([])
const ready = computed(() => drafts.value.filter((r) => r.file))

async function uploadDrafts() {
  if (!ready.value.length) return
  busy.value = true
  error.value = ''
  const problems = []
  const left = []
  for (const row of drafts.value) {
    if (!row.file) continue
    try {
      files.value = [...files.value, await uploadEventFile(props.eventId, row.file, row.title)]
    } catch (e) {
      const fieldErrors = e?.response?.data?.errors
      problems.push(`${row.title || row.file.name}: ${fieldErrors ? Object.values(fieldErrors).flat().join(' ') : e?.response?.data?.message || 'could not be added.'}`)
      left.push(row) // stays, to try again
    }
  }
  drafts.value = left
  error.value = problems.join(' ')
  busy.value = false
}

// Rename: the title becomes an input until saved.
const renaming = ref(null) // { id, title }
const startRename = (file) => { renaming.value = { id: file.id, title: file.name } }

async function saveRename(file) {
  const title = renaming.value.title.trim()
  if (!title) return
  try {
    const updated = await renameEventFile(props.eventId, file.id, title)
    files.value = files.value.map((f) => (f.id === file.id ? updated : f))
    renaming.value = null
  } catch (e) {
    error.value = e?.response?.data?.message || 'Could not rename the document.'
  }
}

async function remove(file) {
  const ok = await askConfirm({
    title: `Remove “${file.name}”?`,
    message: 'Workers will not see it any more.',
    confirmLabel: 'Yes, remove it',
  })
  if (!ok) return
  try {
    await deleteEventFile(props.eventId, file.id)
    files.value = files.value.filter((f) => f.id !== file.id)
  } catch (e) {
    error.value = e?.response?.data?.message || 'Could not remove the file.'
  }
}

const open = (file) => (file.is_image || file.mime === 'application/pdf' ? viewEventFile(props.eventId, file) : downloadEventFile(props.eventId, file))

onMounted(load)
</script>

<template>
  <section class="files">
    <div class="files-head">
      <h2 class="section-title">Documents</h2>
    </div>
    <p class="note">Route plan, parking info, instructions — as many as you need, each with its own name. Workers see them in the job once their place on the event is confirmed; people who only applied do not.</p>

    <div class="new">
      <DocumentRows v-model="drafts" />
      <button v-if="ready.length" type="button" class="upload" :disabled="busy" @click="uploadDrafts">
        {{ busy ? 'Uploading…' : `Save ${ready.length} ${ready.length === 1 ? 'document' : 'documents'}` }}
      </button>
    </div>

    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <p v-if="loading" class="note">Loading…</p>
    <ul v-else-if="files.length" class="list">
      <li v-for="file in files" :key="file.id" class="row">
        <template v-if="renaming?.id === file.id">
          <input v-model="renaming.title" type="text" maxlength="120" class="title-input" @keydown.enter="saveRename(file)" @keydown.esc="renaming = null" />
          <button type="button" class="download" @click="saveRename(file)">Save</button>
          <button type="button" class="remove" @click="renaming = null">Cancel</button>
        </template>
        <template v-else>
          <button type="button" class="name" @click="open(file)">{{ file.is_image ? '🖼' : '📄' }} {{ file.name }}</button>
          <span class="size">{{ size(file.size) }}</span>
          <button type="button" class="download" @click="startRename(file)">Rename</button>
          <button type="button" class="download" @click="downloadEventFile(eventId, file)">Download</button>
          <button type="button" class="remove" @click="remove(file)">Remove</button>
        </template>
      </li>
    </ul>
    <p v-else class="note">No documents yet. PDF, photos, Word or Excel, up to 10 MB each.</p>
  </section>
</template>

<style scoped>
.files {
  margin: 1.5rem 0;
  padding: 1rem 1.25rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 10px;
}

.files-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
}

.section-title {
  margin: 0;
  font-size: 1.05rem;
}

.add {
  padding: 0.4rem 0.9rem;
  background: #fff;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  cursor: pointer;
}

.hidden {
  display: none;
}

.note {
  margin: 0.4rem 0 0;
  font-size: 0.85rem;
  color: var(--color-slate);
}

.error {
  margin: 0.6rem 0 0;
  font-size: 0.85rem;
  color: var(--color-danger);
}

.list {
  list-style: none;
  margin: 0.8rem 0 0;
  padding: 0;
}

.row {
  display: flex;
  align-items: center;
  gap: 1rem;
  padding: 0.5rem 0;
  border-top: 1px solid var(--color-line);
}

.name {
  flex: 1;
  min-width: 0;
  padding: 0;
  background: none;
  border: none;
  font: inherit;
  font-weight: 600;
  text-align: left;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}

.size {
  font-size: 0.8rem;
  color: var(--color-slate);
}

.download,
.remove {
  padding: 0;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.82rem;
  font-weight: 600;
  cursor: pointer;
}

.download {
  color: var(--color-amber-dark);
}

.remove {
  color: var(--color-danger);
}
.new {
  margin-top: 0.8rem;
}

.title-input {
  flex: 1;
  min-width: 0;
  padding: 0.4rem 0.6rem;
  font: inherit;
  font-size: 0.9rem;
  border: 1px solid var(--color-line);
  border-radius: 8px;
  background: #fff;
}

.upload {
  margin-top: 0.6rem;
  padding: 0.5rem 1.1rem;
  background: var(--color-amber);
  border: none;
  border-radius: 8px;
  font: inherit;
  font-size: 0.88rem;
  font-weight: 700;
  cursor: pointer;
}

.upload:disabled {
  opacity: 0.6;
  cursor: default;
}
</style>
