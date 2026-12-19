<template>
  <AppLayout>
    <div class="data-layout">

      <!-- ── Records panel ──────────────────────────────────── -->
      <div class="records-panel">

        <div v-if="!selectedTable" class="records-placeholder">
          <ArrowLeftOutlined />
          <p>{{ t('choose_db') }}</p>
        </div>

        <template v-else>

          <!-- ── Query bar: text box, Filters, chips — and the result actions ── -->
          <QueryBar :query="vm.query" :config="vm.config" :compact="compact">
            <template #actions>
              <DbActionMenu
                v-if="vm.list.total > 0"
                :actions="dbActions"
                :search="vm.query.searchParams"
                @done="list.refresh()"
              />
              <ResultActions
                :compact="compact"
                :table="selectedTable"
                :list="vm.list"
                :prefs="vm.prefs"
                :query="vm.query"
                :actions="actions"
              />
            </template>
          </QueryBar>

          <!-- ── Results header ──────────────────────────────── -->
          <div class="records-header">
            <h3>{{ selectedTable.label }}</h3>
            <span class="records-count" v-if="!loading">
              {{ t('x_record_found', String(total)) }}
            </span>
            <!-- The files table is also a gallery of cards; the choice is remembered per application -->
            <ARadioGroup v-if="isFiles" v-model:value="viewMode" size="small" button-style="solid" class="view-switch" data-test="view-switch">
              <ARadioButton value="table" :title="t('files_view_table')"><TableOutlined /></ARadioButton>
              <ARadioButton value="cards" :title="t('files_view_cards')"><AppstoreOutlined /></ARadioButton>
            </ARadioGroup>
          </div>

          <!-- Bulk actions: only when something is selected -->
          <div v-if="isFiles && selected.length" class="files-bulk" data-test="bulk-bar">
            <span class="bulk-count">{{ t('files_selected', { n: selected.length }) }}</span>
            <AButton size="small" :disabled="!selectedUpdatable.length" @click="bulkPublic(true)">{{ t('files_bulk_public') }}</AButton>
            <AButton size="small" :disabled="!selectedUpdatable.length" @click="bulkPublic(false)">{{ t('files_bulk_private') }}</AButton>
            <AButton size="small" danger :disabled="!selectedDeletable.length" @click="confirmBulkDelete">
              <template #icon><DeleteOutlined /></template>{{ t('files_bulk_delete', { n: selectedDeletable.length }) }}
            </AButton>
            <AButton size="small" type="text" @click="selected = []">{{ t('files_clear_selection') }}</AButton>
          </div>

          <!-- ── Table ────────────────────────────────────────── -->
          <!--
            AntD's Table has no `scrollHeight="flex"`: `scroll.y` wants a concrete
            px number, so filling the remaining flex space takes a ResizeObserver
            measuring the wrapper (see useFlexTableHeight). It also has no
            drag-to-reorder columns; visibility toggling (ResultActions) still works.
          -->
          <div v-show="!showCards" ref="tableWrap" class="records-table-wrap">
            <ATable
              :columns="antdColumns"
              :dataSource="records"
              :loading="loading"
              :pagination="paginationConfig"
              :customRow="customRow"
              :rowSelection="rowSelection"
              :locale="{ emptyText: t('no_record_found') }"
              :scroll="{ y: tableScrollY }"
              size="small"
              rowKey="id"
              class="clickable-rows"
              @change="onTableChange"
            />
          </div>

          <!-- ── Cards (files) ───────────────────────────────── -->
          <div v-if="showCards" class="files-cards-wrap">
            <FilesCards
              :files="records"
              :fields="fileFields"
              :visible="prefs.visible"
              :loading="loading"
              :selected="selected"
              @open="openPreview"
              @edit="openDetails($event.id)"
              @toggle="toggleSelected"
              @replace="startReplace"
              @delete="confirmDelete"
            />
            <div class="cards-pagination">
              <APagination
                :current="page"
                :page-size="perPage"
                :total="total"
                :page-size-options="['15', '30', '50', '100']"
                show-size-changer
                size="small"
                @change="onCardsPage"
              />
            </div>
          </div>

        </template>

        <!-- FAB — only for users with add_new privilege -->
        <button
          v-if="canAdd && selectedTable"
          class="fab-add"
          :title="t('new_record')"
          @click="actions.addRecord"
        >
          <PlusOutlined />
        </button>

      </div>
    </div>

    <!-- The files table: a row opens the file's details drawer, not the record view (#91) -->
    <FileDetailsDrawer
      v-if="isFiles"
      v-model:open="detailsOpen"
      :file="detailsFile"
      :fields="fileFields"
      :app-name="route.params.app"
      :saving="detailsSaving"
      @save="saveDetails"
      @replace="startReplace"
    />
    <FilePreviewModal
      v-if="isFiles"
      v-model:open="previewOpen"
      :file="previewFile"
      :nav="previewNav"
      :truncated="previewTruncated"
      @prev="goToPreview(previewNav?.prev)"
      @next="goToPreview(previewNav?.next)"
    />
    <input v-if="isFiles" ref="replaceInput" type="file" style="display: none" @change="onReplaceSelected" />

  </AppLayout>
