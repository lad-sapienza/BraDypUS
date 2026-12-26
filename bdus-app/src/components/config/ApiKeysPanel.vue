<template>
  <div class="cfg-panel">
    <div class="cfg-panel-header">
      <h2><KeyOutlined /> {{ t('api_keys') }}</h2>
    </div>

    <div class="cfg-api-body">
      <p class="hint">{{ t('api_keys_hint') }}</p>

      <!-- ── Create form ──────────────────────────────────────────── -->
      <section class="cfg-section">
        <div class="cfg-section-header">
          <span>{{ t('create_api_key') }}</span>
        </div>
        <div class="create-form">
          <AInput
            v-model:value="newLabel"
            :placeholder="t('api_key_label')"
            style="flex: 1; min-width: 200px"
            @keydown.enter="createKey"
          />
          <!-- A key may belong to a user: then level and groups are theirs -->
          <ASelect
            v-model:value="newUser"
            :options="userOptions"
            show-search
            allow-clear
            option-filter-prop="label"
            :placeholder="t('api_key_user_optional')"
            style="min-width: 14rem"
          />
          <ACheckbox v-if="newUser" v-model:checked="newReadOnly">{{ t('api_key_read_only') }}</ACheckbox>
          <ASelect
            v-if="!newUser"
            v-model:value="newPrivilege"
            :options="privilegeOptions"
            :placeholder="t('privilege')"
            style="min-width: 12rem"
            @change="onPrivilegeChange"
          />
          <!-- A group scopes the key to tables and rows; level Enter has nothing without one -->
          <ASelect
            v-if="!newUser && newPrivilege !== PRIV_ADMIN"
            v-model:value="newGroup"
            :options="groupOptions"
            show-search
            option-filter-prop="label"
            :placeholder="newPrivilege === PRIV_ENTER ? t('grp_key_group_required') : t('grp_key_group_optional')"
            :allow-clear="newPrivilege !== PRIV_ENTER"
            style="min-width: 14rem"
          />
          <small v-if="!newUser && isDataLevel(newPrivilege)" class="hint">{{ t('grp_key_level_deprecated_hint') }}</small>
          <AButton :loading="creating" :disabled="!newUser && newPrivilege === PRIV_ENTER && !newGroup" @click="createKey">
            <template #icon><PlusOutlined /></template>
            {{ t('create_api_key') }}
          </AButton>
        </div>

        <template v-if="newUser">
          <p class="hint">{{ t('api_key_user_hint') }}</p>
          <AAlert v-if="isAdminUser(newUser)" type="warning" show-icon :message="t('api_key_admin_warning')" />
        </template>

        <!-- New key shown once after creation -->
        <AAlert v-if="newKey" type="warning" :closable="false" show-icon class="new-key-box">
          <template #message>
            <p>{{ t('api_key_copy_now') }}</p>
            <div class="key-row">
              <code class="key-code">{{ newKey }}</code>
              <AButton type="text" size="small" :title="t('copy')" @click="copyKey">
                <template #icon><CopyOutlined /></template>
              </AButton>
            </div>
          </template>
        </AAlert>
      </section>

      <!-- ── Keys table ───────────────────────────────────────────── -->
      <section class="cfg-section">
        <div class="cfg-section-header">
          <span>{{ t('api_keys') }}</span>
        </div>

        <div v-if="loading" class="cfg-loading-center">
          <LoadingOutlined spin />
        </div>

        <AAlert v-else-if="error" type="error" :message="error" :closable="false" show-icon />

        <div v-else-if="keys.length === 0" class="cfg-empty-msg-sm">
          {{ t('no_api_keys') }}
        </div>

        <ATable
          v-else
          :columns="columns"
          :dataSource="keys"
          :pagination="false"
          size="small"
          rowKey="id"
          class="keys-table"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'created_at'">{{ formatDate(record.created_at) }}</template>
            <template v-else-if="column.key === 'last_used_at'">{{ record.last_used_at ? formatDate(record.last_used_at) : '—' }}</template>
            <template v-else-if="column.key === 'user'">
              <template v-if="record.user_id">{{ record.user_name ?? `#${record.user_id}` }}</template>
              <span v-else>—</span>
            </template>
            <template v-else-if="column.key === 'privilege' && record.user_id">
              <ATag>{{ t('api_key_user_rights') }}</ATag>
              <ATag v-if="record.read_only" color="green">{{ t('api_key_read_only') }}</ATag>
            </template>
            <template v-else-if="column.key === 'privilege'">
              <ATag :color="severityToTagColor(privilegeSeverity(record.privilege))">
                {{ privilegeLabel(record.privilege) }}
              </ATag>
              <ATag v-if="record.legacy_privilege && record.privilege === PRIV_ENTER" color="blue">{{ t('lvl_moved_tag', LEVEL_GROUP[record.legacy_privilege] ?? record.legacy_privilege) }}</ATag>
            </template>
            <template v-else-if="column.key === 'group'">
              <ATag v-if="record.group_name" color="blue">{{ record.group_name }}</ATag>
              <span v-else>—</span>
            </template>
            <template v-else-if="column.key === 'is_active'">
              <ATag :color="record.is_revoked ? 'default' : record.is_disabled ? 'warning' : 'success'">
                {{ record.is_revoked ? t('revoked') : record.is_disabled ? t('disabled') : t('active') }}
              </ATag>
            </template>
            <template v-else-if="column.key === 'actions'">
              <!-- A revoked key is final: nothing but deleting it is left -->
              <template v-if="!record.is_revoked">
                <AButton
                  v-if="isDataLevel(record.privilege) && !record.group_id"
                  type="text" size="small" :title="t('lvl_move_to_group')"
                  @click="move('key', { id: record.id, name: record.label, level: record.privilege }, load)"
                ><template #icon><SwapOutlined /></template></AButton>
                <AButton
                  v-if="record.legacy_privilege && record.privilege === PRIV_ENTER"
                  type="text" size="small" :title="t('lvl_restore')"
                  @click="restore('key', { id: record.id, name: record.label, legacy: record.legacy_privilege }, load)"
                ><template #icon><UndoOutlined /></template></AButton>
                <AButton type="text" size="small" :title="t('api_key_edit')" @click="openEdit(record)">
                  <template #icon><EditOutlined /></template>
                </AButton>
                <AButton
                  type="text"
                  size="small"
                  :title="record.is_disabled ? t('api_key_enable') : t('api_key_disable')"
                  @click="toggleKey(record)"
                >
                  <template #icon><PlayCircleOutlined v-if="record.is_disabled" /><PauseCircleOutlined v-else /></template>
                </AButton>
                <AButton
                  type="text"
                  danger
                  size="small"
                  :title="t('revoke')"
                  @click="confirmRevoke(record)"
                ><template #icon><StopOutlined /></template></AButton>
              </template>
              <AButton
                type="text"
                danger
                size="small"
                :title="t('delete')"
                @click="deleteKey(record.id)"
              ><template #icon><DeleteOutlined /></template></AButton>
            </template>
          </template>
        </ATable>
      </section>
    </div>

    <AModal
      v-model:open="editOpen"
      :title="t('api_key_edit')"
      :ok-text="t('save')"
      :cancel-text="t('cancel')"
      :confirm-loading="editSaving"
      :ok-button-props="{ disabled: !editValid }"
      @ok="saveEdit"
    >
      <div class="edit-form">
        <label class="edit-field">
          <span>{{ t('api_key_label') }}</span>
          <AInput v-model:value="edit.label" @keydown.enter="saveEdit" />
        </label>
        <ACheckbox v-if="edit.user" v-model:checked="edit.readOnly">{{ t('api_key_read_only') }}</ACheckbox>
        <label v-if="!edit.user" class="edit-field">
          <span>{{ t('privilege') }}</span>
          <ASelect
            v-model:value="edit.privilege"
            :options="privilegeOptions"
            @change="onEditPrivilegeChange"
          />
        </label>
        <!-- Same rules as when a key is created -->
        <label v-if="!edit.user && edit.privilege !== PRIV_ADMIN" class="edit-field">
          <span>{{ t('grp_key_group') }}</span>
          <ASelect
            v-model:value="edit.group"
            :options="groupOptions"
            show-search
            option-filter-prop="label"
            :placeholder="edit.privilege === PRIV_ENTER ? t('grp_key_group_required') : t('grp_key_group_optional')"
            :allow-clear="edit.privilege !== PRIV_ENTER"
          />
        </label>
        <small v-if="!edit.user && isDataLevel(edit.privilege)" class="hint">{{ t('grp_key_level_deprecated_hint') }}</small>
        <small class="hint">{{ t('api_key_edit_hint') }}</small>
      </div>
    </AModal>
  </div>
