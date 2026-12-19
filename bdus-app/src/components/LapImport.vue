<template>
  <div class="lap-import">
    <div class="lap-row">
      <label>{{ t('table') }}</label>
      <ASelect v-model:value="tb" :options="tables.map(x => ({ value: x.name, label: x.label }))" class="lap-input" />
    </div>

    <div class="lap-row">
      <label>{{ t('lap_file') }}</label>
      <input type="file" accept=".zip,.json" :disabled="busy" @change="onFile" />
      <small class="lap-hint">{{ t('lap_file_hint') }}</small>
      <AProgress v-if="progress !== null && progress < 100" :percent="progress" />
    </div>

    <template v-if="tempId">
      <div v-if="databases.length > 1" class="lap-row">
        <label>{{ t('lap_database') }}</label>
        <ASelect v-model:value="database" :options="databases.map(d => ({ value: d, label: d }))" class="lap-input" />
      </div>
      <div class="lap-row">
        <label>{{ t('lap_source') }}</label>
        <AInput v-model:value="source" class="lap-input" :placeholder="t('lap_source_hint')" />
      </div>
    </template>

    <div class="lap-actions">
      <AButton :loading="busy" :disabled="!tb || !tempId || (imported && databases.length < 2)" @click="send('preview')">{{ t('preview') }}</AButton>
      <AButton type="primary" :loading="busy" :disabled="!previewed" @click="send('import')">{{ t('import_run') }}</AButton>
    </div>

    <AAlert v-if="error" type="error" :message="error" show-icon />

    <template v-if="result">
      <AAlert v-if="imported" type="success" :message="t('lap_imported')" show-icon />
      <div class="lap-counts">
        <ATag v-for="(n, key) in result.counts" :key="key">{{ t('lap_count_' + key) }}: {{ n }}</ATag>
      </div>
      <AAlert
        v-if="result.missing_files.length"
        type="warning" show-icon
        :message="t('lap_missing_files', result.missing_files.length)"
        :description="result.missing_files.slice(0, 20).join(', ')"
      />

      <div v-if="excluded.length">
        <AButton size="small" @click="downloadCsv(excluded)">{{ t('lap_download_excluded', excluded.length) }}</AButton>
      </div>

      <ASegmented v-model:value="filter" :options="filterOptions" />
      <ATable :columns="columns" :data-source="rows" row-key="key" size="small" :pagination="{ pageSize: 25, showSizeChanger: false }">
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'status'">{{ t('lap_count_' + record.status) }}</template>
          <template v-else-if="column.key === 'match'">
            {{ record.match ? t('lap_count_' + record.match) : '' }}
            <ATag v-if="record.duplicate_id" color="orange">{{ t('lap_count_duplicate_id') }}</ATag>
            <ATag v-if="record.id_differs" color="orange">{{ t('lap_count_id_differs') }}</ATag>
            <ATag v-if="record.replaces" color="blue">{{ t('lap_replaces', record.replaces.map(r => r.created).join(', ')) }}</ATag>
            <ATag v-if="record.replaced_by" color="default">{{ t('lap_replaced_by', record.replaced_by.created) }}</ATag>
            <ATag v-if="record.replaces_other_record" color="orange">{{ t('lap_replaces_other_record') }}</ATag>
            <div v-if="record.suggestions?.length" class="lap-hint">{{ t('lap_suggestions') }}: {{ record.suggestions.join(', ') }}</div>
          </template>
          <template v-else-if="column.key === 'action' && unattached(record) && !imported">
            <ASelect
              :value="action(record)" :options="actionOptions(record)" class="lap-action"
              @change="v => setAction(record, v)"
            />
            <AInputNumber
              v-if="action(record) === 'record'"
              :min="1" :placeholder="t('lap_record_id')"
              :value="decisions[record.uid]?.record_id"
              @change="v => (decisions[record.uid] = { record_id: v })"
            />
          </template>
        </template>
      </ATable>
    </template>

    <template v-if="tb">
      <div class="lap-pending-title">
        <strong>{{ t('lap_pending', pending.length) }}</strong>
        <AButton size="small" :disabled="!pending.length" :loading="busy" @click="attach(null)">{{ t('lap_attach_matching') }}</AButton>
        <AButton size="small" :disabled="!pending.length" @click="downloadCsv(pendingExcluded)">
          {{ t('lap_download_excluded', pending.length) }}
        </AButton>
      </div>
      <ATable
        v-if="pending.length"
        :columns="pendingColumns" :data-source="pending" row-key="uid" size="small"
        :pagination="{ pageSize: 10, showSizeChanger: false }"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'suggestions'">{{ record.suggestions.join(', ') }}</template>
          <template v-else-if="column.key === 'action'">
            <AButton v-if="record.lap_id" size="small" :disabled="busy" @click="attach({ [record.uid]: { create: true } })">
              {{ t('lap_create_record') }}
            </AButton>
          </template>
        </template>
      </ATable>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import {
  Alert as AAlert, Button as AButton, Input as AInput, InputNumber as AInputNumber, Progress as AProgress,
  Segmented as ASegmented, Select as ASelect, Table as ATable, Tag as ATag,
} from 'ant-design-vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'

