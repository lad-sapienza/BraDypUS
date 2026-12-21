<template>
  <AppLayout>
  <div class="record-view">

    <!-- ── Header ──────────────────────────────────────────────────── -->
    <div class="record-header">
      <div class="record-breadcrumb">
        <router-link :to="backTarget" class="back-link">
          <ArrowLeftOutlined />
          {{ record?.metadata?.tb_label ?? t('data') }}
        </router-link>
        <span v-if="recordTitle" class="sep">/</span>
        <span v-if="recordTitle" class="record-title-text">{{ recordTitle }}</span>
        <span v-if="isNew" class="record-title-text new-badge">{{ t('new_record') }}</span>
        <!-- Frozen by a table lock: only admins can still change it -->
        <ATag v-if="record?.metadata?.locked" color="orange" class="locked-tag" :title="t('grp_locked_hint')">
          <LockOutlined /> {{ t('grp_locked') }}
        </ATag>
      </div>

      <div class="header-actions">
        <!-- Previous / Next within the list the record was opened from -->
        <div v-if="nav && mode === 'read'" class="record-nav">
          <AButton size="small" :disabled="nav.prev === null" :title="t('record_nav_prev')" @click="goToNeighbour(nav.prev)">
            <template #icon><LeftOutlined /></template>
          </AButton>
          <span class="record-nav-pos">{{ t('record_nav_position', { n: nav.index + 1, total: nav.total + (nav.truncated ? '+' : '') }) }}</span>
          <AButton size="small" :disabled="nav.next === null" :title="t('record_nav_next')" @click="goToNeighbour(nav.next)">
            <template #icon><RightOutlined /></template>
          </AButton>
        </div>

        <!-- Template selector (read mode, when there is a choice: hidden when the user's groups assign a single layout) -->
        <ASelect
          v-if="mode === 'read' && showTemplateSelect"
          v-model:value="selectedTemplate"
          :options="templateOptions"
          size="small"
          class="template-select"
          :title="t('template')"
          @change="onTemplateChange"
        />

        <!-- Column count selector (read mode, default layout only) -->
        <ASelect
          v-if="mode === 'read' && record && !hasTemplate"
          :value="selectedCols"
          :options="COL_OPTIONS"
          size="small"
          class="cols-select"
          :title="t('fields_columns')"
          @change="onColsChange"
        />

        <template v-if="mode === 'read' && record">
          <!-- Version history button (only for existing records) -->
          <AButton v-if="!isNew" size="small" @click="versionsDrawerOpen = true">
            <template #icon><HistoryOutlined /></template>
            {{ t('version_history') }}
          </AButton>
          <DbActionMenu v-if="!isNew" :actions="dbActions" :record-id="id" @done="fetchRecord" />
          <AButton
            v-if="!isNew && record.metadata?.can_duplicate"
            size="small"
            :loading="duplicating"
            @click="duplicateRecord"
          >
            <template #icon><CopyOutlined /></template>
            {{ t('duplicate') }}
          </AButton>
          <AButton v-if="record.metadata?.can_edit" type="primary" size="small" :title="`${t('edit')} (E)`" @click="enterEditMode">
            <template #icon><EditOutlined /></template>
            {{ t('edit') }}
          </AButton>
          <AButton v-if="record.metadata?.can_delete" danger size="small" @click="confirmDelete">
            <template #icon><DeleteOutlined /></template>
            {{ t('delete') }}
          </AButton>
        </template>

        <template v-if="mode === 'edit'">
          <AButton type="primary" size="small" :loading="saving" @click="saveRecord(true)">
            <template #icon><CheckOutlined /></template>
            {{ t('save') }}
          </AButton>
          <AButton type="text" size="small" @click="cancelEdit">
            <template #icon><CloseOutlined /></template>
            {{ t('cancel') }}
          </AButton>
        </template>
      </div>
    </div>

    <!-- ── Loading ─────────────────────────────────────────────────── -->
    <div v-if="loading" class="record-loading">
      <ASpin size="large" />
    </div>

    <!-- ── Error ───────────────────────────────────────────────────── -->
    <AAlert v-else-if="fetchError" type="error" :message="fetchError" show-icon class="record-error" />

    <!-- ── Content ─────────────────────────────────────────────────── -->
    <div v-else-if="record" class="record-content" :class="{ 'has-sidebar': hasRightColumn }">

      <!-- ── Left: main data ─────────────────────────────────────── -->
      <div class="record-main">

        <!-- Files (always first, before fields, for visibility) -->
        <fieldset
          v-if="!isNew && (record.files?.length || mode === 'edit')"
          class="record-section"
        >
          <legend>{{ t('files') }}</legend>
          <FileGallery
            :files="record.files ?? []"
            :editMode="mode === 'edit'"
            :recordTb="record.metadata.tb_id"
            :recordId="id"
            @file-uploaded="onFileUploaded"
            @file-deleted="onFileDeleted"
            @files-reordered="onFilesReordered"
            @file-updated="onFileUpdated"
          />
        </fieldset>

        <!-- Template-driven layout (when a template is active) -->
        <template v-if="hasTemplate">
          <TemplateSection
            v-for="(section, idx) in record.schema.template.sections"
            :key="idx"
            :section="section"
            :mode="mode"
            :tb="record.metadata.tb_id"
            :record="record"
            :schema="record.schema"
            :edit-data="editData"
          />
        </template>

        <!-- Default layout (no template) -->
        <template v-else>
          <!-- Core fields -->
          <fieldset class="record-section">
            <legend>{{ record.metadata.tb_label }}</legend>
            <div class="fields-grid" :style="fieldsGridStyle">
              <div
                v-for="fld in visibleCoreFields"
                :key="fld.name"
                class="field-cell"
              >
                <FieldDisplay
                  v-if="mode === 'read'"
                  :schema="fld"
                  :value="record.core[fld.name]"
                />
                <FieldEditor
                  v-else
                  :schema="fld"
                  :tb="record.metadata.tb_id"
                  :modelValue="editData.core[fld.name]"
                  :value-label="record.core[fld.name]?.val_label"
                  @update:modelValue="v => editData.core[fld.name] = v"
                />
              </div>
            </div>
          </fieldset>

          <!-- Plugin sections -->
          <PluginSection
            v-for="(plg, plgTb) in ownSectionPlugins"
            :key="plgTb"
            :schema="record.schema?.plugins?.[plgTb]"
            :plugin="plg"
            :mode="mode"
            :edit-rows="editData.plugins[plgTb] ?? []"
            @update:edit-rows="v => editData.plugins[plgTb] = v"
          />
        </template>

        <!-- Fuzzy date / Chronology plugin -->
        <ChronoSection
          v-if="record.schema?.has_fuzzy_date"
          v-bind="chronoData"
          :editMode="mode === 'edit'"
          @update:chrono="v => Object.assign(editData.core, v)"
        />

        <!-- Pleiades gazetteer-linking plugin -->
        <PleiadesSection
          v-if="record.schema?.has_pleiades"
          v-bind="pleiadesData"
          :editMode="mode === 'edit'"
          @update:pleiades="onPleiadesUpdate"
        />

        <!-- Laser Aided Profiler drawings -->
        <LapDrawingsSection
          v-if="!isNew && hasLap"
          :tb="record.metadata.tb_id"
          :recordId="id"
        />

        <!-- Osteology plugin -->
        <OsteologySection
          v-if="record.schema?.has_osteology"
          :modelValue="osteoData"
          :editMode="mode === 'edit'"
          @update:modelValue="v => editData.core.osteo_data = v"
        />

        <!-- Chronological distribution of related records -->
        <ChronoDensityPanel
          v-if="!isNew"
          :tb="record.metadata.tb_id"
          :id="id"
        />

        <!-- Bibliography (Zotero) -->
        <ZoteroSection
          v-if="record.schema?.has_zotero && (hasBibliography || mode === 'edit')"
          :bibliography="record.bibliography ?? {}"
          :editMode="mode === 'edit'"
          :recordTb="record.metadata.tb_id"
          :recordId="id"
          @bib-added="onBibAdded"
          @bib-deleted="onBibDeleted"
        />

        <!-- Stratigraphic Relations (RS) — only when RS plugin is enabled -->
        <RsSection
          v-if="record.schema?.rs && !isNew"
          :rs="record.rs ?? {}"
          :schema="record.schema"
          :core="record.core"
          :mode="mode"
          :tb="record.metadata.tb_id"
          :record_id="id"
          @rs-updated="fetchRecord"
        />

      </div>

      <!-- ── Right: service strip (links + geodata only) ──────────── -->
      <div v-if="hasRightColumn" class="record-sidebar">

        <!-- Links & Backlinks (count-based, from table config) -->
        <fieldset
          v-if="hasLinks"
          class="record-section"
        >
          <legend>{{ t('linked_records') }}</legend>
          <ul class="links-list">
            <li v-for="(link, linkTb) in record.links" :key="linkTb">
              <router-link :to="`/${route.params.app}/data?tb=${linkTb}&filter=${encodeURIComponent(JSON.stringify(link.filter))}`">
                {{ link.tb_label }}
                <ATag>{{ link.tot }}</ATag>
              </router-link>
            </li>
            <li v-for="(bl, blTb) in record.backlinks" :key="'bl_' + blTb">
              <router-link :to="`/${route.params.app}/data?tb=${bl.tb_id}&filter=${encodeURIComponent(JSON.stringify(bl.filter))}`">
                ← {{ bl.tb_label }}
                <ATag>{{ bl.tot }}</ATag>
              </router-link>
            </li>
          </ul>
        </fieldset>

        <!-- Manual links (individual record-to-record links via userlinks table) -->
        <ManualLinksSection
          v-if="hasManualLinks || mode === 'edit'"
          :links="record.manualLinks ?? {}"
          :editMode="mode === 'edit'"
          :recordTb="record.metadata.tb_id"
          :recordId="id"
          :recordLabel="recordTitle"
          @link-added="onLinkAdded"
          @link-deleted="onLinkDeleted"
        />

        <!-- Geodata -->
        <GeodataSection
          v-if="record.schema?.has_geodata && (hasGeodata || mode === 'edit')"
          :geodata="record.geodata ?? {}"
          :editMode="mode === 'edit'"
          :recordTb="record.metadata.tb_id"
          :recordId="id"
          @geodata-changed="fetchRecord"
        />

      </div>

    </div>

  </div>

  <!-- ── Plugin-delete confirmation dialog ───────────────────────── -->
  <AModal
    v-model:open="pluginDeleteDialog.visible"
    :title="t('delete')"
    width="420px"
  >
    <div class="plugin-delete-body">
      <WarningOutlined class="plugin-delete-icon" />
      <template v-if="pluginDeleteDialog.plugins.length">
        <p>{{ t('confirm_delete_record_with_plugins') }}</p>
        <ul class="plugin-delete-list">
          <li v-for="plg in pluginDeleteDialog.plugins" :key="plg.tb">
            <strong>{{ plg.label }}</strong>
            <span class="plugin-delete-count">{{ plg.count }}</span>
          </li>
        </ul>
        <p class="plugin-delete-hint">{{ t('confirm_delete_plugins_hint') }}</p>
      </template>
      <p v-else>{{ t('confirm_delete_record') }}</p>

      <!-- Files only this record uses: delete them too, or keep them (they become orphans) -->
      <div v-if="pluginDeleteDialog.files.length" class="delete-files" data-test="delete-files">
        <p class="delete-files-title">{{ t('confirm_delete_record_files') }}</p>
        <div class="delete-files-bulk">
          <AButton size="small" @click="setAllChoices(pluginDeleteDialog.choices, 'keep')">{{ t('files_keep_all') }}</AButton>
          <AButton size="small" danger @click="setAllChoices(pluginDeleteDialog.choices, 'delete')">{{ t('files_delete_all') }}</AButton>
        </div>
        <ul class="delete-files-list">
          <li v-for="f in pluginDeleteDialog.files" :key="f.id">
            <img v-if="f.is_image" :src="thumbSrc(f, '')" class="delete-files-thumb" alt="" @error="onThumbError($event, f)" />
            <span class="delete-files-name" :title="`${f.filename}.${f.ext}`">{{ f.filename }}.{{ f.ext }}</span>
            <ARadio.Group v-model:value="pluginDeleteDialog.choices[f.id]" size="small" button-style="solid">
              <ARadio.Button value="keep">{{ t('file_keep') }}</ARadio.Button>
              <ARadio.Button value="delete">{{ t('file_delete') }}</ARadio.Button>
            </ARadio.Group>
          </li>
        </ul>
        <p class="plugin-delete-hint">{{ t('files_keep_hint') }}</p>
      </div>
    </div>
    <template #footer>
      <AButton type="text" @click="pluginDeleteDialog.visible = false">{{ t('cancel') }}</AButton>
      <AButton danger :loading="pluginDeleteDialog.deleting" @click="doDeleteWithPlugins">
        <template #icon><DeleteOutlined /></template>
        {{ pluginDeleteDialog.plugins.length ? t('delete_plugins_and_record') : t('delete') }}
      </AButton>
    </template>
  </AModal>

  <!-- ── Version history drawer ──────────────────────────────────── -->
  <RecordVersionsDrawer
    v-if="record && !isNew"
    v-model="versionsDrawerOpen"
    :tb="record.metadata.tb_id"
    :recordId="id"
    :fieldSchemas="record.schema?.fields ?? []"
    @restored="fetchRecord"
  />

  </AppLayout>
</template>

<script setup>
import { ArrowLeftOutlined, CheckOutlined, CloseOutlined, CopyOutlined, DeleteOutlined, EditOutlined, HistoryOutlined, LeftOutlined, LockOutlined, RightOutlined, WarningOutlined } from '@ant-design/icons-vue'
import { ref, computed, watch, reactive, onMounted, onUnmounted, provide } from 'vue'
import { useRoute, useRouter, onBeforeRouteLeave } from 'vue-router'
import { useToast, useConfirm } from '@/composables/useNotify'
import AppLayout      from '@/components/AppLayout.vue'
import {
  Button as AButton,
  Modal as AModal,
  Tag as ATag,
  Alert as AAlert,
  Spin as ASpin,
  Select as ASelect,
  Radio as ARadio
} from 'ant-design-vue'
import { api }        from '@/api'
import { thumbSrc, onThumbError } from '@/utils/thumbUrl'
import { choicesFor, setAll as setAllChoices, filesParam, summary as filesSummary } from '@/utils/deleteFiles'
import { useI18n }    from '@/i18n'
import { appStorage } from '@/utils/storage'
import { useListNavigation } from '@/stores/listNavigation'
import FieldDisplay    from '@/components/record/FieldDisplay.vue'
import FieldEditor     from '@/components/record/FieldEditor.vue'
import { initialValue }  from '@/utils/allowedValues'
import PluginSection   from '@/components/record/PluginSection.vue'
import TemplateSection    from '@/components/record/TemplateSection.vue'
import { resolveTemplateChoice } from '@/utils/groupLayouts'
import FileGallery        from '@/components/record/FileGallery.vue'
import RsSection              from '@/components/record/RsSection.vue'
import ManualLinksSection     from '@/components/record/ManualLinksSection.vue'
import GeodataSection         from '@/components/record/GeodataSection.vue'
import ZoteroSection          from '@/components/record/ZoteroSection.vue'
import ChronoSection          from '@/components/record/ChronoSection.vue'
import PleiadesSection        from '@/components/record/PleiadesSection.vue'
import LapDrawingsSection     from '@/components/record/LapDrawingsSection.vue'
import OsteologySection       from '@/components/record/osteology/OsteologySection.vue'
import ChronoDensityPanel     from '@/components/record/ChronoDensityPanel.vue'
import RecordVersionsDrawer   from '@/components/record/RecordVersionsDrawer.vue'
import DbActionMenu           from '@/components/dbactions/DbActionMenu.vue'
import { useDbActions }       from '@/composables/useDbActions'
import { validateField, initialBoolean } from '@/utils/fieldValidation'
import { isEditShortcut }     from '@/utils/recordShortcuts'
import { editableRowFields }  from '@/utils/pluginRows'

const { t }   = useI18n()
const route   = useRoute()
const router  = useRouter()
const toast   = useToast()
const confirm = useConfirm()
const { responseMessage } = api

// ── Route params ────────────────────────────────────────────────
const tb = computed(() => route.params.tb)
const id = computed(() => route.params.id === 'new' ? null : route.params.id)
const isNew = computed(() => !id.value)

const hasLap = computed(() => Object.values(record.value?.schema?.plugins ?? {}).some(p => p.lap))
// The LAP table has no section of its own: its data are shown beside the drawings.
const ownSectionPlugins = computed(() => Object.fromEntries(
  Object.entries(record.value?.plugins ?? {}).filter(([name]) => !record.value.schema?.plugins?.[name]?.lap)
))
const { actions: dbActions } = useDbActions(tb, 'record')

/**
 * Where the back-link returns to.
 * If DataView passed ?back=<fullPath> (including filter params), honour it.
 * Otherwise fall back to the plain table view.
 */
const backTarget = computed(() => {
  const back = route.query.back
  if (back) return back
  return `/${route.params.app}/data?tb=${tb.value}`
})

// ── Previous / Next (list the record was opened from) ───────────
const listNav = useListNavigation()

// Context is tied to the list URL in ?back=, so a record opened from anywhere
// else (a link, a map popup, a bookmark) shows no bar.
const nav = computed(() =>
  id.value ? listNav.recordNeighbours(tb.value, route.query.back ?? null, id.value) : null
)

function loadListNavigation() {
  if (id.value && route.query.back) listNav.ensureRecordIds(tb.value, route.query.back)
}

// replace, not push: browser Back and the "back to list" link keep returning
// to the list instead of stepping through every record visited.
function goToNeighbour(targetId) {
  if (targetId === null || mode.value !== 'read') return
  router.replace({
    path:  `/${route.params.app}/record/${encodeURIComponent(tb.value)}/${targetId}`,
    query: route.query,
  })
}

// ← / → only when nothing is being typed or focused (the page body, or the
// Previous/Next buttons themselves) — never steals arrows from a field/slider.
function handleNavShortcut(e) {
  if (e.metaKey || e.ctrlKey || e.altKey || e.shiftKey) return
  if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return
  if (!nav.value || mode.value !== 'read') return
  const el = e.target
  if (el !== document.body && !(el instanceof Element && el.closest('.record-nav'))) return
  e.preventDefault()
  goToNeighbour(e.key === 'ArrowLeft' ? nav.value.prev : nav.value.next)
}

// E opens the record in edit mode — same focus rule as the arrows above: only
// from the page body (or the record navigation), never from a field, a modal
// or a drawer, so typing an "e" is never intercepted.
function handleEditShortcut(e) {
  const el = e.target
  const focusFree = el === document.body || (el instanceof Element && !!el.closest('.record-nav'))
  if (!isEditShortcut(e, {
    mode:      mode.value,
    canEdit:   !!record.value?.metadata?.can_edit,
    hasRecord: !!record.value,
    focusFree,
  })) return
  e.preventDefault()
  enterEditMode()
}

// ── State ────────────────────────────────────────────────────────
const record       = ref(null)
const mode         = ref('read')
const loading      = ref(false)
const saving       = ref(false)
const fetchError   = ref(null)
const pendingEditMode = ref(false)
const versionsDrawerOpen = ref(false)
const duplicating        = ref(false)

/** Set to true on a failed save attempt so all FieldEditors show their errors */
const forceValidate = ref(false)
provide('forceValidate', forceValidate)

// Reactive edit data: flat values only (not the full {name,label,val} objects)
const editData = reactive({ core: {}, plugins: {} })

// Chrono values: in edit mode use flat editData; in read mode unwrap record.core
const chronoData = computed(() => {
  if (mode.value === 'edit') {
    return {
      from:      editData.core.chrono_from      ?? null,
      to:        editData.core.chrono_to        ?? null,
      label:     editData.core.chrono_label     ?? null,
      certainty: editData.core.chrono_certainty ?? null,
      period:    editData.core.chrono_period    ?? null,
    }
  }
  const c = record.value?.core ?? {}
  return {
    from:      c.chrono_from?.val      ?? null,
    to:        c.chrono_to?.val        ?? null,
    label:     c.chrono_label?.val     ?? null,
    certainty: c.chrono_certainty?.val ?? null,
    period:    c.chrono_period?.val    ?? null,
  }
})

// Osteology data: in edit mode use flat editData; in read mode unwrap record.core
const osteoData = computed(() =>
  mode.value === 'edit'
    ? (editData.core.osteo_data ?? null)
    : (record.value?.core?.osteo_data?.val ?? null)
)

// Pleiades values: in edit mode use flat editData; in read mode unwrap record.core
const pleiadesData = computed(() => {
  if (mode.value === 'edit') {
    return {
      pleiadesId: editData.core.pleiades_id        ?? null,
      label:      editData.core.pleiades_label     ?? null,
      altLabel:   editData.core.pleiades_alt_label ?? null,
    }
  }
  const c = record.value?.core ?? {}
  return {
    pleiadesId: c.pleiades_id?.val        ?? null,
    label:      c.pleiades_label?.val     ?? null,
    altLabel:   c.pleiades_alt_label?.val ?? null,
  }
})

// Pleiades geometry: transient state, never a persisted column — set when the
// user selects/removes a place in PleiadesSection, consumed once by
// savePleiadesGeometry() right after the record itself is saved (only then
// is the record's real id known for a brand-new record — same two-step
// pattern FileGallery/ManualLinksSection already use).
const pleiadesReprPoint    = ref(null)
const pleiadesGeometryDirty = ref(false)

function onPleiadesUpdate(v) {
  const { _reprPoint, _removed, ...core } = v
  Object.assign(editData.core, core)
  if (_removed) {
    pleiadesReprPoint.value     = null
    pleiadesGeometryDirty.value = true
  } else if (_reprPoint) {
    pleiadesReprPoint.value     = _reprPoint
    pleiadesGeometryDirty.value = true
  }
}

async function savePleiadesGeometry(recordId) {
  if (!record.value?.schema?.has_pleiades || !pleiadesGeometryDirty.value) return

  try {
    const geoId = editData.core.pleiades_geo_id || null

    if (!editData.core.pleiades_id) {
      // Link removed — "pulizia totale": erase the geometry, then null out
      // the bookkeeping column (fields themselves were already nulled by
      // PleiadesSection into editData.core before the main save happened).
      if (geoId) {
        await api.delete('/api/geoface/feature', { ids: [geoId] })
        editData.core.pleiades_geo_id = null
        await api.post(`/api/record/${tb.value}`, { id: recordId, core: { pleiades_geo_id: null }, plugins: {} })
      }
    } else if (pleiadesReprPoint.value) {
      const geometry = { type: 'Point', coordinates: pleiadesReprPoint.value }
      if (geoId) {
        await api.put('/api/geoface/feature', { geodata: [{ id: geoId, geometry }] })
      } else {
        const res = await api.post('/api/geoface/feature', { tb: tb.value, id: recordId, geometry })
        if (res.geo_id) {
          editData.core.pleiades_geo_id = res.geo_id
          await api.post(`/api/record/${tb.value}`, { id: recordId, core: { pleiades_geo_id: res.geo_id }, plugins: {} })
        }
      }
    }

    pleiadesGeometryDirty.value = false
  } catch (e) {
    toast.add({ severity: 'error', summary: t('generic_error'), detail: t('pleiades_api_error'), life: 5000 })
  }
}

// ── Derived ─────────────────────────────────────────────────────
const CHRONO_FIELDS    = new Set(['chrono_from', 'chrono_to', 'chrono_label', 'chrono_certainty', 'chrono_period'])
const OSTEO_FIELDS     = new Set(['osteo_data'])
const PLEIADES_FIELDS  = new Set(['pleiades_id', 'pleiades_label', 'pleiades_alt_label', 'pleiades_geo_id'])

const visibleCoreFields = computed(() =>
  (record.value?.schema?.fields ?? []).filter(f =>
    !f.hide && !CHRONO_FIELDS.has(f.name) && !OSTEO_FIELDS.has(f.name) && !PLEIADES_FIELDS.has(f.name)
  )
)

const recordTitle = computed(() => {
  if (!record.value) return null
  const idFld = record.value.metadata?.id_field
  if (!idFld || !record.value.core?.[idFld]) return null
  const v = record.value.core[idFld]
  const raw = v?.val_label ?? v?.val
  return raw != null ? String(raw) : null
})

const hasLinks = computed(() =>
  Object.keys(record.value?.links ?? {}).length > 0 ||
  Object.keys(record.value?.backlinks ?? {}).length > 0
)

// Manual links
const hasManualLinks = computed(() =>
  Object.keys(record.value?.manualLinks ?? {}).length > 0
)

// Bibliography (Zotero)
const hasBibliography = computed(() =>
  Object.keys(record.value?.bibliography ?? {}).length > 0
)

const hasGeodata = computed(() => {
  const g = record.value?.geodata
  return g && (Array.isArray(g) ? g.length > 0 : Object.keys(g).length > 0)
})

// True only when the user has actually modified at least one value since entering
// edit mode — used to avoid false-positive "unsaved changes" warnings.
const hasActualChanges = computed(() => {
  if (!record.value || mode.value !== 'edit') return false
  // Core fields
  for (const [fld, val] of Object.entries(editData.core)) {
    if (val !== (record.value.core[fld]?.val ?? null)) return true
  }
  // Plugin rows: any new/deleted row is a definite change
  for (const [plgTb, rows] of Object.entries(editData.plugins)) {
    if (rows.some(r => r._isNew || r._delete)) return true
    const origData = record.value.plugins[plgTb]?.data ?? {}
    const origRows = Array.isArray(origData) ? origData : Object.values(origData)
    for (const row of rows) {
      const orig = origRows.find(r => String(r.id?.val) === String(row.id))
      if (!orig) return true
      for (const [k, v] of Object.entries(row.fields)) {
        if (v !== (orig[k]?.val ?? null)) return true
      }
    }
  }
  return false
})

const hasRightColumn = computed(() => {
  if (!record.value) return false
  const r = record.value
  const m = mode.value
  return hasLinks.value
    || hasManualLinks.value || m === 'edit'
    || (r.schema?.has_geodata && (hasGeodata.value || m === 'edit'))
})
/** True when the loaded record includes a valid resolved template. */
const hasTemplate = computed(() => !!record.value?.schema?.template)

// ── Column count preference ───────────────────────────────────────
const COL_OPTIONS = [
  { label: '2 col.',  value: 2    },
  { label: '3 col.',  value: 3    },
  { label: '4 col.',  value: 4    },
  { label: 'Auto',    value: null },
]

/**
 * When a fixed column count is selected, override grid-template-columns
 * directly with repeat(N, 1fr) — exact and gap-safe.
 * When Auto (null), leave blank so the CSS auto-fill rule applies.
 */
const fieldsGridStyle = computed(() =>
  selectedCols.value !== null
    ? { 'grid-template-columns': `repeat(${selectedCols.value}, 1fr)` }
    : {}
)

// Per-app key (bdus:<app>:record:cols:<tb>) — see utils/storage.js. Keeps one
// database's layout prefs from bleeding into another's same-named table.
function colsStorageKey(tbName) { return `record:cols:${tbName}` }

/** null = Auto (current browser-driven auto-fill behaviour) */
const selectedCols = ref(3)

function loadColsPreference() {
  if (!tb.value) return
  const saved = appStorage.get(colsStorageKey(tb.value))
  if (saved === null) {
    selectedCols.value = 3   // sensible default
    return
  }
  selectedCols.value = saved === 'null' ? null : Number(saved)
}

function onColsChange(val) {
  selectedCols.value = val
  // Auto is stored as 'null': removing the key would make it fall back to the default (3)
  appStorage.set(colsStorageKey(tb.value), String(val))
}

// ── Template selection ────────────────────────────────────────────
const availableTemplates = ref([])   // string[] — names returned by getTemplates

function tplStorageKey(tbName) { return `record:template:${tbName}` }

const selectedTemplate = ref(null)   // currently chosen template name or null

// Layouts assigned by the user's groups: no "default layout" entry, and a single
// one is not a choice. Interface convenience only; the server enforces the same.
const allowDefaultTemplate = ref(true)
const showTemplateSelect   = ref(false)

const templateOptions = computed(() => [
  ...(allowDefaultTemplate.value ? [{ label: t('default_layout'), value: null }] : []),
  ...availableTemplates.value.map(name => ({ label: name, value: name })),
])

async function loadAvailableTemplates() {
  if (!tb.value) return
  try {
    const res = await api.get(`/api/record/${tb.value}/templates`)
    const saved  = appStorage.get(tplStorageKey(tb.value))
    const choice = resolveTemplateChoice(res, saved)
    availableTemplates.value   = choice.templates
    allowDefaultTemplate.value = choice.allowDefault
    showTemplateSelect.value   = choice.showSelect
    selectedTemplate.value     = choice.selected
  } catch { /* non-fatal */ }
}

function onTemplateChange(val) {
  if (val) {
    appStorage.set(tplStorageKey(tb.value), val)
  } else {
    appStorage.remove(tplStorageKey(tb.value))
  }
  fetchRecord()
}

// ── Load record ─────────────────────────────────────────────────
async function fetchRecord() {
  if (!tb.value) return
  loading.value = true
  fetchError.value = null
  try {
    // Priority: selectedTemplate state > URL param (for direct links)
    const tplParam = selectedTemplate.value ?? route.query.template ?? null
    const queryParams = tplParam ? { template: tplParam } : {}

    const recordPath = id.value
      ? `/api/record/${tb.value}/${id.value}`
      : `/api/record/${tb.value}/new`
    const res = await api.get(recordPath, queryParams)

    if (res.status === 'error') {
      fetchError.value = responseMessage(res, t)
      return
    }
    record.value = res

    // Warn if a template was requested but could not be loaded/validated
    if (res.schema?.template_errors) {
      toast.add({
        severity: 'warn',
        summary:  t('template') ?? 'Template',
        detail:   res.schema.template_errors[0],
        life:     5000,
      })
    }

    // If add_new, enter edit mode immediately; or re-enter after CMD+S on a new record
    if (isNew.value) enterEditMode()
    else if (pendingEditMode.value) { pendingEditMode.value = false; enterEditMode() }

  } catch (e) {
    fetchError.value = e.message
  } finally {
    loading.value = false
  }
}

// ── Edit mode ────────────────────────────────────────────────────
function enterEditMode() {
  if (!record.value) return

  // Populate editData.core with current values
  Object.keys(record.value.core).forEach(fld => {
    editData.core[fld] = record.value.core[fld]?.val ?? null
  })

  // A new record starts from what the group rules allow
  if (isNew.value) {
    (record.value.schema?.fields ?? []).forEach(f => {
      if (f.name in editData.core) editData.core[f.name] = initialBoolean(f, initialValue(f, editData.core[f.name]))
    })
  }

  // Discard any leftover transient Pleiades geometry state from a previous edit
  pleiadesReprPoint.value     = null
  pleiadesGeometryDirty.value = false

  // Populate editData.plugins
  Object.keys(record.value.plugins).forEach(plgTb => {
    const plgData = record.value.plugins[plgTb]?.data ?? {}
    const rows = (Array.isArray(plgData) ? plgData : Object.values(plgData)).map(row => {
      const fields = editableRowFields(row, record.value.schema?.plugins?.[plgTb]?.fields)
      return {
        _uid:    row.id?.val ?? Math.random(),
        _delete: false,
        _isNew:  false,
        id:      row.id?.val ?? null,
        fields,
      }
    })
    editData.plugins[plgTb] = rows
  })

  mode.value = 'edit'
}

function cancelEdit() {
  forceValidate.value = false
  mode.value = 'read'
}

// ── Validation ────────────────────────────────────────────────────

/** True if the value fails the field's client-side rules (shared with FieldEditor). */
function fieldHasClientError(fld, value) {
  return validateField(fld, value) !== null
}

/**
 * Collects labels of all fields that fail client-side validation.
 * Returns an empty array if everything is valid.
 */
function collectValidationErrors() {
  const bad = []

  // Core fields
  for (const fld of visibleCoreFields.value) {
    if (fieldHasClientError(fld, editData.core[fld.name])) {
      bad.push(fld.label)
    }
  }

  // Plugin fields
  for (const [plgTb, rows] of Object.entries(editData.plugins)) {
    const plgFields = record.value?.schema?.plugins?.[plgTb]?.fields ?? []
    const plgLabel  = record.value?.schema?.plugins?.[plgTb]?.label ?? plgTb
    for (const row of rows.filter(r => !r._delete)) {
      for (const fld of plgFields) {
        if (fieldHasClientError(fld, row.fields[fld.name])) {
          bad.push(`${plgLabel} → ${fld.label}`)
        }
      }
    }
  }

  return bad
}

// ── Save ─────────────────────────────────────────────────────────
async function saveRecord(keepEditMode = false) {
  // Pre-save validation
  const errors = collectValidationErrors()
  if (errors.length) {
    forceValidate.value = true
    toast.add({
      severity: 'warn',
      summary:  t('validation_error'),
      detail:   `${t('required_fields_missing')}: ${errors.join(', ')}`,
      life:     6000,
    })
    return
  }

  forceValidate.value = false
  saving.value = true
  try {
    // Build plugins payload: only rows that have changed, been deleted, or are new
    const pluginsPayload = {}
    for (const [plgTb, rows] of Object.entries(editData.plugins)) {
      const plgRows = rows.map(row => ({
        id:      row.id ?? null,
        _delete: row._delete ?? false,
        _isNew:  row._isNew  ?? false,
        fields:  row.fields  ?? {},
      }))
      if (plgRows.length) pluginsPayload[plgTb] = plgRows
    }

    const payload = {
      id:      id.value ?? null,
      core:    { ...editData.core },
      plugins: pluginsPayload,
    }

    const res = await api.post(`/api/record/${tb.value}`, payload)

    if (res.status === 'error') {
      if (res.code === 'validation_failed' && res.errors?.length) {
        // Server-side validation errors (no_dupl, valid_wkt, …) — show field list
        forceValidate.value = true
        const labels = res.errors.map(e => e.label).join(', ')
        toast.add({
          severity: 'warn',
          summary:  t('validation_error'),
          detail:   `${t('validation_server_errors')}: ${labels}`,
          life:     8000,
        })
      } else {
        toast.add({ severity: 'error', summary: t('generic_error'), detail: responseMessage(res, t), life: 5000 })
      }
      return
    }

    toast.add({ severity: 'success', summary: t('saved'), detail: t(res.code), life: 3000 })
    forceValidate.value = false

    if (!id.value && res.id) {
      // New record: the id is only known now — resolve any pending Pleiades
      // geometry write before navigating away (same reason FileGallery/
      // ManualLinksSection wait for res.id before their own follow-up calls).
      await savePleiadesGeometry(res.id)
      if (keepEditMode) pendingEditMode.value = true
      router.replace(`/${route.params.app}/record/${tb.value}/${res.id}`)
    } else {
      // Existing record: reload to reflect server-side computed values
      await savePleiadesGeometry(id.value)
      if (!keepEditMode) mode.value = 'read'
      await fetchRecord()
      if (keepEditMode) enterEditMode()
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: t('generic_error'), detail: e.message, life: 5000 })
  } finally {
    saving.value = false
  }
}