</template>

<script setup>
import { CopyOutlined, DeleteOutlined, EditOutlined, KeyOutlined, LoadingOutlined, PauseCircleOutlined, PlayCircleOutlined, PlusOutlined, StopOutlined, SwapOutlined, UndoOutlined } from '@ant-design/icons-vue'
import { ref, computed, onMounted } from 'vue'
import { Table as ATable, Button as AButton, Input as AInput, Select as ASelect, Alert as AAlert, Tag as ATag, Modal as AModal, Checkbox as ACheckbox } from 'ant-design-vue'
import { useToast, useConfirm } from '@/composables/useNotify'
import { useI18n }  from '@/i18n'
import { api }      from '@/api'
import { useGroups } from '@/composables/useGroups'
import { useLevelMove, LEVEL_GROUP } from '@/composables/useLevelMove'
import { severityToTagColor } from '@/utils/severity'

const { t }  = useI18n()
const toast  = useToast()
const confirm = useConfirm()
const { move, restore } = useLevelMove()

// Privilege levels mirror Authorization constants (lower = more privileged)
const PRIV_ADMIN = 10
const PRIV_EDIT  = 25
const PRIV_READ  = 30
const PRIV_ENTER = 39   // no access of its own: everything comes from the key's group

const privilegeOptions = computed(() => [
  { value: PRIV_READ,  label: t('priv_read')  },
  { value: PRIV_EDIT,  label: t('priv_edit')  },
  { value: PRIV_ADMIN, label: t('priv_admin') },
  { value: PRIV_ENTER, label: t('priv_enter') },
])