const props = defineProps({ tables: { type: Array, required: true } })
const { t } = useI18n()

const tb        = ref(props.tables.length === 1 ? props.tables[0].name : null)
const tempId  = ref(null)
const databases = ref([])
const database  = ref('')
const source    = ref('')
const progress  = ref(null)
const busy      = ref(false)
const error     = ref(null)
const result    = ref(null)
const previewed = ref(false)
const imported  = ref(false)
const decisions = ref({})
const filter    = ref('all')
const pending   = ref([])

function forget() {
  result.value = null
  previewed.value = imported.value = false
  decisions.value = {}
  error.value = null
}

function fail(res) {
  error.value = res.detail ? `${t(res.code)} — ${res.detail}` : t(res.code)
}

async function run(action) {
  busy.value = true
  error.value = null
  try {
    await action()
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

function onFile(event) {
  const file = event.target.files[0]
  tempId.value = null
  forget()
  if (!file) return
  run(async () => {
    progress.value = 0
    const up = await api.uploadChunked(file, done => {
      progress.value = Math.round((done / file.size) * 100)
    })
    if (up.status !== 'success') return fail(up)
    const res = await api.post('/api/lap/open', { upload_id: up.upload_id })
    if (res.status !== 'success') return fail(res)
    databases.value = res.databases
    database.value  = res.databases[0] ?? ''
    source.value    = (database.value || file.name).replace(/^.*\//, '').replace(/\.(json|zip)$/i, '')
    tempId.value    = res.temp_id
  })
}

function send(step) {
  run(async () => {
    const res = await api.post(`/api/lap/${tb.value}/${step}`, {
      temp_id:   tempId.value,
      database:  database.value,
      source:    source.value,
      decisions: decisions.value,
    })
    if (res.status !== 'success') return fail(res)
    result.value    = res
    previewed.value = step === 'preview'
    imported.value  = step === 'import'
    if (step === 'import') await loadPending()
  })
}

async function loadPending() {
  pending.value = []
  if (!tb.value) return
  const res = await api.get(`/api/lap/${tb.value}/pending`)
  if (res.status === 'success') pending.value = res.items
}

function attach(which) {
  run(async () => {
    const res = await api.post(`/api/lap/${tb.value}/attach`, which ? { decisions: which } : {})
    if (res.status !== 'success') return fail(res)
    await loadPending()
  })
}

watch(tb, () => { forget(); run(loadPending) }, { immediate: true })
watch([database, tempId], forget)

// ── Preview table ────────────────────────────────────────────────────────
const unattached = (r) => ['no_record', 'no_id', 'ambiguous', 'chosen', 'create'].includes(r.match)
const action = (r) => {
  const d = decisions.value[r.uid]
  if (!d) return 'wait'
  return d.skip ? 'skip' : d.create ? 'create' : 'record'
}
const actionOptions = (r) => ['wait', ...(r.match === 'no_record' ? ['create'] : []), 'record', 'skip']
  .map(v => ({ value: v, label: t('lap_action_' + v) }))

function setAction(r, v) {
  if (v === 'wait') delete decisions.value[r.uid]
  else decisions.value[r.uid] = v === 'create' ? { create: true } : v === 'skip' ? { skip: true } : { record_id: null }
}

const rows = computed(() => (result.value?.items ?? [])
  .map((item, i) => ({ ...item, key: `${item.uid}-${i}` }))
  .filter(r => filter.value === 'all'
    || (filter.value === 'unmatched' && unattached(r))
    || (filter.value === 'duplicate_id' && r.duplicate_id)
    || (filter.value === 'redraw' && (r.replaces || r.replaced_by))
    || (filter.value === 'changed' && ['new', 'updated', 'completed'].includes(r.status))))

const filterOptions = computed(() => ['all', 'changed', 'unmatched', 'duplicate_id', ...(result.value?.counts?.redraw || result.value?.counts?.superseded ? ['redraw'] : [])]
  .map(v => ({ value: v, label: t(v === 'duplicate_id' ? 'lap_count_duplicate_id' : v === 'redraw' ? 'lap_count_redraw' : 'lap_filter_' + v) })))

const columns = computed(() => [
  { title: t('lap_id'),     dataIndex: 'lap_id', key: 'lap_id' },
  { title: t('lap_status'), key: 'status' },
  { title: t('lap_record'), key: 'match' },
  { title: t('lap_photos'), dataIndex: 'photos', key: 'photos', width: 90 },
  { title: '',              key: 'action', width: 280 },
])

// ── Report of what stayed out, to be corrected in the LAP ───────────────
const excluded = computed(() => (result.value?.items ?? [])
  .filter(r => ['empty', 'skipped'].includes(r.status) || ['no_record', 'no_id', 'ambiguous'].includes(r.match) || r.id_differs || r.replaced_by)
  .map(r => ({
    ...r,
    reason: t('lap_count_' + (['empty', 'skipped'].includes(r.status) ? r.status : r.id_differs ? 'id_differs' : r.replaced_by ? 'superseded' : r.match)),
    source: source.value,
  })))
const pendingExcluded = computed(() => pending.value
  .map(r => ({ ...r, reason: t('lap_count_' + (r.lap_id ? 'no_record' : 'no_id')) })))

function downloadCsv(items) {
  // A leading =, +, - or @ would be read as a formula by a spreadsheet.
  const cell = (v) => `"${String(v ?? '').replace(/^([=+\-@])/, "'$1").replaceAll('"', '""')}"`
  const rows = [
    [t('lap_id'), t('lap_reason'), t('lap_drawn_on'), t('lap_source'), t('lap_suggestions')],
    ...items.map(r => [r.lap_id, r.reason, r.created, r.source, (r.suggestions ?? []).join(' | ')]),
  ]
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob(['\ufeff' + rows.map(r => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv' }))
  link.download = `lap-excluded-${tb.value}.csv`
  link.click()
  URL.revokeObjectURL(link.href)
}

const pendingColumns = computed(() => [
  { title: t('lap_id'),     dataIndex: 'lap_id', key: 'lap_id' },
  { title: t('lap_source'), dataIndex: 'source', key: 'source' },
  { title: t('lap_suggestions'), key: 'suggestions' },
  { title: '',              key: 'action', width: 160 },
])
</script>

<style scoped>
.lap-import        { display: flex; flex-direction: column; gap: .75rem; }
.lap-row           { display: flex; flex-direction: column; gap: .25rem; max-width: 32rem; }
.lap-input         { width: 100%; }
.lap-hint          { opacity: .7; }
.lap-actions       { display: flex; gap: .5rem; }
.lap-counts        { display: flex; flex-wrap: wrap; gap: .25rem; }
.lap-action        { width: 11rem; margin-right: .5rem; }
.lap-pending-title { display: flex; gap: .75rem; align-items: center; margin-top: 1rem; }
</style>