// ── Duplicate ─────────────────────────────────────────────────────
async function duplicateRecord() {
  duplicating.value = true
  try {
    const res = await api.post(`/api/record/${tb.value}/${id.value}/duplicate`)
    if (res.status === 'error') {
      toast.add({ severity: 'error', summary: t('generic_error'), detail: responseMessage(res, t), life: 5000 })
      return
    }
    toast.add({ severity: 'success', summary: t('duplicate'), detail: t('success_duplicated'), life: 3000 })
    router.push(`/${route.params.app}/record/${tb.value}/${res.id}`)
  } catch (e) {
    toast.add({ severity: 'error', summary: t('generic_error'), detail: e.message, life: 5000 })
  } finally {
    duplicating.value = false
  }
}

// ── Delete (two-step: check plugins first) ────────────────────────
const pluginDeleteDialog = reactive({
  visible:  false,
  plugins:  [],
  files:    [],   // files only this record uses: the user decides for each one
  choices:  {},   // fileId -> 'keep' | 'delete'
  deleting: false,
})

async function confirmDelete() {
  const simpleConfirm = () => confirm.require({
    message:  t('confirm_delete_record'),
    header:   t('delete'),
    icon:     'pi pi-exclamation-triangle',
    severity: 'danger',
    accept:   doDelete,
  })

  try {
    // What would be left behind: plugin rows, and files only this record uses
    const [res, filesRes] = await Promise.all([
      api.get(`/api/record/${tb.value}/check-plugins-before-delete`, { id: id.value }),
      api.get(`/api/record/${tb.value}/files-before-delete`, { id: id.value }).catch(() => null),
    ])
    if (res.status !== 'success') throw new Error()

    const plugins = res.plugins ?? []
    const files   = filesRes?.status === 'success' ? (filesRes.files ?? []) : []

    if (plugins.length === 0 && files.length === 0) {
      // Nothing hangs off it → simple confirm
      simpleConfirm()
    } else {
      // Plugin rows and/or files → the enhanced dialog (files start on "keep")
      pluginDeleteDialog.plugins = plugins
      pluginDeleteDialog.files   = files
      pluginDeleteDialog.choices = choicesFor(files)
      pluginDeleteDialog.visible = true
    }
  } catch {
    // If the check fails, fall back to simple confirm (files are then kept)
    simpleConfirm()
  }
}