// Deprecated data levels: level Enter + a group replaces them
const isDataLevel = priv => [20, 25, 30].includes(Number(priv))

function privilegeLabel(priv) {
  if (priv <= PRIV_ADMIN) return t('priv_admin')
  if (priv <= PRIV_EDIT)  return t('priv_edit')
  if (priv <= PRIV_READ)  return t('priv_read')
  return t('priv_enter')
}

function privilegeSeverity(priv) {
  if (priv <= PRIV_ADMIN) return 'danger'
  if (priv <= PRIV_EDIT)  return 'warn'
  return 'info'
}

// ── Groups (they scope a key) ─────────────────────────────────────────────
const groupsApi    = useGroups()
const groups       = ref([])
const groupOptions = computed(() => groups.value.map(g => ({ value: g.id, label: g.name })))
const newGroup     = ref(null)

function onPrivilegeChange(value) {
  if (value === PRIV_ADMIN) newGroup.value = null   // an admin key bypasses the rules
}

// ── Users (a key may belong to one) ───────────────────────────────────────
const PRIV_PENDING = 40
const users       = ref([])
const newUser     = ref(null)
const newReadOnly = ref(true)

// Who can enter the application and is not above the caller (the server checks both again)
const userOptions = computed(() => users.value
  .filter(u => u.editable && u.privilege_value < PRIV_PENDING)
  .map(u => ({ value: u.id, label: `${u.name} (${u.email})` })))

