<template>
  <AppLayout>
    <div class="home-page">

      <div class="page-header">
        <h2>{{ t('dashboard') }}</h2>
        <div class="header-actions">
          <template v-if="editMode">
            <ASegmented v-if="isAdmin" v-model:value="editScope" :options="scopeOptions" @change="onScopeChange" />
            <ASelect
              v-if="isAdmin && editScope === 'group'"
              v-model:value="groupId"
              :options="groupOptions"
              :placeholder="t('block_pick_group')"
              style="min-width: 12rem"
              @change="loadScope"
            />
            <AButton type="primary" :disabled="editScope === 'group' && !groupId" @click="openEditor(null)">
              <template #icon><PlusOutlined /></template>{{ t('block_add') }}
            </AButton>
            <AButton @click="stopEdit">{{ t('done') }}</AButton>
          </template>
          <AButton v-else @click="startEdit">
            <template #icon><EditOutlined /></template>{{ t('block_customise') }}
          </AButton>
        </div>
      </div>

      <AAlert v-if="editMode && editScope !== 'user'" type="info" show-icon class="scope-note"
        :message="t(editScope === 'project' ? 'block_scope_project_note' : 'block_scope_group_note')" />

      <ASpin v-if="loading" />
      <div v-else class="dash-grid">
        <DashboardBlock
          v-for="(b, i) in shown"
          :key="b.id + ':' + version"
          :block="b"
          :edit-mode="editMode"
          :allow-hide="editScope === 'user'"
          :can-move-up="canMove(b, i, -1)"
          :can-move-down="canMove(b, i, 1)"
          @move="d => move(b, d)"
          @hide="hide(b)"
          @edit="openEditor(b)"
          @remove="remove(b)"
        />
      </div>

      <div v-if="editMode && editScope === 'user' && dash.hidden_blocks?.length" class="hidden-blocks">
        <div class="dash-muted">{{ t('block_hidden_list') }}</div>
        <ATag v-for="b in dash.hidden_blocks" :key="b.id" class="hidden-chip" @click="unhide(b)">
          <EyeOutlined /> {{ blockLabel(b) }}
        </ATag>
      </div>

      <div v-if="!loading && !shown.length" class="dash-muted">{{ t('block_none') }}</div>

      <BlockEditor
        :open="editorOpen"
        :block="editing"
        :scope="editScope"
        :owner-id="editScope === 'group' ? groupId : null"
        :limits="{ rows: 20 }"
        @close="editorOpen = false"
        @saved="onSaved"
      />
    </div>
  </AppLayout>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { EditOutlined, PlusOutlined, EyeOutlined } from '@ant-design/icons-vue'
import { Button as AButton, Segmented as ASegmented, Select as ASelect, Spin as ASpin, Tag as ATag, Alert as AAlert, Modal } from 'ant-design-vue'
import AppLayout from '@/components/AppLayout.vue'
import DashboardBlock from '@/components/dashboard/DashboardBlock.vue'
import BlockEditor from '@/components/dashboard/BlockEditor.vue'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'
import { api } from '@/api'
import { useToast } from '@/composables/useNotify'
import { useTables } from '@/composables/useTables'
import { moveId } from '@/utils/dashboard'

const auth = useAuthStore()
const { t } = useI18n()
const toast = useToast()
const { loadTables } = useTables()

const dash = ref({ blocks: [], hidden: [], order: [], hidden_blocks: [], defaults: true })
const scopeBlocks = ref([])          // the blocks of the project/group being edited
const loading = ref(true)
const version = ref(0)               // bumped to make every block reload its data
const editMode = ref(false)
const editScope = ref('user')
const groupId = ref(null)
const groups = ref([])
const editorOpen = ref(false)
const editing = ref(null)

const isAdmin = computed(() => (auth.user?.privilege_value ?? 99) <= 10)
const scopeOptions = computed(() => [
  { value: 'user', label: t('block_scope_mine') },
  { value: 'project', label: t('block_scope_project') },
  { value: 'group', label: t('block_scope_group') },
])
const groupOptions = computed(() => groups.value.map(g => ({ value: g.id, label: g.name })))
const shown = computed(() => (editMode.value && editScope.value !== 'user' ? scopeBlocks.value : dash.value.blocks))

function blockLabel(b) {
  return b.config?.title || t('block_type_' + b.type)
}