async function doDelete() {
  try {
    const res = await api.delete(`/api/record/${tb.value}/${id.value}`)
    if (res.status === 'error') {
      toast.add({ severity: 'error', summary: t('generic_error'), detail: responseMessage(res, t), life: 5000 })
      return
    }
    toast.add({ severity: 'success', summary: t('delete'), detail: t('all_record_deleted'), life: 3000 })
    router.push(backTarget.value)
  } catch (e) {
    toast.add({ severity: 'error', summary: t('generic_error'), detail: e.message, life: 5000 })
  }
}

async function doDeleteWithPlugins() {
  pluginDeleteDialog.deleting = true
  try {
    // 1. Delete all plugin rows (only when there are some)
    if (pluginDeleteDialog.plugins.length) {
      await api.delete(`/api/record/${tb.value}/${id.value}/plugins`)
    }
    // 2. Delete the main record, with the answer about its files
    const res = await api.delete(`/api/record/${tb.value}/${id.value}`, {
      files: filesParam(pluginDeleteDialog.files, pluginDeleteDialog.choices),
    })
    pluginDeleteDialog.visible = false
    if (res.status === 'error') {
      toast.add({ severity: 'error', summary: t('generic_error'), detail: responseMessage(res, t), life: 5000 })
      return
    }
    toast.add({ severity: 'success', summary: t('delete'), detail: t('all_record_deleted'), life: 3000 })
    if (res.orphaned_files?.length) {
      toast.add({ severity: 'info', summary: t('files'), detail: `${t('files_left_orphans')}: ${res.orphaned_files.length}`, life: 6000 })
    }
    router.push(backTarget.value)
  } catch (e) {
    toast.add({ severity: 'error', summary: t('generic_error'), detail: e.message, life: 5000 })
  } finally {
    pluginDeleteDialog.deleting = false
  }
}