const isAdminUser = id => users.value.some(u => u.id === id && u.privilege_value <= PRIV_ADMIN)

const columns = computed(() => [
  { title: t('label'),       dataIndex: 'label',        key: 'label' },
  { title: t('created_at'),  dataIndex: 'created_at',   key: 'created_at' },
  { title: t('last_used'),   dataIndex: 'last_used_at', key: 'last_used_at' },
  { title: t('api_key_user'), key: 'user' },
  { title: t('privilege'),   dataIndex: 'privilege',    key: 'privilege' },
  { title: t('grp_key_group'), key: 'group' },
  { title: t('status'),      dataIndex: 'is_active',    key: 'is_active' },
  { title: t('actions'),     key: 'actions' },
])

const loading      = ref(false)
const creating     = ref(false)
const error        = ref(null)
const keys         = ref([])
const newLabel     = ref('')
const newPrivilege = ref(PRIV_READ)
const newKey       = ref(null)

// ── Load ──────────────────────────────────────────────────────────────────

async function load() {
  loading.value = true
  error.value   = null
  try {
    const res = await api.get('/api/api-keys')
    if (res.status === 'error') throw new Error(t(res.code) || res.code)
    keys.value = res.keys ?? []
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

// ── Create ────────────────────────────────────────────────────────────────

async function createKey() {
  const label = newLabel.value.trim()
  if (!label) return

  creating.value = true
  newKey.value   = null
  try {
    const body = newUser.value
      ? { label, user_id: newUser.value, read_only: newReadOnly.value }
      : { label, privilege: newPrivilege.value, ...(newGroup.value ? { group_id: newGroup.value } : {}) }
    const res = await api.post('/api/api-keys', body)
    if (res.status === 'error') {
      toast.add({ severity: 'error', summary: t(res.code) || res.code, life: 5000 })
      return
    }
    newKey.value      = res.key
    newLabel.value    = ''
    newPrivilege.value = PRIV_READ
    newGroup.value     = null
    newUser.value      = null
    newReadOnly.value  = true
    toast.add({ severity: 'success', summary: t('ok_api_key_created'), life: 4000 })
    await load()
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 5000 })
  } finally {
    creating.value = false
  }
}

// ── Edit, disable / enable ────────────────────────────────────────────────

const editOpen   = ref(false)
const editSaving = ref(false)
const edit       = ref({ id: null, label: '', privilege: PRIV_READ, group: null, user: null, readOnly: false })

// The rules of creation: Enter needs a group, an admin key takes none.
const editValid = computed(() =>
  edit.value.label.trim() !== '' && (!!edit.value.user || edit.value.privilege !== PRIV_ENTER || !!edit.value.group)
)

function openEdit(record) {
  edit.value = {
    id: record.id, label: record.label, privilege: record.privilege, group: record.group_id ?? null,
    user: record.user_id ?? null, readOnly: !!record.read_only,
  }
  editOpen.value = true
}

function onEditPrivilegeChange(value) {
  if (value === PRIV_ADMIN) edit.value.group = null
}

async function saveEdit() {
  if (!editValid.value) return
  editSaving.value = true
  try {
    const e = edit.value
    const res = await api.put(`/api/api-key/${e.id}`, e.user
      ? { label: e.label.trim(), read_only: e.readOnly }
      : { label: e.label.trim(), privilege: e.privilege, group_id: e.privilege === PRIV_ADMIN ? null : (e.group ?? null) })
    if (res.status === 'error') {
      toast.add({ severity: 'error', summary: api.responseMessage(res, t) || t('error_saved'), life: 5000 })
      return
    }
    toast.add({ severity: 'success', summary: t('ok_api_key_updated'), life: 4000 })
    editOpen.value = false
    await load()
  } catch (err) {
    toast.add({ severity: 'error', summary: err.message, life: 5000 })
  } finally {
    editSaving.value = false
  }
}

