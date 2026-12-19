<template>
  <div class="cfg-panel">
    <div class="cfg-panel-header">
      <h2>
        <TableOutlined />
        {{ tb ? table?.label || tb : t('add_table') }}
      </h2>
      <div class="cfg-panel-header-actions">
        <AButton v-if="tb" size="small" @click="$emit('open-fields', tb)">
          <template #icon><UnorderedListOutlined /></template>
          {{ t('fields') }}
        </AButton>
        <AButton
          type="primary"
          size="small"
          :loading="saving"
          :disabled="!chronoDensityPathValid || newPluginNeedsParent"
          @click="save"
        >
          <template #icon><SaveOutlined /></template>
          {{ t('save') }}
        </AButton>
      </div>
    </div>

    <div v-if="loading" class="cfg-loading-center">
      <LoadingOutlined spin />
    </div>
    <AAlert v-if="loadError" type="error" :message="loadError" :closable="false" show-icon />

    <div v-if="!loading && form" class="cfg-form-body">

      <!-- ── SQL view: what it is, and its definition (read-only) ──── -->
      <section v-if="isView" class="cfg-section" data-test="view-info">
        <AAlert type="info" show-icon :closable="false" :message="t('view_cfg_note')" />
        <div class="cfg-view-write">
          <span>{{ t('view_write_state') }}</span>
          <ATag :color="viewWrite.writable ? 'green' : 'default'">{{ t(viewWrite.badgeKey) }}</ATag>
          <AButton size="small" :loading="rechecking" @click="recheckView">
            <template #icon><ReloadOutlined /></template>
            {{ t('view_recheck') }}
          </AButton>
        </div>
        <small class="cfg-hint">{{ t('view_recheck_hint') }}</small>
        <AAlert v-if="!viewWrite.writable" class="cfg-view-why" type="warning" show-icon :closable="false" :message="t('view_ro_why')" />
        <details v-if="table?.view_sql" class="cfg-view-sql">
          <summary>{{ t('view_sql') }}</summary>
          <pre>{{ table.view_sql }}</pre>
        </details>
      </section>

      <!-- ── System table (files): its structure is fixed, its fields are yours to add ── -->
      <section v-if="isSystem" class="cfg-section" data-test="system-info">
        <AAlert type="info" show-icon :closable="false" :message="t('files_table_cfg_note')" />
      </section>

      <!-- ── General ──────────────────────────────────────────────── -->
      <section class="cfg-section">
        <div class="cfg-section-title">{{ t('general') }}</div>

        <!-- Name: full-width row because of the inline rename button (#19 fix) -->
        <div class="cfg-form-field">
          <label>{{ t('name') }} <span class="cfg-req">*</span></label>
          <div class="cfg-input-action">
            <AInput v-model:value="form.name" size="small" :disabled="!!tb" style="flex:1; min-width:0" />
            <AButton
              v-if="tb && !isView && !isSystem"
              size="small"
              :title="t('rename_table')"
              @click="renameVisible = true"
            ><template #icon><EditOutlined /></template></AButton>
          </div>
          <small class="cfg-hint">{{ t('help_table_name') }}</small>
        </div>

        <div class="cfg-form-row">
          <!-- Label -->
          <div class="cfg-form-field">
            <label>{{ t('label') }} <span class="cfg-req">*</span></label>
            <AInput v-model:value="form.label" size="small" />
            <small class="cfg-hint">{{ t('help_table_label') }}</small>
          </div>

          <!-- Is Plugin (#20: ToggleSwitch) -->
          <div v-if="!isSystem" class="cfg-form-field">
            <label>{{ t('is_plugin') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="isPluginBool" :disabled="!!tb" />
            <small class="cfg-hint">{{ t('help_table_is_plugin') }}</small>
          </div>

          <!-- Kept out of menus and pickers (e.g. a view meant for API clients); not a permission -->
          <div v-if="!isPlugin && !isSystem" class="cfg-form-field">
            <label>{{ t('table_hidden') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="form.hidden" />
            <small class="cfg-hint">{{ t('help_table_hidden') }}</small>
          </div>

          <!-- Parent table: only meaningful when creating a new plugin table.
               An existing plugin table's attachment is changed elsewhere
               (relations panel / system-plugin activate-deactivate), not here. -->
          <div v-if="!tb && isPluginBool" class="cfg-form-field">
            <label>{{ t('plugin_of') }} <span class="cfg-req">*</span></label>
            <ASelect
              v-model:value="form.plugin_of"
              :options="parentTableOptions"
              allow-clear
              size="small"
            />
            <small class="cfg-hint">{{ t('help_table_plugin_of') }}</small>
          </div>

          <!-- Per-table switch of the "Duplicate" action on the record page -->
          <div v-if="tb && !isView && !isSystem" class="cfg-form-field">
            <label>{{ t('table_allow_duplicate') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="form.allow_duplicate" />
            <small class="cfg-hint">{{ t('help_table_allow_duplicate') }}</small>
          </div>
        </div>
      </section>

      <!-- ── Layout (only for existing non-plugin tables) ──────────
           Hidden when creating a new table: order/id_field/preview
           default to 'id' on the backend and are configured later. -->
      <section v-if="tb && !isPlugin" class="cfg-section">
        <div class="cfg-section-title">{{ t('layout') }}</div>
        <div class="cfg-form-row">

          <div class="cfg-form-field">
            <label>{{ t('order_field') }} <span class="cfg-req">*</span></label>
            <ASelect
              v-model:value="form.order"
              :options="fieldOptions"
              allow-clear
              size="small"
            />
            <small class="cfg-hint">{{ t('help_table_order_field') }}</small>
          </div>

          <div class="cfg-form-field">
            <label>{{ t('id_field') }} <span class="cfg-req">*</span></label>
            <ASelect
              v-model:value="form.id_field"
              :options="fieldOptions"
              allow-clear
              size="small"
            />
            <small class="cfg-hint">{{ t('help_table_id_field') }}</small>
          </div>

        </div>

        <!-- Preview fields (#21: MultiSelect; #reorder: drag handle chips) -->
        <div class="cfg-form-field">
          <label>{{ t('preview_flds') }} <span class="cfg-req">*</span></label>
          <ASelect
            v-model:value="form.preview"
            :options="fieldOptions"
            mode="multiple"
            size="small"
            :placeholder="t('select_fields')"
          />
          <div v-if="form.preview.length" ref="previewSortableEl" class="preview-chip-list">
            <span
              v-for="fld in form.preview"
              :key="fld"
              :data-field="fld"
              class="preview-chip"
            >
              <span class="drag-handle" :title="t('drag_to_sort')"><BarsOutlined /></span>
              <span class="preview-chip-label">{{ fieldLabels[fld] ?? fld }}</span>
              <button
                type="button"
                class="preview-chip-remove"
                :title="t('remove_field')"
                @click="removePreviewField(fld)"
              ><CloseOutlined /></button>
            </span>
          </div>
          <small class="cfg-hint">{{ t('help_table_preview_flds') }}</small>
        </div>
      </section>

      <!-- ── System plugins ──────────────────────────────────────── -->
      <section v-if="tb && !isPlugin && !isView && !isSystem" class="cfg-section">
        <div class="cfg-section-title">{{ t('system_plugins') }}</div>
        <small class="cfg-hint cfg-hint-section">{{ t('help_table_system_plugins') }}</small>
        <div class="cfg-form-row">
          <div class="cfg-form-field">
            <label>{{ t('rs_plugin') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="form.rs" />
          </div>
          <div class="cfg-form-field">
            <label>{{ t('geodata_plugin') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="form.geodata" />
          </div>
          <div class="cfg-form-field">
            <label>{{ t('zotero_plugin') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="form.zotero" />
          </div>
          <div class="cfg-form-field">
            <label>{{ t('fuzzy_date_plugin') }}</label>
            <div class="cfg-input-action">
              <ASwitch
                :checked="fuzzyDateActive"
                :disabled="fuzzyDateBusy"
                @change="toggleFuzzyDate"
              />
              <LoadingOutlined v-if="fuzzyDateBusy" style="font-size:.9rem" spin />
            </div>
            <small v-if="fuzzyDateActive" class="cfg-hint">
              {{ t('fuzzy_date_activated') }} — chrono_from, chrono_to, chrono_label, chrono_certainty, chrono_period
            </small>
          </div>
          <div class="cfg-form-field">
            <label>{{ t('pleiades_plugin') }}</label>
            <div class="cfg-input-action">
              <ASwitch
                :checked="pleiadesActive"
                :disabled="pleiadesBusy"
                @change="togglePleiades"
              />
              <LoadingOutlined v-if="pleiadesBusy" style="font-size:.9rem" spin />
            </div>
            <small v-if="pleiadesActive" class="cfg-hint">
              {{ t('pleiades_activated') }} — pleiades_id, pleiades_label, pleiades_alt_label
            </small>
          </div>
          <div class="cfg-form-field">
            <label>{{ t('osteo_plugin') }}</label>
            <div class="cfg-input-action">
              <ASwitch
                :checked="osteoActive"
                :disabled="osteoBusy"
                @change="toggleOsteology"
              />
              <LoadingOutlined v-if="osteoBusy" style="font-size:.9rem" spin />
            </div>
            <small v-if="osteoActive" class="cfg-hint">
              {{ t('osteo_activated') }} — osteo_data
            </small>
          </div>
          <div class="cfg-form-field">
            <label>{{ t('radiocarbon_plugin') }}</label>
            <div class="cfg-input-action">
              <ASwitch
                :checked="radiocarbonActive"
                :disabled="radiocarbonBusy"
                @change="toggleRadiocarbon"
              />
              <LoadingOutlined v-if="radiocarbonBusy" style="font-size:.9rem" spin />
            </div>
            <small v-if="radiocarbonActive" class="cfg-hint">
              {{ t('radiocarbon_activated') }} — lab_code, bp, bp_error, material, d13c, cal_1s/cal_2s
            </small>
          </div>
        </div>
      </section>

      <!-- ── Laser Aided Profiler drawings ───────────────────────── -->
      <section v-if="tb && !isView && !isSystem && !isPlugin" class="cfg-section">
        <ConfigLap :tb="tb" :settings="table?.lap ?? null" :field-options="fieldOptions" @changed="load" />
      </section>

      <!-- ── Chrono density path (only meaningful once fuzzy_date exists
           somewhere reachable from this table) ───────────────────── -->
      <section v-if="tb" class="cfg-section">
        <ConfigChronoDensityPath
          :tb="tb"
          v-model="form.chrono_density_path"
          :fuzzy-date-tables="fuzzyDateTables"
        />
      </section>

      <!-- ── Indexes ──────────────────────────────────────────────── -->
      <section v-if="tb && !isView" class="cfg-section">
        <ConfigIndexes :tb="tb" />
      </section>

      <!-- ── Danger zone ──────────────────────────────────────────── -->
      <section v-if="tb && !isSystem" class="cfg-section cfg-danger-section">
        <div class="cfg-section-title cfg-danger-title">{{ t('danger_zone') }}</div>
        <div class="cfg-danger-row">
          <p class="cfg-danger-warn">{{ t('deactivate_table_hint') }}</p>
          <AButton size="small" :loading="deactivating" :disabled="cannotDeactivate" :title="cannotDeactivate ? t('table_not_deactivable') : ''" @click="deactivateTable">
            <template #icon><PauseCircleOutlined /></template>
            {{ t('deactivate_table') }}
          </AButton>
        </div>
        <div class="cfg-danger-row">
          <p class="cfg-danger-warn">{{ isView ? t('warning_unregister_view') : t('warning_remove_from_config') }}</p>
          <AButton danger size="small" :loading="deleting" @click="deleteTable">
            <template #icon><DeleteOutlined /></template>
            {{ isView ? t('unregister_view') : t('remove_from_config') }}
          </AButton>
        </div>
        <small class="cfg-hint">{{ t('delete_table_where') }}</small>
      </section>

    </div>

    <!-- ── Rename dialog ──────────────────────────────────────────── -->
    <AModal v-model:open="renameVisible" :title="t('rename_table')" width="350px">
      <div class="cfg-rename-body">
        <label>{{ t('new_name') }}</label>
        <AInput v-model:value="newName" size="small" autofocus @keyup.enter="confirmRename" />
      </div>
      <template #footer>
        <AButton size="small" @click="renameVisible = false">{{ t('cancel') }}</AButton>
        <AButton type="primary" size="small" :loading="renaming" @click="confirmRename">
          <template #icon><CheckOutlined /></template>
          {{ t('rename') }}
        </AButton>
      </template>
    </AModal>

  </div>
</template>

<script setup>
import { BarsOutlined, CheckOutlined, CloseOutlined, DeleteOutlined, EditOutlined, LoadingOutlined, PauseCircleOutlined, ReloadOutlined, SaveOutlined, TableOutlined, UnorderedListOutlined } from '@ant-design/icons-vue'
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import Sortable from 'sortablejs'
import {
  Button as AButton,
  Modal as AModal,
  Input as AInput,
  Select as ASelect,
  Switch as ASwitch,
  Alert as AAlert,
  Tag as ATag,
} from 'ant-design-vue'
import ConfigIndexes from '@/components/config/ConfigIndexes.vue'
import ConfigLap from './ConfigLap.vue'
import ConfigChronoDensityPath from '@/components/config/ConfigChronoDensityPath.vue'
import { useToast, useConfirm } from '@/composables/useNotify'
import { useI18n }    from '@/i18n'
import { useTables } from '@/composables/useTables'
import { api }        from '@/api'
import { cannotDeactivate as cannotDeactivateTable, viewWriteState } from '@/utils/dbObjects'

const props = defineProps({
  tb: { type: String, default: null }   // null → "add new" mode
})
const emit = defineEmits(['saved', 'deleted', 'renamed', 'open-fields'])

const { t }   = useI18n()
const toast   = useToast()
const confirm = useConfirm()

// ── State ─────────────────────────────────────────────────────────────────
const loading   = ref(false)
const saving    = ref(false)
const deleting  = ref(false)
const deactivating = ref(false)
const renaming  = ref(false)
const loadError = ref(null)

const fuzzyDateActive = ref(false)
const fuzzyDateBusy   = ref(false)
const pleiadesActive  = ref(false)
const pleiadesBusy    = ref(false)
const osteoActive     = ref(false)
const osteoBusy       = ref(false)
const radiocarbonBusy = ref(false)

const { loadTables: loadNavTables } = useTables()

const table            = ref(null)
const form             = ref(null)
const fieldLabels      = ref({})
const fuzzyDateTables  = ref([])
const parentTableOptions = ref([])

// Rename dialog
const renameVisible = ref(false)
const newName       = ref('')

// ── Computed helpers ───────────────────────────────────────────────────────
const isPlugin = computed(() => form.value?.is_plugin === '1')

// A registered SQL view: configurable, but its structure belongs to the database.
const isView = computed(() => !!table.value?.is_view)
// The files table (the only system table that is configured here): fixed structure, custom fields allowed
const isSystem = computed(() => !!table.value?.system)

// Plugin tables, and tables that have plugins, cannot be switched off on their own.
const viewWrite = computed(() => viewWriteState(table.value))
const rechecking = ref(false)

async function recheckView() {
  rechecking.value = true
  try {
    const res = await api.post(`/api/config/table/${props.tb}/view-writable`, {})
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t('saved'),
      detail:   res.status === 'success' ? t(res.changed ? 'view_recheck_changed' : 'view_recheck_unchanged') : api.responseMessage(res, t),
      life: 5000
    })
    if (res.status === 'success') await load()
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    rechecking.value = false
  }
}

const cannotDeactivate = computed(() => cannotDeactivateTable(table.value))

// is_plugin as boolean for ToggleSwitch (#20)
const isPluginBool = computed({
  get: () => form.value?.is_plugin === '1',
  set: (v) => { if (form.value) form.value.is_plugin = v ? '1' : '' }
})

// A new plugin table needs a parent picked, or activation would silently
// create an orphaned table (previously possible — see M035 migration notes).
const newPluginNeedsParent = computed(() => !props.tb && isPluginBool.value && !form.value?.plugin_of)

// Unlike fuzzy_date/osteology (flat boolean flags), radiocarbon activation is
// detected via the derived plugin[] list — activating creates a real plugin
// table ({tb}_radiocarbon) picked up automatically by LoadFromDB.
const radiocarbonActive = computed(() => form.value?.plugin?.includes(`${props.tb}_radiocarbon`) ?? false)

const fieldOptions = computed(() =>
  Object.entries(fieldLabels.value).map(([k, v]) => ({ value: k, label: v }))
)

// ── Preview fields: drag-to-reorder (mirrors FileGallery.vue's pattern) ────
const previewSortableEl = ref(null)
let   previewSortable    = null

function initPreviewSortable() {
  if (!previewSortableEl.value) return
  previewSortable = Sortable.create(previewSortableEl.value, {
    handle:    '.drag-handle',
    animation: 150,
    onEnd:     () => {
      form.value.preview = [...previewSortableEl.value.children].map(el => el.dataset.field)
    },
  })
}

function destroyPreviewSortable() {
  previewSortable?.destroy()
  previewSortable = null
}

// The chip list only exists in the DOM while form.preview.length > 0 (v-if) —
// (re)create/destroy Sortable whenever that toggles.
watch(previewSortableEl, (el) => {
  destroyPreviewSortable()
  if (el) initPreviewSortable()
})

function removePreviewField(fld) {
  form.value.preview = form.value.preview.filter(f => f !== fld)
}

onUnmounted(destroyPreviewSortable)

// ── Data loading ───────────────────────────────────────────────────────────
async function load() {
  loading.value   = true
  loadError.value = null
  try {
    const res = await api.get(props.tb ? `/api/config/table/${props.tb}` : '/api/config/tables')
    if (res.status === 'error') throw new Error(t(res.code))

    table.value            = res.table
    fieldLabels.value      = res.field_labels      ?? {}
    fuzzyDateTables.value  = res.fuzzy_date_tables  ?? []

    // Only relevant in "add new" mode (props.tb is null) — getTableList()
    // returns the full table list there. Nesting a plugin under another
    // plugin table isn't supported, so only non-plugin tables are offered.
    parentTableOptions.value = (res.tables ?? [])
      .filter(t => t.is_plugin !== '1')
      .map(t => ({ value: t.name, label: t.label || t.name }))

    const td = res.table ?? {}

    form.value = {
      name:                 td.name        ?? '',
      label:                td.label       ?? '',
      is_plugin:            td.is_plugin   ?? '',
      plugin_of:            td.plugin_of   ?? null,
      order:                td.order       ?? '',
      id_field:             td.id_field    ?? '',
      rs:                   !!td.rs,
      geodata:              !!td.geodata,
      zotero:               !!td.zotero,
      allow_duplicate:      !td.no_duplicate,
      hidden:               !!td.hidden,
      preview:              Array.isArray(td.preview)              ? [...td.preview]              : [],
      plugin:               Array.isArray(td.plugin)               ? [...td.plugin]               : [],
      backlinks:            Array.isArray(td.backlinks)            ? [...td.backlinks]            : [],
      chrono_density_path:  Array.isArray(td.chrono_density_path)  ? [...td.chrono_density_path]  : [],
    }

    fuzzyDateActive.value = !!td.fuzzy_date
    pleiadesActive.value  = !!td.pleiades
    osteoActive.value     = !!td.osteology
    newName.value = props.tb ?? ''
  } catch (e) {
    loadError.value = e.message
  } finally {
    loading.value = false
  }
}

watch(() => props.tb, () => load())

// ── Save ───────────────────────────────────────────────────────────────────
// Same rule as the API (Config\Identifier): lowercase, digits, underscore, 2-63 chars.
const DB_NAME_RE = /^[a-z][a-z0-9_]{1,62}$/

async function save() {
  if (!props.tb && !DB_NAME_RE.test(form.value.name ?? '')) {
    toast.add({ severity: 'error', summary: t('invalid_db_name'), life: 5000 })
    return
  }
  saving.value = true
  try {
    const payload = buildPayload()
    const res = props.tb
      ? await api.put(`/api/config/table/${props.tb}`, payload)
      : await api.post('/api/config/tables', payload)
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t('saved'),
      detail:   api.responseMessage(res, t),
      life: 4000
    })
    if (res.status === 'success') {
      loadNavTables(true)   // menus follow the label and the `hidden` flag
      emit('saved', form.value.name)
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    saving.value = false
  }
}

function buildPayload() {
  const f = form.value
  return {
    name:                 f.name,
    label:                f.label,
    is_plugin:            f.is_plugin,
    plugin_of:            f.plugin_of || undefined,
    order:                f.order,
    id_field:             f.id_field,
    rs:                   f.rs ? 1 : 0,
    geodata:              f.geodata ? 1 : 0,
    zotero:               f.zotero  ? 1 : 0,
    no_duplicate:         f.allow_duplicate ? 0 : 1,
    hidden:               f.hidden ? 1 : 0,
    preview:              f.preview.filter(v => v),
    backlinks:            f.backlinks.filter(v => v),
    chrono_density_path:  f.chrono_density_path.filter(v => v),
  }
}

// Mirrors Config::validateChronoDensityPath()'s "last hop needs fuzzy_date"
// rule for immediate feedback — an empty path (automatic default) is
// always valid. The server re-validates regardless (never trust the client).
const chronoDensityPathValid = computed(() => {
  const path = form.value?.chrono_density_path ?? []
  if (!path.length) return true
  return fuzzyDateTables.value.includes(path[path.length - 1])
})

// ── Fuzzy date toggle ─────────────────────────────────────────────────────
async function toggleFuzzyDate(newVal) {
  if (!props.tb || fuzzyDateBusy.value) return
  fuzzyDateBusy.value = true
  try {
    const res = newVal
      ? await api.post(`/api/config/table/${props.tb}/fuzzy-date`, {})
      : await api.delete(`/api/config/table/${props.tb}/fuzzy-date`, {})
    if (res.status === 'success') {
      fuzzyDateActive.value = newVal
      toast.add({ severity: 'success', summary: t(res.code), life: 3000 })
    } else {
      toast.add({ severity: 'error', summary: api.responseMessage(res, t), life: 5000 })
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    fuzzyDateBusy.value = false
  }
}

// ── Pleiades toggle ────────────────────────────────────────────────────────
async function togglePleiades(newVal) {
  if (!props.tb || pleiadesBusy.value) return
  pleiadesBusy.value = true
  try {
    const res = newVal
      ? await api.post(`/api/config/table/${props.tb}/pleiades`, {})
      : await api.delete(`/api/config/table/${props.tb}/pleiades`, {})
    if (res.status === 'success') {
      pleiadesActive.value = newVal
      toast.add({ severity: 'success', summary: t(res.code), life: 3000 })
    } else {
      toast.add({ severity: 'error', summary: api.responseMessage(res, t), life: 5000 })
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    pleiadesBusy.value = false
  }
}

// ── Osteology toggle ──────────────────────────────────────────────────────
async function toggleOsteology(newVal) {
  if (!props.tb || osteoBusy.value) return
  osteoBusy.value = true
  try {
    const res = newVal
      ? await api.post(`/api/config/table/${props.tb}/osteology`, {})
      : await api.delete(`/api/config/table/${props.tb}/osteology`, {})
    if (res.status === 'success') {
      osteoActive.value = newVal
      toast.add({ severity: 'success', summary: t(res.code), life: 3000 })
    } else {
      toast.add({ severity: 'error', summary: api.responseMessage(res, t), life: 5000 })
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    osteoBusy.value = false
  }
}

// ── Radiocarbon toggle ─────────────────────────────────────────────────────
async function toggleRadiocarbon(newVal) {
  if (!props.tb || radiocarbonBusy.value) return
  radiocarbonBusy.value = true
  try {
    const pluginTb = `${props.tb}_radiocarbon`
    const res = newVal
      ? await api.post(`/api/config/table/${props.tb}/radiocarbon`, {})
      : await api.delete(`/api/config/table/${props.tb}/radiocarbon`, {})
    if (res.status === 'success') {
      if (newVal) {
        if (!form.value.plugin.includes(pluginTb)) form.value.plugin.push(pluginTb)
      } else {
        form.value.plugin = form.value.plugin.filter(p => p !== pluginTb)
      }
      toast.add({ severity: 'success', summary: t(res.code), life: 3000 })
    } else {
      toast.add({ severity: 'error', summary: api.responseMessage(res, t), life: 5000 })
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    radiocarbonBusy.value = false
  }
}

// ── Delete ─────────────────────────────────────────────────────────────────
function deactivateTable() {
  confirm.require({
    message:  t('deactivate_table_hint'),
    header:   t('deactivate_table'),
    icon:     'pi pi-exclamation-triangle',
    severity: 'warn',
    accept:   doDeactivate,
  })
}

async function doDeactivate() {
  deactivating.value = true
  try {
    const res = await api.put(`/api/config/table/${props.tb}/active`, { active: false })
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t('saved'),
      detail:   api.responseMessage(res, t),
      life: 4000
    })
    if (res.status === 'success') emit('deleted')
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    deactivating.value = false
  }
}

// "Delete": the configuration only. The table and its data stay in the database
// (Database objects lists them again); dropping a table is done there, and only
// for a table that has been deactivated first.
function deleteTable() {
  confirm.require({
    message:  isView.value ? t('warning_unregister_view') : t('warning_remove_from_config'),
    header:   isView.value ? t('unregister_view') : t('remove_from_config'),
    icon:     'pi pi-exclamation-triangle',
    severity: 'danger',
    accept:   doDelete,
  })
}

async function doDelete() {
  deleting.value = true
  try {
    const res = await api.delete(`/api/config/table/${props.tb}?keep_data=1`)
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t('saved'),
      detail:   api.responseMessage(res, t),
      life: 4000
    })
    if (res.status === 'success') {
      emit('deleted')
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    deleting.value = false
  }
}

// ── Rename ─────────────────────────────────────────────────────────────────
async function confirmRename() {
  if (!newName.value || newName.value === props.tb) {
    renameVisible.value = false
    return
  }
  if (!DB_NAME_RE.test(newName.value)) {
    toast.add({ severity: 'error', summary: t('invalid_db_name'), life: 5000 })
    return
  }
  renaming.value = true
  try {
    const res = await api.patch(`/api/config/table/${props.tb}`, {
      old_name: props.tb,
      new_name: newName.value
    })
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t('saved'),
      detail:   api.responseMessage(res, t),
      life: 4000
    })
    if (res.status === 'success') {
      renameVisible.value = false
      emit('renamed', newName.value)
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    renaming.value = false
  }
}

onMounted(load)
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
.cfg-panel-header-actions {
  display: flex;
  gap: 0.5rem;
}
.cfg-loading-center {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 2rem;
  color: var(--p-text-muted-color);
}
.cfg-form-body {
  flex: 1;
  overflow-y: auto;
  padding: 1rem 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}
.cfg-section {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}
.cfg-section-title {
  font-weight: 700;
  font-size: 0.78rem;
  text-transform: uppercase;
  letter-spacing: 0.07em;
  color: var(--p-text-muted-color);
  border-bottom: 1px solid var(--p-content-border-color);
  padding-bottom: 0.35rem;
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.cfg-form-row {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 0.75rem;
}
.cfg-form-field {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  min-width: 0;
}
.cfg-form-field label {
  font-size: 0.8rem;
  font-weight: 500;
  color: var(--p-text-muted-color);
  display: flex;
  align-items: center;
  gap: 0.25rem;
}
.cfg-req { color: var(--p-red-400); font-size: 0.7rem; }

.cfg-input-action {
  display: flex;
  gap: 0.4rem;
  align-items: center;
}

.cfg-switch {
  /* .cfg-form-field is a column flex container — without this the switch
     stretches to the field's full cross-axis width instead of keeping its
     own ~44px track (AntD sets width:auto, so it inherits stretch).
     Switches wrapped in .cfg-input-action don't need this: that row flex
     already keeps them at their natural width. */
  align-self: flex-start;
}

/* Help texts */
.cfg-hint {
  font-size: 0.72rem;
  color: var(--p-text-muted-color);
  line-height: 1.3;
}
.cfg-hint-section {
  margin-top: -0.25rem;
}

/* Danger zone rows */
.cfg-danger-row { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 0.75rem; flex-wrap: wrap; }
.cfg-danger-row .cfg-danger-warn { margin: 0; flex: 1 1 280px; }

.cfg-view-write { display: flex; align-items: center; gap: 0.6rem; margin-top: 0.75rem; flex-wrap: wrap; }
.cfg-view-why { margin-top: 0.6rem; }

/* SQL view definition */
.cfg-view-sql { margin-top: 0.75rem; }
.cfg-view-sql pre {
  max-height: 220px; overflow: auto; padding: 0.6rem; border-radius: 6px;
  background: var(--p-content-hover-background, rgba(127,127,127,.12)); white-space: pre-wrap; font-size: 0.8rem;
}

/* Danger zone */
.cfg-danger-section {
  margin-top: 1rem;
  padding-top: 1rem;
  border-top: 2px solid var(--p-red-200);
}
.cfg-danger-title { color: var(--p-red-400) !important; }
.cfg-danger-warn {
  font-size: 0.85rem;
  color: var(--p-red-600);
  margin: 0;
}

/* Preview fields: reorderable chips */
.preview-chip-list {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}

.preview-chip {
  display: flex;
  align-items: center;
  gap: 0.3rem;
  padding: 0.15rem 0.4rem;
  border: 1px solid var(--p-content-border-color);
  border-radius: 4px;
  background: var(--p-content-background);
  font-size: 0.78rem;
}

.preview-chip.sortable-ghost {
  opacity: 0.4;
  background: var(--p-primary-50, #e8f0fe);
}

.preview-chip .drag-handle {
  color: var(--p-text-muted-color);
  cursor: grab;
  font-size: 0.85rem;
  line-height: 1;
}
.preview-chip .drag-handle:active { cursor: grabbing; }

.preview-chip-label {
  white-space: nowrap;
}

.preview-chip-remove {
  display: flex;
  align-items: center;
  background: none;
  border: none;
  padding: 0;
  margin-left: 0.1rem;
  color: var(--p-text-muted-color);
  cursor: pointer;
  font-size: 0.72rem;
  line-height: 1;
}
.preview-chip-remove:hover { color: var(--p-red-500); }

/* Rename dialog */
.cfg-rename-body {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}
.cfg-rename-body label {
  font-size: 0.82rem;
  color: var(--p-text-muted-color);
}
</style>
