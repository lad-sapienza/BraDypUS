<template>
  <aside class="cfg-sidebar">

    <!-- Top actions -->
    <div class="cfg-sidebar-actions">
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'app' }"
        @click="$emit('select', 'app')"
        :title="t('app_settings')"
      >
        <SettingOutlined />
        <span>{{ t('app_settings') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'validation' }"
        @click="$emit('select', 'validation')"
        :title="t('validate_app')"
      >
        <CheckCircleOutlined />
        <span>{{ t('validate_app') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'images' }"
        @click="$emit('select', 'images')"
        :title="t('images')"
      >
        <PictureOutlined />
        <span>{{ t('images') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'geoface' }"
        @click="$emit('select', 'geoface')"
        :title="t('geoface')"
      >
        <CompassOutlined />
        <span>{{ t('geoface') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'charmaps' }"
        @click="$emit('select', 'charmaps')"
        :title="t('char_maps_title')"
      >
        <FontSizeOutlined />
        <span>{{ t('char_maps_title') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'dbactions' }"
        @click="$emit('select', 'dbactions')"
        :title="t('db_actions')"
      >
        <ThunderboltOutlined />
        <span>{{ t('db_actions') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'apikeys' }"
        @click="$emit('select', 'apikeys')"
        :title="t('api_keys')"
      >
        <KeyOutlined />
        <span>{{ t('api_keys') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'mcp' }"
        @click="$emit('select', 'mcp')"
        :title="t('mcp_title')"
      >
        <RobotOutlined />
        <span>{{ t('mcp_title') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'relations' }"
        @click="$emit('select', 'relations')"
        :title="t('cfg_relations')"
      >
        <ApartmentOutlined />
        <span>{{ t('cfg_relations') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'zotero' }"
        @click="$emit('select', 'zotero')"
        :title="t('zotero_libraries')"
      >
        <BookOutlined />
        <span>{{ t('zotero_libraries') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'dbobjects' }"
        @click="$emit('select', 'dbobjects')"
        :title="t('db_objects')"
      >
        <DatabaseOutlined />
        <span>{{ t('db_objects') }}</span>
      </button>
      <button
        class="cfg-action-btn"
        :class="{ active: active === 'dbml' }"
        @click="$emit('select', 'dbml')"
        :title="t('dbml_title')"
      >
        <ExportOutlined />
        <span>{{ t('dbml_title') }}</span>
      </button>
    </div>

    <div class="cfg-sidebar-divider" />

    <!-- Table list -->
    <div class="cfg-table-list-header">
      <span>{{ t('tables') }}</span>
      <button class="cfg-icon-btn" @click="$emit('add-table')" :title="t('add_table')">
        <PlusOutlined />
      </button>
    </div>

    <div v-if="store.loading" class="cfg-loading">
      <LoadingOutlined spin />
    </div>

    <div v-else-if="store.error" class="cfg-sidebar-error">{{ store.error }}</div>

    <div v-else class="cfg-table-list" ref="listEl">
      <div
        v-for="tbl in store.tables"
        :key="tbl.name"
        class="cfg-table-item"
        :class="{ active: selectedTable === tbl.name }"
        :data-name="tbl.name"
      >
        <BarsOutlined class="cfg-drag-handle" />
        <span
          class="cfg-table-label"
          :title="t('table_settings')"
          @click="$emit('select-table', tbl.name)"
        >
          <span class="cfg-table-label-text">{{ tbl.label }}</span>
          <small v-if="tbl.is_plugin === '1'" class="cfg-plugin-badge">plugin</small>
          <small v-if="tbl.is_view" class="cfg-plugin-badge">{{ t('db_kind_view') }}</small>
          <small v-if="tbl.hidden" class="cfg-plugin-badge">{{ t('table_hidden_badge') }}</small>
          <small v-if="tbl.system" class="cfg-plugin-badge">{{ t('system_table_badge') }}</small>
        </span>
        <div class="cfg-table-btns">
          <button
            class="cfg-icon-btn"
            :title="t('fields')"
            @click.stop="$emit('select-fields', tbl.name)"
          >
            <UnorderedListOutlined />
          </button>
        </div>
      </div>
    </div>

  </aside>
</template>

<script setup>
import { ApartmentOutlined, BarsOutlined, BookOutlined, CheckCircleOutlined, CompassOutlined, DatabaseOutlined, ExportOutlined, FontSizeOutlined, KeyOutlined, LoadingOutlined, PictureOutlined, PlusOutlined, RobotOutlined, SettingOutlined, UnorderedListOutlined, ThunderboltOutlined } from '@ant-design/icons-vue'
import { ref, watch, onBeforeUnmount } from 'vue'
import Sortable       from 'sortablejs'
import { useConfigStore } from '@/stores/config'
import { useI18n }        from '@/i18n'
import { api }            from '@/api'

const props = defineProps({
  active:        { type: String,  default: null },
  selectedTable: { type: String,  default: null },
})
const emit = defineEmits(['select', 'select-table', 'select-fields', 'add-table'])

const { t } = useI18n()
const store = useConfigStore()

// ── Drag-to-sort (SortableJS: works with mouse and touch) ──────────────
const listEl = ref(null)
let sortable = null

function initSortable() {
  if (!listEl.value) return
  sortable = Sortable.create(listEl.value, {
    handle:    '.cfg-drag-handle',
    animation: 150,
    onEnd: async (evt) => {
      const { oldIndex, newIndex, item, from } = evt
      if (oldIndex === newIndex || oldIndex == null || newIndex == null) return

      // Put the DOM back where Vue expects it: Vue re-renders from the store
      from.removeChild(item)
      from.insertBefore(item, from.children[oldIndex] || null)

      // Reorder locally for instant feedback
      const reordered = [...store.tables]
      const [moved]   = reordered.splice(oldIndex, 1)
      reordered.splice(newIndex, 0, moved)
      store.tables = reordered

      // Persist to backend
      try {
        await api.post('/api/config/tables/sort', {
          sort: reordered.map(t => t.name)
        })
      } catch {
        // revert on error
        await store.loadTables(true)
      }
    },
  })
}

// The list only exists while not loading / no error (v-if): follow its element.
watch(listEl, (el) => {
  sortable?.destroy()
  sortable = null
  if (el) initSortable()
})
onBeforeUnmount(() => { sortable?.destroy(); sortable = null })
</script>

<style scoped>
.cfg-sidebar {
  width: 220px;
  flex-shrink: 0;
  border-right: 1px solid var(--p-content-border-color);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: var(--bdus-surface);
}

/* ── Top action buttons ─────────────────────────────── */
.cfg-sidebar-actions {
  padding: 0.5rem 0;
  flex-shrink: 0;
}

.cfg-action-btn {
  display: flex;
  align-items: center;
  gap: 0.6rem;
  width: 100%;
  padding: 0.5rem 1rem;
  border: none;
  background: transparent;
  font-size: 0.875rem;
  color: var(--p-text-color);
  cursor: pointer;
  text-align: left;
  transition: background 0.15s;
}
.cfg-action-btn:hover  { background: var(--p-content-hover-background); }
.cfg-action-btn.active {
  background: var(--p-highlight-background);
  color: var(--p-primary-color);
  font-weight: 600;
}
.cfg-action-btn .anticon { font-size: 0.95rem; width: 1rem; text-align: center; }

.cfg-sidebar-divider {
  height: 1px;
  background: var(--p-content-border-color);
  margin: 0.25rem 0;
  flex-shrink: 0;
}

/* ── Table list header ──────────────────────────────── */
.cfg-table-list-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0.5rem 0.75rem 0.25rem 1rem;
  font-size: 0.7rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--p-text-muted-color);
  flex-shrink: 0;
}

.cfg-icon-btn {
  border: none;
  background: transparent;
  cursor: pointer;
  color: var(--p-text-muted-color);
  padding: 0.2rem 0.3rem;
  border-radius: 4px;
  line-height: 1;
  font-size: 0.8rem;
  transition: background 0.15s, color 0.15s;
}
.cfg-icon-btn:hover {
  background: var(--p-content-hover-background);
  color: var(--p-text-color);
}

.cfg-loading {
  padding: 1rem;
  text-align: center;
  color: var(--p-text-muted-color);
}

.cfg-sidebar-error {
  padding: 0.75rem 1rem;
  font-size: 0.8rem;
  color: var(--p-red-400);
}

/* ── Table list items ───────────────────────────────── */
.cfg-table-list {
  flex: 1;
  overflow-y: auto;
  padding: 0.25rem 0;
}

.cfg-table-item {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.4rem 0.5rem 0.4rem 0.75rem;
  cursor: default;
  border-radius: 4px;
  margin: 0 0.25rem;
  transition: background 0.12s;
}
.cfg-table-item:hover  { background: var(--p-content-hover-background); }
.cfg-table-item.active { background: var(--p-highlight-background); }

.cfg-drag-handle {
  font-size: 0.75rem;
  color: var(--p-text-muted-color);
  cursor: grab;
  flex-shrink: 0;
  touch-action: none;   /* let SortableJS own the touch drag on the handle */
  padding: 0.5rem 0.4rem;
  margin: -0.5rem -0.2rem;
}

.cfg-table-label {
  flex: 1;
  cursor: pointer;
  font-size: 0.82rem;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 0.35rem;
}

.cfg-table-label-text {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  flex: 1;
  min-width: 0;
}

.cfg-plugin-badge {
  font-size: 0.65rem;
  background: var(--p-content-hover-background);
  color: var(--p-text-muted-color);
  padding: 0.05rem 0.3rem;
  border-radius: 3px;
  flex-shrink: 0;
}

.cfg-table-btns {
  display: flex;
  gap: 0.1rem;
  opacity: 0;
  transition: opacity 0.12s;
}
.cfg-table-item:hover .cfg-table-btns { opacity: 1; }
.cfg-table-item.active .cfg-table-btns { opacity: 1; }
</style>