async function toggleKey(record) {
  const action = record.is_disabled ? 'enable' : 'disable'
  try {
    const res = await api.post(`/api/api-key/${record.id}/${action}`)
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  res.status === 'success' ? t(res.code) : (api.responseMessage(res, t) || t('error_saved')),
      life: 4000,
    })
    await load()
  } catch (err) {
    toast.add({ severity: 'error', summary: err.message, life: 5000 })
  }
}

// ── Revoke ────────────────────────────────────────────────────────────────

// Final, unlike disabling: ask first, and say so.
function confirmRevoke(record) {
  confirm.require({
    header:   t('revoke'),
    message:  t('api_key_revoke_confirm', record.label),
    severity: 'danger',
    accept:   () => revokeKey(record.id),
  })
}


async function revokeKey(id) {
  try {
    const res = await api.post(`/api/api-key/${id}/revoke`)
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t(res.status === 'success' ? 'ok_api_key_revoked' : res.code),
      life: 4000,
    })
    if (res.status === 'success') await load()
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 5000 })
  }
}

// ── Delete ────────────────────────────────────────────────────────────────

async function deleteKey(id) {
  try {
    const res = await api.delete(`/api/api-key/${id}`)
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t(res.status === 'success' ? 'ok_api_key_deleted' : res.code),
      life: 4000,
    })
    if (res.status === 'success') await load()
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 5000 })
  }
}

// ── Helpers ───────────────────────────────────────────────────────────────

function formatDate(ts) {
  return new Date(ts * 1000).toLocaleDateString()
}

async function copyKey() {
  if (!newKey.value) return
  try {
    await navigator.clipboard.writeText(newKey.value)
    toast.add({ severity: 'info', summary: t('copied'), life: 2000 })
  } catch {
    // Clipboard not available — user can copy manually
  }
}

onMounted(async () => {
  try { groups.value = await groupsApi.listGroups() } catch { groups.value = [] }
  try { users.value = (await api.get('/api/users')).users ?? [] } catch { users.value = [] }
  await load()
})
</script>

<style scoped>
.cfg-panel {
  flex: 1;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.cfg-panel-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 1rem 1.25rem 0.75rem;
  border-bottom: 1px solid var(--p-content-border-color);
  flex-shrink: 0;
}
.cfg-panel-header h2 {
  margin: 0;
  font-size: 1rem;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
.cfg-api-body {
  flex: 1;
  overflow-y: auto;
  padding: 1rem 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}
.hint {
  margin: 0;
  font-size: 0.875rem;
  color: var(--p-text-muted-color);
}
.cfg-section {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}
.cfg-section-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-weight: 600;
  font-size: 0.85rem;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: var(--p-text-muted-color);
  border-bottom: 1px solid var(--p-content-border-color);
  padding-bottom: 0.4rem;
}
.create-form {
  display: flex;
  gap: 0.75rem;
  align-items: center;
  flex-wrap: wrap;
}
.new-key-box {
  margin-top: 0.5rem;
}
.key-row {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin-top: 0.25rem;
}
.key-code {
  font-family: monospace;
  font-size: 0.875rem;
  background: var(--p-content-background);
  border: 1px solid var(--p-content-border-color);
  border-radius: 4px;
  padding: 0.25rem 0.5rem;
  word-break: break-all;
}
.cfg-loading-center {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 2rem;
  color: var(--p-text-muted-color);
  padding: 2rem;
}
.cfg-empty-msg-sm {
  font-size: 0.85rem;
  color: var(--p-text-muted-color);
  padding: 0.5rem 0;
}

.edit-form { display: flex; flex-direction: column; gap: 1rem; }
.edit-field { display: flex; flex-direction: column; gap: 0.3rem; }
.edit-field > span { font-weight: 600; }
.edit-field :deep(.ant-select) { width: 100%; }
</style>
