<!-- Super admin: the database functions offered as actions, and what each one asks for. -->
<template>
  <div class="cfg-panel">
    <div class="cfg-panel-header">
      <h2><ThunderboltOutlined /> {{ t('db_actions') }}</h2>
      <AButton type="primary" :disabled="loading || !supported" data-test="dba-new" @click="edit(null)">
        <template #icon><PlusOutlined /></template>{{ t('db_actions_new') }}
      </AButton>
    </div>

    <div v-if="loading" class="cfg-loading-center"><LoadingOutlined spin /></div>
    <AAlert v-else-if="error" type="error" :message="error" show-icon class="dba-body" />
    <div v-else class="dba-body">
      <AAlert v-if="!supported" type="info" show-icon :message="t('engine_not_supported')" />
      <template v-else>
        <p class="hint">{{ t('db_actions_hint') }}</p>
        <details class="dba-templates">
          <summary>{{ t('db_actions_templates') }}</summary>
          <p class="hint">{{ t('db_actions_templates_hint') }}</p>
          <ARadioGroup v-model:value="templateEngine" size="small">
            <ARadioButton value="pgsql">PostgreSQL</ARadioButton>
            <ARadioButton value="mysql">MariaDB / MySQL</ARadioButton>
          </ARadioGroup>
          <div v-for="scope in ['record', 'group']" :key="scope">
            <div class="dba-params-head">
              <strong>{{ t(`db_actions_scope_${scope}`) }}</strong>
              <AButton size="small" type="text" @click="copy(FUNCTION_TEMPLATES[templateEngine][scope])">
                <template #icon><CopyOutlined /></template>{{ t('db_actions_copy') }}
              </AButton>
            </div>
            <pre class="dba-code">{{ FUNCTION_TEMPLATES[templateEngine][scope] }}</pre>
          </div>
        </details>
        <p v-if="!actions.length" class="hint">{{ t('db_actions_none') }}</p>
        <div v-for="a in actions" :key="a.id" class="dba-card">
          <div class="dba-card-head">
            <strong>{{ a.label }}</strong>
            <code>{{ a.fn }}</code>
            <ATag>{{ tableLabel(a.tb) }}</ATag>
            <ATag>{{ t(`db_actions_scope_${a.scope}`) }}</ATag>
            <ATag v-if="a.status !== 'ok'" color="red">{{ t(a.status) }}</ATag>
            <ATag v-if="!a.enabled">{{ t('db_actions_disabled') }}</ATag>
            <AButton size="small" type="text" class="dba-right" :title="t('edit')" @click="edit(a)">
              <template #icon><EditOutlined /></template>
            </AButton>
            <APopconfirm :title="t('db_actions_delete_confirm')" :ok-text="t('delete')" :cancel-text="t('cancel')" @confirm="remove(a)">
              <AButton size="small" type="text" danger :title="t('delete')">
                <template #icon><DeleteOutlined /></template>
              </AButton>
            </APopconfirm>
          </div>
          <p v-if="a.description" class="hint">{{ a.description }}</p>
        </div>
      </template>
    </div>

    <AModal
      v-model:open="open"
      :title="t(editing ? 'db_actions_edit' : 'db_actions_new')"
      :ok-text="t('save')"
      :cancel-text="t('cancel')"
      :confirm-loading="saving"
      :mask-closable="false"
      width="720px"
      @ok="save"
    >
      <AForm layout="vertical">
        <div class="dba-grid">
          <AFormItem :label="t('db_actions_scope')" required>
            <ASelect v-model:value="form.scope" :options="scopeOptions" @change="form.fn = null" />
          </AFormItem>
          <AFormItem :label="t('db_actions_function')" required :extra="t(`db_actions_signature_${form.scope}`)">
            <ASelect v-model:value="form.fn" :options="functionOptions" :not-found-content="t('db_actions_no_function')" show-search />
          </AFormItem>
          <AFormItem :label="t('db_actions_table')" required>
            <ASelect v-model:value="form.tb" :options="tableOptions" option-filter-prop="label" show-search />
          </AFormItem>
          <AFormItem :label="t('db_actions_label')" required>
            <AInput v-model:value="form.label" />
          </AFormItem>
        </div>
        <AFormItem :label="t('db_actions_description')">
          <AInput v-model:value="form.description" />
        </AFormItem>
        <div class="dba-grid">
          <AFormItem :label="t('db_actions_level')">
            <ASelect v-model:value="form.min_level" :options="levelOptions" />
          </AFormItem>
          <AFormItem :label="t('db_actions_enabled')">
            <ASwitch v-model:checked="form.enabled" />
          </AFormItem>
          <AFormItem v-if="form.scope === 'group'" :label="t('db_actions_max_records')">
            <AInputNumber v-model:value="form.max_records" :min="1" :max="20000" placeholder="500" class="dba-wide" />
          </AFormItem>
          <AFormItem :label="t('db_actions_timeout')">
            <AInputNumber v-model:value="form.timeout_s" :min="1" :max="600" placeholder="30" class="dba-wide" />
          </AFormItem>
        </div>

        <div class="dba-params-head">
          <strong>{{ t('db_actions_params') }}</strong>
          <AButton size="small" data-test="dba-add-param" @click="form.params.push(paramToRow())">
            <template #icon><PlusOutlined /></template>{{ t('db_actions_add_param') }}
          </AButton>
        </div>
        <p class="hint">{{ t('db_actions_params_hint') }}</p>
        <div v-for="(p, i) in form.params" :key="i" class="dba-card">
          <div class="dba-card-head">
            <AInput v-model:value="p.name" :placeholder="t('db_actions_param_name')" class="dba-param-input" />
            <AInput v-model:value="p.label" :placeholder="t('db_actions_label')" class="dba-param-input" />
            <ASelect v-model:value="p.type" :options="typeOptions" class="dba-param-type" />
            <ACheckbox v-model:checked="p.required">{{ t('db_actions_required') }}</ACheckbox>
            <div class="dba-right">
              <AButton size="small" type="text" :disabled="i === 0" :title="t('db_actions_move_up')" @click="moveUp(i)">
                <template #icon><ArrowUpOutlined /></template>
              </AButton>
              <AButton size="small" type="text" danger :title="t('delete')" @click="form.params.splice(i, 1)">
                <template #icon><DeleteOutlined /></template>
              </AButton>
            </div>
          </div>
          <ATextArea v-if="p.type === 'select'" v-model:value="p.options" :placeholder="t('db_actions_options_hint')" :auto-size="{ minRows: 2, maxRows: 8 }" />
          <ASelect v-else-if="p.type === 'vocabulary'" v-model:value="p.vocabulary" :options="vocabularyOptions" :placeholder="t('db_actions_choose')" class="dba-wide" />
        </div>
      </AForm>
      <AAlert v-if="formError" type="error" show-icon :message="formError" />
    </AModal>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import {
  ArrowUpOutlined, CopyOutlined, DeleteOutlined, EditOutlined, LoadingOutlined, PlusOutlined, ThunderboltOutlined,
} from '@ant-design/icons-vue'
import {
  Alert as AAlert, Button as AButton, Checkbox as ACheckbox, Form as AForm, Input as AInput,
  InputNumber as AInputNumber, Modal as AModal, Popconfirm as APopconfirm, Radio, Select as ASelect,
  Switch as ASwitch, Tag as ATag,
} from 'ant-design-vue'
import { useI18n } from '@/i18n'
import { useToast } from '@/composables/useNotify'
import { useConfigStore } from '@/stores/config'
import { api } from '@/api'
import { FUNCTION_TEMPLATES, PARAM_TYPES, paramToRow, rowToParam } from '@/utils/dbActions'