// ── File events (from FileGallery in edit mode) ───────────────────
/**
 * A file was successfully uploaded: add it optimistically to the local files array
 * so the gallery refreshes without a full record reload.
 */
function onFileUploaded(newFile) {
  if (record.value) {
    record.value.files = [...(record.value.files ?? []), newFile]
  }
}

/**
 * A file was successfully deleted: remove it from the local files array.
 */
function onFileDeleted(fileId) {
  if (record.value) {
    record.value.files = (record.value.files ?? []).filter(f => f.id !== fileId)
  }
}

/**
 * The metadata (or binary) of a file was edited in the drawer: merge it into the local file, so the
 * gallery shows it without a reload. Unsaved edits of the record itself are left alone.
 */
function onFileUpdated({ id, changes }) {
  if (record.value) {
    record.value.files = (record.value.files ?? []).map(f => (f.id === id ? { ...f, ...changes } : f))
  }
}

/**
 * Files were reordered via drag-and-drop: update the local array so view-mode
 * reflects the new order immediately without a full record reload.
 */
function onFilesReordered(newFiles) {
  if (record.value) {
    record.value.files = newFiles
  }
}

// ── Manual link events (from ManualLinksSection) ──────────────────
function onLinkAdded(link) {
  if (record.value) {
    record.value.manualLinks = {
      ...(record.value.manualLinks ?? {}),
      [link.key]: link,
    }
  }
}

