/**
 * useTables — singleton composable for the application table list.
 *
 * The module-level refs ensure that tables are fetched only once per session
 * and shared between AppLayout (nav list) and DataView (selected table logic).
 *
 * `tables` is what menus and pickers offer: tables flagged `hidden` in their
 * configuration are left out. `allTables` has them too, for permissions (groups,
 * locks) and for resolving a table reached by its address.
 */
import { ref, computed } from 'vue'
import { api } from '@/api'

const allTables = ref([])
const tables    = computed(() => allTables.value.filter(tb => !tb.hidden))
const isHidden  = name => allTables.value.some(tb => tb.name === name && tb.hidden)
const loading = ref(false)
let   fetched = false

export function useTables() {
  /**
   * Fetch the table list from the backend.
   * Subsequent calls are no-ops if already loaded.
   * Pass force=true to reload (e.g. after a schema change).
   */
  async function loadTables(force = false) {
    if (fetched && !force) return
    loading.value = true
    try {
      const res = await api.get('/api/tables')
      allTables.value = res.tables ?? []
      fetched = true
    } finally {
      loading.value = false
    }
  }

  return { tables, allTables, isHidden, loading, loadTables }
}