const AFormItem = AForm.Item
const ATextArea = AInput.TextArea
const ARadioGroup = Radio.Group
const ARadioButton = Radio.Button

const { t }  = useI18n()
const toast  = useToast()
const store  = useConfigStore()

const loading      = ref(true)
const error        = ref(null)
const supported    = ref(true)
const actions      = ref([])
const functions    = ref([])
const vocabularies = ref([])
const open         = ref(false)
const editing      = ref(null)   // id of the action being edited, null for a new one
const saving       = ref(false)
const formError    = ref(null)
const form         = reactive({})
const templateEngine = ref('pgsql')

async function copy(text) {
  try {
    await navigator.clipboard.writeText(text)
    toast.add({ severity: 'success', summary: t('db_actions_copied') })
  } catch {
    // no clipboard (plain http): the text can still be selected
  }
}

// is_plugin arrives as the string '0' or '1'
const tables = computed(() => store.tables.filter(x => !x.name.startsWith('bdus_') && String(x.is_plugin) !== '1' && !x.is_view))
const tableOptions      = computed(() => tables.value.map(x => ({ value: x.name, label: x.label || x.name })))
const tableLabel        = name => store.tables.find(x => x.name === name)?.label || name
const functionOptions   = computed(() => functions.value.filter(f => f.scope === form.scope).map(f => ({ value: f.name, label: f.name })))
const vocabularyOptions = computed(() => vocabularies.value.map(v => ({ value: v, label: v })))
const scopeOptions = computed(() => ['record', 'group'].map(v => ({ value: v, label: t(`db_actions_scope_${v}`) })))
const levelOptions = computed(() => [{ value: 10, label: t('db_actions_level_admin') }, { value: 1, label: t('db_actions_level_super') }])
const typeOptions  = computed(() => PARAM_TYPES.map(v => ({ value: v, label: t(`db_actions_type_${v}`) })))