function onLinkDeleted(linkKey) {
  if (record.value?.manualLinks) {
    const updated = { ...record.value.manualLinks }
    delete updated[linkKey]
    record.value.manualLinks = updated
  }
}

// ── Bibliography events (from ZoteroSection) ──────────────────────
function onBibAdded(newEntry) {
  if (record.value) {
    record.value.bibliography = {
      ...(record.value.bibliography ?? {}),
      [newEntry.id]: newEntry,
    }
  }
}

function onBibDeleted(entryId) {
  if (record.value?.bibliography) {
    const updated = { ...record.value.bibliography }
    delete updated[entryId]
    record.value.bibliography = updated
  }
}

// ── Unsaved changes guard ─────────────────────────────────────────
onBeforeRouteLeave((_to, _from) => {
  if (mode.value !== 'edit' || !hasActualChanges.value) {
    return true
  }
  return new Promise((resolve) => {
    confirm.require({
      message:  t('unsaved_changes_warning'),
      header:   t('unsaved_changes'),
      icon:     'pi pi-exclamation-triangle',
      severity: 'warn',
      accept:   () => resolve(true),
      reject:   () => resolve(false),
    })
  })
})

// ── Keyboard shortcut: CMD+S / CTRL+S → save and stay in edit ────
function handleSaveShortcut(e) {
  if ((e.metaKey || e.ctrlKey) && e.key === 's' && mode.value === 'edit' && !saving.value) {
    e.preventDefault()
    saveRecord(true)
  }
}