</template>

<script setup>
// The record list page. It wires the pieces together and owns only what is the
// table's own: its columns, paging and rows. The search is useRecordQuery /
// QueryBar, the fetch useRecordList, the columns useColumnPrefs, and what the
// results can be sent to (export, map, …) useResultActions / ResultActions.
import { computed, h, reactive, ref, onMounted, watch } from 'vue'
import FileDetailsDrawer from '@/components/files/FileDetailsDrawer.vue'
import FilePreviewModal from '@/components/files/FilePreviewModal.vue'
import FilesCards from '@/components/files/FilesCards.vue'
import { loadPrefs, savePrefs } from '@/utils/filesList'
import { fileIcon } from '@/components/files/fileIcon'
import { thumbSrc, onThumbError } from '@/utils/thumbUrl'
import { originalPath } from '@/utils/filePaths'
import { apiUrl } from '@/api'
import { useRoute } from 'vue-router'
import { AppstoreOutlined, ArrowLeftOutlined, DeleteOutlined, PlusOutlined, TableOutlined } from '@ant-design/icons-vue'
import { Table as ATable, Radio, Pagination as APagination, Button as AButton } from 'ant-design-vue'
import { useToast } from '@/composables/useNotify'
import { useI18n } from '@/i18n'
import { useTables } from '@/composables/useTables'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useSearchConfig } from '@/composables/useSearchConfig'
import { useColumnPrefs } from '@/composables/useColumnPrefs'
import { useFileActions } from '@/composables/useFileActions'
import { useRecordList } from '@/composables/useRecordList'
import { useRecordQuery } from '@/composables/useRecordQuery'
import { useResultActions } from '@/composables/useResultActions'
import { useFlexTableHeight } from '@/composables/useFlexTableHeight'
import AppLayout from '@/components/AppLayout.vue'
import QueryBar from '@/components/query/QueryBar.vue'
import ResultActions from '@/components/query/ResultActions.vue'
import DbActionMenu from '@/components/dbactions/DbActionMenu.vue'
import { useDbActions } from '@/composables/useDbActions'

const ARadioGroup  = Radio.Group
const ARadioButton = Radio.Button

const { t }  = useI18n()
const toast  = useToast()
const route  = useRoute()

// Below this width the toolbar collapses its secondary actions into one menu
// and the floating + button replaces the "New record" button.
const compact = useMediaQuery('(max-width: 640px)')

// ── Tables (shared singleton) and the selected one, from the URL ────────
// A hidden table is not offered in menus, but its address still opens it.
const { allTables: tables, loadTables } = useTables()
const selectedTable = computed(() =>
  tables.value.find(tbl => tbl.name === route.query.tb) ?? null
)

const { actions: dbActions } = useDbActions(computed(() => selectedTable.value?.name), 'group')

