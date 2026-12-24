<template>
  <div class="dash-block" :class="[`dash-block--${block.type}`, { 'dash-block--edit': editMode }]">
    <div v-if="editMode" class="dash-block-bar">
      <span class="dash-block-kind">{{ t('block_type_' + block.type) }}</span>
      <ATag v-if="block.scope !== 'user'" :color="block.scope === 'project' ? 'blue' : 'purple'">
        {{ t('block_scope_' + block.scope) }}
      </ATag>
      <ATag v-if="block.lock_mode === 'locked'" color="orange">{{ t('block_locked') }}</ATag>
      <ATag v-if="block.slow" color="red">{{ t('block_slow') }}</ATag>
      <span class="dash-block-actions">
      <AButton size="small" type="text" :disabled="!canMoveUp" :title="t('move_up')" @click="$emit('move', -1)"><template #icon><ArrowUpOutlined /></template></AButton>
      <AButton size="small" type="text" :disabled="!canMoveDown" :title="t('move_down')" @click="$emit('move', 1)"><template #icon><ArrowDownOutlined /></template></AButton>
      <AButton v-if="canEdit" size="small" type="text" :title="t('edit')" @click="$emit('edit')"><template #icon><EditOutlined /></template></AButton>
      <AButton v-if="canEdit" size="small" type="text" danger :title="t('delete')" @click="$emit('remove')"><template #icon><DeleteOutlined /></template></AButton>
      <AButton v-if="allowHide && !block.default && block.scope !== 'user' && block.lock_mode !== 'locked'" size="small" type="text" :title="t('block_hide')" @click="$emit('hide')"><template #icon><EyeInvisibleOutlined /></template></AButton>
      </span>
    </div>

    <!-- text -->
    <div v-if="block.type === 'text'">
      <div v-if="block.config.markdown" class="dash-md" v-html="rendered" />
      <div v-else-if="editMode" class="dash-muted"><InfoCircleOutlined /> {{ t('welcome_empty_hint') }}</div>
    </div>

    <!-- link -->
    <div v-else-if="block.type === 'link'" class="dash-link" @click="openLink">
      <component :is="linkIcon" class="dash-link-icon" />
      <div class="dash-link-text">
        <div class="dash-title">{{ linkTitle }}</div>
        <div v-if="linkDesc" class="dash-muted">{{ linkDesc }}</div>
      </div>
      <ArrowRightOutlined />
    </div>

    <!-- data blocks -->
    <div v-else>
      <ASpin v-if="loading" size="small" />
      <div v-else-if="!data?.available" class="dash-muted">
        <WarningOutlined /> {{ t('block_unavailable') }}
      </div>

      <template v-else-if="block.type === 'query_count'">
        <div class="dash-title">{{ title || data.name }}</div>
        <a class="dash-count" :class="`dash-count--${data.level}`" @click.prevent="openQuery">{{ data.count }}</a>
        <div class="dash-muted">{{ data.tb_label }}</div>
      </template>

      <template v-else-if="block.type === 'query_list'">
        <div class="dash-title"><a @click.prevent="openQuery">{{ title || data.name }}</a>
          <span class="dash-muted"> · {{ data.tb_label }} ({{ data.total }})</span></div>
        <table v-if="data.rows.length" class="dash-table">
          <thead><tr><th v-for="c in data.columns" :key="c.name">{{ c.label }}</th></tr></thead>
          <tbody>
            <tr v-for="r in data.rows" :key="r.id" @click="openRecord(r.id)">
              <td v-for="c in data.columns" :key="c.name">{{ cell(r, c.name) }}</td>
            </tr>
          </tbody>
        </table>
        <div v-else class="dash-muted">{{ t('block_no_rows') }}</div>
      </template>

      <template v-else-if="block.type === 'chart'">
        <div class="dash-title">{{ title || data.name }}</div>
        <div v-if="chartResult" class="dash-chart">
          <ChartResult :result="chartResult" :style="data.definition?.style ?? {}" />
        </div>
        <div v-else-if="chartError" class="dash-muted"><WarningOutlined /> {{ t('block_unavailable') }}</div>
      </template>

      <template v-else-if="block.type === 'recent_activity'">
        <div class="dash-title">{{ title || t('block_type_recent_activity') }}</div>
        <ul v-if="data.rows.length" class="dash-activity">
          <li v-for="r in data.rows" :key="r.id">
            <a @click.prevent="openRecord(r.rowid, r.tb)">{{ r.tb_label }} #{{ r.rowid }}</a>
            <span class="dash-muted"> · {{ authorLabel(t, r.user, r.user_is_key) }} · {{ formatTime(r.time) }}</span>
          </li>
        </ul>
        <div v-else class="dash-muted">{{ t('block_no_rows') }}</div>
      </template>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { marked } from 'marked'
import { Tag as ATag, Button as AButton, Spin as ASpin } from 'ant-design-vue'
import {
  ArrowUpOutlined, ArrowDownOutlined, ArrowRightOutlined, EditOutlined, DeleteOutlined,
  EyeInvisibleOutlined, InfoCircleOutlined, WarningOutlined, PlusOutlined,
} from '@ant-design/icons-vue'
import ChartResult from '@/components/ChartResult.vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'
import { authorLabel } from '@/utils/author'
import { resolveIcon } from '@/utils/icons'
import { MODULES, blockTitle, savedSearchRoute } from '@/utils/dashboard'