// ── Init ──────────────────────────────────────────────────────────
onMounted(async () => {
  window.addEventListener('keydown', handleSaveShortcut)
  window.addEventListener('keydown', handleNavShortcut)
  window.addEventListener('keydown', handleEditShortcut)
  loadListNavigation()
  await loadAvailableTemplates()
  loadColsPreference()
  fetchRecord()
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleSaveShortcut)
  window.removeEventListener('keydown', handleNavShortcut)
  window.removeEventListener('keydown', handleEditShortcut)
})

// Reload when route params change (navigating record→record)
// Re-load templates too if the table changes (tb is part of the route)
watch(() => route.params.tb, async () => {
  loadListNavigation()
  await loadAvailableTemplates()
  loadColsPreference()
  fetchRecord()
})
watch(() => route.params.id, fetchRecord)
</script>

<style scoped>
.record-nav {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-right: 8px;
}
.record-nav-pos {
  font-size: 12px;
  color: var(--ant-color-text-secondary, #666);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.record-view {
  display: flex;
  flex-direction: column;
  /* `flex: 1` alone is a no-op here: .main-content (AppLayout.vue) isn't
     display:flex, so this element never actually gets a flex context to
     grow within — it was just sizing to its own content. Since main-content
     DOES have a real, definite height (calc(100vh - 48px)), `height: 100%`
     resolves against that directly and gives .record-content a genuine box
     to scroll inside, leaving .record-header fixed above it. */
  flex: 1;
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

/* ── Header ── */
.record-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  flex-shrink: 0;
  padding: 0.6rem 1.25rem;
  border-bottom: 1px solid var(--p-content-border-color);
  flex-wrap: wrap;
}

.record-breadcrumb {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  font-size: 0.9rem;
}
.back-link { color: var(--p-primary-color); text-decoration: none; }
.back-link:hover { text-decoration: underline; }
.sep { color: var(--p-text-muted-color); }
.record-title-text { font-weight: 600; }
.new-badge {
  background: var(--p-highlight-background);
  color: var(--p-primary-700);
  border-radius: 4px;
  padding: 0.1rem 0.4rem;
  font-size: 0.78rem;
}

.header-actions {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  flex-wrap: wrap;
}

.template-select { width: 140px; }
.cols-select      { width: 90px; }

/* ── Loading / Error ── */
.record-loading {
  display: flex;
  justify-content: center;
  align-items: center;
  flex: 1;
}
.record-error { margin: 1rem; }

/* ── Content ── */
.record-content {
  flex: 1;
  min-height: 0; /* classic flexbox trap (see AppLayout.vue) — without this the
                    flex item grows to fit its content instead of respecting
                    .record-view's height, so overflow-y:auto never kicks in */
  overflow-y: auto;
  padding: 1rem 1.25rem 2rem;
  width: 100%;
  max-width: 1200px;
  margin-inline: auto;
  box-sizing: border-box;
  /* Single-column default */
  display: grid;
  grid-template-columns: 1fr;
  align-items: start;
  gap: 1rem;
}

.record-content.has-sidebar {
  grid-template-columns: 1fr 300px;
  column-gap: 1.5rem;
  row-gap: 0;
}

.record-main {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-width: 0;
}

.record-sidebar {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-width: 0;
  position: sticky;
  top: 1rem;
  max-height: calc(100dvh - 7rem);
  overflow-y: auto;
  padding-bottom: 1rem;
}

@media (max-width: 800px) {
  .record-content.has-sidebar {
    grid-template-columns: 1fr;
  }
  .record-sidebar {
    position: static;
    max-height: none;
    overflow-y: visible;
  }
}

/* ── Fields grid ── */
/*
 * Default: auto-fill at ≥280px per column.
 * A fixed column count is applied via inline style (repeat(N, 1fr))
 * which overrides this declaration — cleaner and gap-safe.
 */
.fields-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 0 1.5rem;
}