// ── The pieces ───────────────────────────────────────────────────────────
// They lean on each other — a column change refetches; a new query goes back to
// page 1 and refetches; the list asks the query what to search for — so `list`
// is declared first and the others close over it.
let list
const config = useSearchConfig(selectedTable)
const prefs = useColumnPrefs({
  table: selectedTable,
  fields: config.fields,
  onChange: () => list.fetch(),
})
const query = useRecordQuery({
  table: selectedTable,
  config,
  onApply: () => list.refresh(),
  getSort: () => ({ sortField: list.sortField.value, sortDir: list.sortDir.value }),
})
list = useRecordList({
  table: selectedTable,
  prefs,
  getSearch: () => query.searchParams.value,
})
const actions = useResultActions({ table: selectedTable, query, list })

// Reactive views for the child components: refs nested in them read as plain values.
const vm = reactive({ config, prefs, query, list })
const { records, displayColumns, total, loading, canAdd, fileFields, page, perPage, sortField, sortDir } = list

// ── Follow the URL ───────────────────────────────────────────────────────
function onTableChanged(tb) {
  config.invalidate()
  prefs.restoreFor(tb)   // before the first fetch, so it already asks for the saved columns
  config.load()
}
const syncRoute = () => query.syncFromRoute({ tables: tables.value, onTableChanged })

onMounted(async () => {
  try {
    await loadTables()
    syncRoute()
  } catch {
    toast.add({ severity: 'error', summary: 'Error', detail: 'Could not load tables', life: 3000 })
  }
})
watch(() => route.query, syncRoute)

// ── The table: columns, paging, rows ─────────────────────────────────────
const originalUrl = f => { const p = originalPath(f); return p ? apiUrl(p) : '' }

// Files: a thumbnail column first; a click on it opens the preview, not the details
const previewColumn = {
  title: '', key: '__preview', width: 64, align: 'center',
  customRender: ({ record }) => h('span', {
    style: 'cursor: zoom-in; display: inline-flex',
    title: t('files_preview_hint'),
    onClick: e => { e.stopPropagation(); openPreview(record) },
  }, [
    record.is_image
      ? h('img', { src: thumbSrc(record, originalUrl(record)), alt: '', onError: ev => onThumbError(ev, record), loading: 'lazy', style: 'width: 40px; height: 40px; object-fit: cover; border-radius: 4px' })
      : h(fileIcon(record.ext), { style: 'font-size: 1.6rem' }),
  ]),
}
const antdColumns = computed(() =>
  [...(isFiles.value ? [previewColumn] : []), ...displayColumns.value].map(col => col === previewColumn ? col : ({
    title: col.label,
    dataIndex: col.name,
    key: col.name,
    sorter: true,
    ellipsis: true,
    sortOrder: sortField.value === col.name
      ? (sortDir.value === 'desc' ? 'descend' : 'ascend')
      : null,
    // FK (id_from_tb) fields carry the resolved target label under "@name"
    // alongside the raw id (see Record.php::getRecords) — prefer it, as the
    // single-record view and the guided search already do.
    customRender: ({ record, text }) =>
      record['@' + col.name] ?? (col.type === 'user' && text ? `#${text}` : text),
  }))
)

const paginationConfig = computed(() => ({
  current: page.value,
  pageSize: perPage.value,
  total: total.value,
  showSizeChanger: true,
  pageSizeOptions: ['15', '30', '50', '100'],
  // AntD defaults to bottomRight, which sits under the fixed add-record FAB.
  position: ['bottomCenter'],
}))

// ── Files table: a row click opens the details drawer ────────────────────
const isFiles       = computed(() => selectedTable.value?.name === 'bdus_files')
// Table or cards, per application (the same choice the Files page remembers)
const app = computed(() => route.params.app)
const viewMode = ref(loadPrefs(window.localStorage, route.params.app).view)
const showCards = computed(() => isFiles.value && viewMode.value === 'cards')
watch(viewMode, v => {
  const prev = loadPrefs(window.localStorage, app.value)
  savePrefs(window.localStorage, app.value, { view: v, visible: prev.visible })
})
function onCardsPage(p, size) {
  // The current sort is kept (an empty sorter would reset it and go back to page 1)
  const sorter = sortField.value
    ? { field: sortField.value, order: sortDir.value === 'desc' ? 'descend' : 'ascend' }
    : {}
  list.changeTable({ current: size !== perPage.value ? 1 : p, pageSize: size }, sorter)
}