const props = defineProps({
  block:        { type: Object, required: true },
  editMode:     { type: Boolean, default: false },
  allowHide:    { type: Boolean, default: true },   // false when editing the project/group blocks themselves
  canMoveUp:    { type: Boolean, default: false },
  canMoveDown:  { type: Boolean, default: false },
})
defineEmits(['edit', 'remove', 'move', 'hide'])

const { t } = useI18n()
const route  = useRoute()
const router = useRouter()
const app = computed(() => route.params.app)

const data = ref(null)
const loading = ref(false)
const chartResult = ref(null)
const chartError = ref(false)

const title = computed(() => blockTitle(props.block))
// In "My dashboard" (allowHide) only one's own blocks are edited: project and group blocks, which
// everybody sees, are changed from their own tab.
const canEdit = computed(() => props.block.editable && !props.block.default
  && (!props.allowHide || props.block.scope === 'user'))
const rendered = computed(() => marked.parse(props.block.config.markdown || ''))

const mod = computed(() => MODULES[props.block.config.module])
const linkIcon = computed(() => resolveIcon(props.block.config.new_record_tb ? 'pi-plus' : mod.value?.icon) ?? PlusOutlined)
const linkTitle = computed(() =>
  title.value
  ?? (props.block.config.new_record_tb ? `${t('new_record')}: ${props.block.config.new_record_tb}` : t(mod.value?.labelKey ?? 'open')))
const linkDesc = computed(() => (mod.value ? t(mod.value.descKey) : ''))

function openLink() {
  if (props.block.config.new_record_tb) router.push(`/${app.value}/record/${props.block.config.new_record_tb}/new`)
  else if (mod.value) router.push(`/${app.value}/${mod.value.path}`)
}

function openQuery() {
  const q = data.value
  if (!q?.tb) return
  // The saved payload is not part of the block data: go to the Data view on the table, then the query is one click away.
  router.push(q.search ? savedSearchRoute(app.value, q.tb, q.search) : { path: `/${app.value}/data`, query: { tb: q.tb } })
}
function openRecord(id, tb) {
  router.push(`/${app.value}/record/${tb ?? data.value.tb}/${id}`)
}
function cell(r, name) {
  const v = r['@' + name] ?? r[name]
  return v === null || v === undefined ? '' : String(v)
}
function formatTime(ts) {
  return ts ? new Date(ts * 1000).toLocaleString() : ''
}

async function load() {
  // generated default blocks (string ids) and static types have no data to fetch
  if (typeof props.block.id !== 'number' || ['text', 'link'].includes(props.block.type)) return
  loading.value = true
  try {
    const res = await api.get(`/api/dashboard/blocks/${props.block.id}/data`)
    data.value = res.status === 'success' ? res : { available: false }
    if (props.block.type === 'chart' && data.value.available) {
      try {
        const r = await api.post('/api/chart/data', { definition: data.value.definition })
        if (r.status === 'success') chartResult.value = r
        else chartError.value = true
      } catch { chartError.value = true }
    }
  } catch {
    data.value = { available: false }
  } finally {
    loading.value = false
  }
}
onMounted(load)
defineExpose({ reload: load })
</script>

<style scoped>
.dash-block {
  background: var(--p-surface-card);
  border: 1px solid var(--p-surface-border);
  border-radius: var(--p-border-radius-lg);
  padding: 1rem 1.25rem;
  min-width: 0;
}
.dash-block--text, .dash-block--chart, .dash-block--query_list, .dash-block--recent_activity { grid-column: 1 / -1; }
.dash-block--edit { outline: 1px dashed var(--p-surface-border); }
.dash-block-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem; margin-bottom: .6rem; }
.dash-block-actions { margin-left: auto; display: inline-flex; }
.dash-block-kind { white-space: nowrap; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; color: var(--p-text-muted-color); }
.dash-title { font-weight: 600; margin-bottom: .35rem; }
/* the chart fills its parent (maintainAspectRatio: false): without a height a pie takes the whole width */
.dash-chart { position: relative; height: 320px; }
.dash-muted { color: var(--p-text-muted-color); font-size: .85rem; }
.dash-md { line-height: 1.7; }
.dash-md :deep(p) { margin: .4rem 0; }
.dash-md :deep(a) { color: var(--p-primary-color); }
.dash-link { display: flex; align-items: center; gap: .9rem; cursor: pointer; }
.dash-link:hover .dash-title { color: var(--p-primary-color); }
.dash-link-icon { font-size: 1.6rem; color: var(--p-primary-color); }
.dash-link-text { flex: 1; min-width: 0; }
.dash-count { display: block; font-size: 2.4rem; font-weight: 600; line-height: 1.1; cursor: pointer; }
.dash-count--warn { color: #d48806; }
.dash-count--danger { color: #cf1322; }
.dash-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
.dash-table th { text-align: left; color: var(--p-text-muted-color); font-weight: 500; padding: .25rem .5rem; border-bottom: 1px solid var(--p-surface-border); }
.dash-table td { padding: .3rem .5rem; border-bottom: 1px solid var(--p-surface-border); max-width: 22rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dash-table tbody tr { cursor: pointer; }
.dash-table tbody tr:hover { background: var(--p-highlight-background); }
.dash-activity { list-style: none; padding: 0; margin: 0; }
.dash-activity li { padding: .2rem 0; }
</style>