function check(res) {
  if (res.status === 'error') throw new Error([t(res.code), res.detail].filter(Boolean).join(': '))
  return res
}

async function load() {
  loading.value = true
  error.value   = null
  try {
    const list = check(await api.get('/api/config/db-actions'))
    supported.value = list.supported
    actions.value   = list.actions
    if (list.supported) {
      functions.value    = check(await api.get('/api/config/db-actions/functions')).functions
      vocabularies.value = (await api.get('/api/vocabularies')).vocs?.map(v => v.name) ?? []
    }
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

function edit(action) {
  editing.value   = action?.id ?? null
  formError.value = null
  Object.assign(form, {
    scope:       action?.scope ?? 'record',
    fn:          action?.fn ?? null,
    tb:          action?.tb ?? null,
    label:       action?.label ?? '',
    description: action?.description ?? '',
    min_level:   action?.min_level ?? 10,
    enabled:     action?.enabled ?? true,
    max_records: action?.max_records ?? null,
    timeout_s:   action?.timeout_s ?? null,
    params:      (action?.params ?? []).map(paramToRow),
  })
  open.value = true
}

function moveUp(i) {
  form.params.splice(i - 1, 0, ...form.params.splice(i, 1))
}

async function save() {
  saving.value    = true
  formError.value = null
  const body = { ...form, fn: form.fn ?? '', tb: form.tb ?? '', params: form.params.map(rowToParam) }
  try {
    check(editing.value
      ? await api.put(`/api/config/db-action/${editing.value}`, body)
      : await api.post('/api/config/db-actions', body))
    toast.add({ severity: 'success', summary: t('ok_db_action_saved') })
    open.value = false
    await load()
  } catch (e) {
    formError.value = e.message
  } finally {
    saving.value = false
  }
}

async function remove(action) {
  try {
    check(await api.delete(`/api/config/db-action/${action.id}`))
    toast.add({ severity: 'success', summary: t('ok_db_action_deleted') })
    await load()
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 6000 })
  }
}

onMounted(load)
</script>

<style scoped>
.cfg-panel { flex: 1; display: flex; flex-direction: column; overflow: hidden; }
.cfg-panel-header { display: flex; align-items: center; justify-content: space-between; padding: 1rem 1.25rem 0.75rem; border-bottom: 1px solid var(--p-content-border-color); flex-shrink: 0; }
.cfg-panel-header h2 { margin: 0; font-size: 1rem; font-weight: 600; display: flex; align-items: center; gap: 0.5rem; }
.cfg-loading-center { display: flex; justify-content: center; font-size: 2rem; padding: 2rem; color: var(--p-text-muted-color); }
.hint { font-size: 0.875rem; color: var(--p-text-muted-color); }
.dba-body { flex: 1; overflow-y: auto; padding: 1rem 1.25rem; }
.dba-card { border: 1px solid var(--p-content-border-color); border-radius: 6px; padding: 0.6rem 0.75rem; margin-bottom: 0.6rem; }
.dba-card-head { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.dba-card p { margin: 0.35rem 0 0; }
.dba-right { margin-left: auto; }
.dba-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 0 1rem; }
.dba-params-head { display: flex; align-items: center; justify-content: space-between; }
.dba-param-input { width: 150px; }
.dba-param-type { width: 140px; }
.dba-wide { width: 100%; }
.dba-templates { margin-bottom: 1rem; }
.dba-templates summary { cursor: pointer; font-weight: 600; margin-bottom: 0.5rem; }
.dba-code { font-size: 0.8rem; overflow-x: auto; padding: 0.6rem; border: 1px solid var(--p-content-border-color); border-radius: 6px; }
.dba-card .ant-input-textarea-affix-wrapper, .dba-card textarea, .dba-card > .dba-wide { margin-top: 0.5rem; }
</style>