async function loadDash() {
  const res = await api.get('/api/dashboard')
  if (res.status === 'success') dash.value = res
  version.value++
}

async function loadScope() {
  if (editScope.value === 'user') return
  if (editScope.value === 'group' && !groupId.value) { scopeBlocks.value = []; return }
  const q = `scope=${editScope.value}` + (editScope.value === 'group' ? `&owner_id=${groupId.value}` : '')
  const res = await api.get(`/api/dashboard/blocks?${q}`)
  scopeBlocks.value = res.status === 'success' ? res.blocks.map(b => ({ ...b, editable: true })) : []
  version.value++
}

async function startEdit() {
  editMode.value = true
  editScope.value = 'user'
  if (isAdmin.value && !groups.value.length) {
    const g = await api.get('/api/groups').catch(() => null)
    groups.value = g?.groups ?? []
  }
}
async function stopEdit() {
  editMode.value = false
  editScope.value = 'user'
  await loadDash()
}

async function onScopeChange() {
  if (editScope.value === 'project' && dash.value.defaults) {
    // the generated default dashboard becomes real rows the first time it is edited
    const res = await api.post('/api/dashboard/materialise')
    if (res.status !== 'success') return fail(res)
  }
  await loadScope()
}

function openEditor(b) {
  editing.value = b
  editorOpen.value = true
}
async function onSaved() {
  editorOpen.value = false
  toast.add({ severity: 'success', summary: t('save'), life: 2000 })
  if (editScope.value === 'user') await loadDash()
  else { await loadScope(); dash.value.defaults = false }
}

function remove(b) {
  Modal.confirm({
    title: t('block_confirm_delete'),
    okText: t('delete'),
    okType: 'danger',
    cancelText: t('cancel'),
    async onOk() {
      const res = await api.delete(`/api/dashboard/blocks/${b.id}`)
      if (res.status !== 'success') return fail(res)
      if (editScope.value === 'user') await loadDash()
      else await loadScope()
    },
  })
}

function fail(res) {
  toast.add({ severity: 'error', summary: t('error'), detail: t(res?.code ?? 'generic_error'), life: 4000 })
}

// ── Order ─────────────────────────────────────────────────────────────────────
function canMove(b, i, delta) {
  if (!editMode.value || b.default) return false
  if (editScope.value === 'user' && b.lock_mode === 'locked') return false
  const j = i + delta
  const other = shown.value[j]
  return !!other && !other.default && !(editScope.value === 'user' && other.lock_mode === 'locked')
}

async function move(b, delta) {
  const ids = moveId(shown.value.map(x => x.id), b.id, delta)
  if (editScope.value === 'user') {
    const order = ids.filter(id => typeof id === 'number' && shown.value.find(x => x.id === id)?.lock_mode !== 'locked')
    const res = await api.put('/api/dashboard/mine', { hidden: dash.value.hidden, order })
    if (res.status !== 'success') return fail(res)
    await loadDash()
  } else {
    const res = await api.put('/api/dashboard/order', { scope: editScope.value, owner_id: groupId.value, ids })
    if (res.status !== 'success') return fail(res)
    await loadScope()
  }
}

async function hide(b) {
  const res = await api.put('/api/dashboard/mine', { hidden: [...dash.value.hidden, b.id], order: dash.value.order })
  if (res.status !== 'success') return fail(res)
  await loadDash()
}
async function unhide(b) {
  const res = await api.put('/api/dashboard/mine', { hidden: dash.value.hidden.filter(id => id !== b.id), order: dash.value.order })
  if (res.status !== 'success') return fail(res)
  await loadDash()
}

onMounted(async () => {
  await Promise.allSettled([loadTables(), loadDash()])
  loading.value = false
})
</script>

<style scoped>
.home-page { padding: 2rem; overflow-y: auto; height: 100%; }
.page-header { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: .75rem; margin-bottom: 1.25rem; }
.page-header h2 { font-size: 1.25rem; font-weight: 600; margin: 0; }
.header-actions { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; }
.scope-note { margin-bottom: 1rem; }
.dash-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 1.2rem; }
.dash-muted { color: var(--p-text-muted-color); font-size: .85rem; }
.hidden-blocks { margin-top: 1.5rem; display: flex; flex-wrap: wrap; gap: .4rem; align-items: center; }
.hidden-chip { cursor: pointer; }
</style>