/* ── Links ── */
.links-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}
.links-list a {
  color: var(--p-primary-color);
  text-decoration: none;
  display: flex;
  align-items: center;
  gap: 0.4rem;
}
.links-list a:hover { text-decoration: underline; }

/* ── Manual links ── */
.manual-links-group { margin-bottom: 0.6rem; }
.manual-links-group:last-child { margin-bottom: 0; }
.manual-links-tb-label {
  font-size: 0.75rem;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--p-text-muted-color);
  margin-bottom: 0.2rem;
}

/* ── Files: rendered by FileGallery.vue ── */
/* ── Geodata: rendered by GeodataSection.vue ── */

/* ── Plugin delete dialog ── */
.plugin-delete-body {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  text-align: center;
  padding: 0.5rem 0;
}
.plugin-delete-icon {
  font-size: 2.5rem;
  color: var(--p-orange-500);
}
.plugin-delete-list {
  list-style: none;
  padding: 0;
  margin: 0;
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}
.plugin-delete-list li {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0.35rem 0.75rem;
  background: var(--p-content-hover-background);
  border-radius: 4px;
  font-size: 0.88rem;
}
.plugin-delete-count {
  font-weight: 700;
  color: var(--p-red-500);
}
.plugin-delete-hint {
  font-size: 0.8rem;
  color: var(--p-text-muted-color);
  margin: 0;
}
.delete-files {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  text-align: left;
}
.delete-files-title { margin: 0; font-weight: 600; }
.delete-files-bulk { display: flex; gap: 0.5rem; }
.delete-files-list {
  list-style: none;
  padding: 0;
  margin: 0;
  max-height: 260px;
  overflow: auto;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}
.delete-files-list li {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  padding: 0.3rem 0.5rem;
  background: var(--p-content-hover-background);
  border-radius: 4px;
  font-size: 0.86rem;
}
.delete-files-thumb { width: 36px; height: 36px; object-fit: cover; border-radius: 3px; flex: none; }
.delete-files-name { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
