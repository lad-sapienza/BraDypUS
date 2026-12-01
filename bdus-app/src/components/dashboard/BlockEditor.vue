<template>
  <AModal
    :open="open"
    :title="block ? t('block_edit') : t('block_add')"
    :ok-text="t('save')"
    :cancel-text="t('cancel')"
    :confirm-loading="saving"
    @ok="save"
    @cancel="$emit('close')"
  >
    <AForm layout="vertical">
      <AFormItem v-if="!block" :label="t('block_kind')">
        <ASelect v-model:value="type" :options="typeOptions" />
      </AFormItem>

      <AFormItem :label="t('block_title')">
        <AInput v-model:value="cfg.title" :maxlength="100" />
      </AFormItem>

      <template v-if="type === 'text'">
        <AFormItem :label="t('text')">
          <AInput.TextArea v-model:value="cfg.markdown" :rows="7" class="mono" />
          <div class="hint">{{ t('welcome_md_hint') }}</div>
        </AFormItem>
      </template>

      <template v-else-if="type === 'link'">
        <AFormItem :label="t('block_link_target')">
          <ASelect v-model:value="linkTarget" :options="linkOptions" />
        </AFormItem>
      </template>

      <template v-else-if="type === 'query_count' || type === 'query_list'">
        <AFormItem :label="t('block_saved_query')">
          <ASelect v-model:value="cfg.query_id" :options="queryOptions" show-search option-filter-prop="label" />
        </AFormItem>
        <AFormItem v-if="type === 'query_list'" :label="t('block_rows')">
          <AInputNumber v-model:value="cfg.limit" :min="1" :max="limits.rows" />
        </AFormItem>
        <template v-else>
          <AFormItem :label="t('block_warn_above')"><AInputNumber v-model:value="warn" /></AFormItem>
          <AFormItem :label="t('block_danger_above')"><AInputNumber v-model:value="danger" /></AFormItem>
        </template>
      </template>

      <template v-else-if="type === 'chart'">
        <AFormItem :label="t('chart')">
          <ASelect v-model:value="cfg.chart_id" :options="chartOptions" show-search option-filter-prop="label" />
        </AFormItem>
      </template>

      <template v-else-if="type === 'recent_activity'">
        <AFormItem :label="t('block_activity_scope')">
          <ASelect v-model:value="cfg.scope" :options="[{ value: 'all', label: t('block_activity_all') }, { value: 'mine', label: t('block_activity_mine') }]" />
        </AFormItem>
        <AFormItem :label="t('block_rows')">
          <AInputNumber v-model:value="cfg.limit" :min="1" :max="limits.rows" />
        </AFormItem>
      </template>

      <AFormItem v-if="lockable" :label="t('block_lock_mode')">
        <ASelect v-model:value="lockMode" :options="[{ value: 'hideable', label: t('block_hideable') }, { value: 'locked', label: t('block_locked') }]" />
        <div class="hint">{{ t('block_lock_hint') }}</div>
      </AFormItem>

      <AAlert v-if="error" type="error" :message="error" show-icon />
    </AForm>
  </AModal>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue'
import { Modal as AModal, Form as AForm, Select as ASelect, Input as AInput, InputNumber as AInputNumber, Alert as AAlert } from 'ant-design-vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'
import { useTables } from '@/composables/useTables'
import { MODULES, BLOCK_TYPES } from '@/utils/dashboard'

const AFormItem = AForm.Item

const props = defineProps({
  open:    { type: Boolean, default: false },
  block:   { type: Object, default: null },        // null = a new block
  scope:   { type: String, default: 'user' },
  ownerId: { type: Number, default: null },
  limits:  { type: Object, default: () => ({ rows: 20 }) },
})
const emit = defineEmits(['close', 'saved'])

const { t } = useI18n()
const { tables } = useTables()

const type = ref('text')
const cfg = reactive({})
const warn = ref(null)
const danger = ref(null)
const linkTarget = ref('module:data')
const lockMode = ref('hideable')
const queries = ref([])
const charts = ref([])
const saving = ref(false)
const error = ref('')

const lockable = computed(() => props.scope !== 'user')
const typeOptions = computed(() => BLOCK_TYPES.map(v => ({ value: v, label: t('block_type_' + v) })))
const queryOptions = computed(() => queries.value.map(q => ({ value: q.id, label: `${q.name} (${q.tb_label})` })))
const chartOptions = computed(() => charts.value.map(c => ({ value: c.id, label: c.name })))
const linkOptions = computed(() => [
  ...Object.entries(MODULES).map(([k, m]) => ({ value: 'module:' + k, label: t(m.labelKey) })),
  ...tables.value.filter(x => x.can?.add_new !== false).map(x => ({ value: 'new:' + x.name, label: `${t('new_record')}: ${x.label}` })),
])

watch(() => props.open, async (o) => {
  if (!o) return
  error.value = ''
  Object.keys(cfg).forEach(k => delete cfg[k])
  if (props.block) {
    type.value = props.block.type
    Object.assign(cfg, JSON.parse(JSON.stringify(props.block.config)))
    lockMode.value = props.block.lock_mode ?? 'hideable'
  } else {
    type.value = 'text'
    lockMode.value = 'hideable'
  }
  warn.value = cfg.thresholds?.warn_above ?? null
  danger.value = cfg.thresholds?.danger_above ?? null
  linkTarget.value = cfg.new_record_tb ? 'new:' + cfg.new_record_tb : 'module:' + (cfg.module ?? 'data')
  const [q, c] = await Promise.allSettled([api.get('/api/saved-queries'), api.get('/api/charts')])
  queries.value = q.status === 'fulfilled' ? (q.value.queries ?? []) : []
  charts.value = c.status === 'fulfilled' ? (c.value.charts ?? []) : []
}, { immediate: true })

watch(type, (tp) => {
  if (props.block) return
  for (const k of Object.keys(cfg)) if (k !== 'title') delete cfg[k]
  if (tp === 'query_list' || tp === 'recent_activity') cfg.limit = 10
  if (tp === 'recent_activity') cfg.scope = 'all'
})

function buildConfig() {
  const c = { ...cfg }
  if (!c.title) delete c.title
  if (type.value === 'link') {
    delete c.module; delete c.new_record_tb
    const [kind, val] = linkTarget.value.split(':')
    if (kind === 'new') c.new_record_tb = val
    else c.module = val
  }
  if (type.value === 'query_count') {
    c.thresholds = {}
    if (warn.value !== null && warn.value !== '') c.thresholds.warn_above = warn.value
    if (danger.value !== null && danger.value !== '') c.thresholds.danger_above = danger.value
  }
  return c
}

async function save() {
  saving.value = true
  error.value = ''
  try {
    const config = buildConfig()
    const res = props.block
      ? await api.put(`/api/dashboard/blocks/${props.block.id}`, { config, lock_mode: lockable.value ? lockMode.value : undefined })
      : await api.post('/api/dashboard/blocks', { scope: props.scope, owner_id: props.ownerId, type: type.value, config, lock_mode: lockable.value ? lockMode.value : undefined })
    if (res.status !== 'success') { error.value = t(res.code ?? 'generic_error'); return }
    emit('saved')
  } catch (e) {
    error.value = String(e.message ?? e)
  } finally {
    saving.value = false
  }
}
</script>

<style scoped>
.hint { font-size: .8rem; color: var(--p-text-muted-color); margin-top: .25rem; }
.mono { font-family: monospace; font-size: .88rem; }
</style>