// Details, replace, delete and bulk actions: the file endpoints, per file (see useFileActions)
const fileActions = useFileActions({ records, reload: () => list.fetch(), listRequest: () => list.request() })
const {
  selected, selectedUpdatable, selectedDeletable, toggleSelected,
  detailsOpen, detailsFile, detailsSaving, openDetails, saveDetails,
  previewOpen, previewFile, previewNav, previewTruncated, openPreview, goToPreview,
  replaceInput, startReplace, onReplaceSelected,
  confirmDelete, confirmBulkDelete, bulkPublic,
} = fileActions

// Files: a checkbox column for the bulk actions (other tables have none)
const rowSelection = computed(() => isFiles.value
  ? { selectedRowKeys: selected.value, onChange: keys => { selected.value = keys }, columnWidth: 40 }
  : undefined)

const customRow = record => ({
  onClick: e => {
    if (!isFiles.value) return actions.openRecord(record.id)
    // The checkbox column is for selecting, not for opening
    if (e.target.closest?.('.ant-table-selection-column')) return
    openDetails(record.id)
  },
})
const onTableChange = (pagination, _filters, sorter) => list.changeTable(pagination, sorter)

const { wrap: tableWrap, scrollY: tableScrollY } = useFlexTableHeight(records)
</script>

<style scoped>
.data-layout {
  display: flex;
  flex: 1;
  /* `flex: 1` alone is a no-op: .main-content (AppLayout.vue) is a plain block,
     so this element only ever grew to its content — a 5-row table under a
     screen of empty space. main-content has a definite height, so `height: 100%`
     resolves against it (the same fix RecordView needed). */
  height: 100%;
  min-height: 0;
  overflow: hidden;
  flex-direction: column;   /* records-panel is the only child now */
}


/* ── Records panel ───────────────────────────────────────── */
.records-panel {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  padding: 1rem;
  gap: 0.75rem;
}

.records-placeholder {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.75rem;
  color: var(--p-text-muted-color);
}
.records-placeholder .anticon { font-size: 2rem; }

/* ── Results header ──────────────────────────────────────── */
.records-header {
  display: flex;
  align-items: baseline;
  gap: 1rem;
  flex-shrink: 0;
}
.records-header h3 { font-size: 1.1rem; font-weight: 700; }
.records-count     { font-size: 0.82rem; color: var(--p-text-muted-color); }

.records-table-wrap { flex: 1; min-height: 0; overflow: hidden; }
.view-switch { margin-left: auto; }
.files-bulk { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; flex-shrink: 0; }
.bulk-count { font-size: 0.85rem; opacity: 0.75; }
.files-cards-wrap { flex: 1; min-height: 0; display: flex; flex-direction: column; overflow: hidden; }
.files-cards-wrap :deep(.files-cards) { flex: 1; min-height: 0; }
.cards-pagination { display: flex; justify-content: center; padding: 0.5rem 0; }
.clickable-rows :deep(.ant-table-tbody > tr) { cursor: pointer; }
.clickable-rows :deep(.ant-table-tbody > tr:hover > td) { background: var(--p-content-hover-background) !important; }

/* FAB: fixed to the viewport bottom-right corner, always reachable */
.fab-add {
  position: fixed;
  bottom: 1.75rem;
  right: 1.75rem;
  z-index: 10;
  width: 3.25rem;
  height: 3.25rem;
  border-radius: 50%;
  background: var(--p-primary-color);
  color: var(--p-primary-contrast-color, #fff);
  border: none;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 4px 12px rgba(0,0,0,0.20);
  transition: background 0.15s, transform 0.15s, box-shadow 0.15s;
}
.fab-add:hover {
  background: var(--p-primary-hover-color, var(--p-primary-color));
  transform: scale(1.08);
  box-shadow: 0 6px 18px rgba(0,0,0,0.25);
}
.fab-add .anticon { font-size: 1.3rem; }
</style>
