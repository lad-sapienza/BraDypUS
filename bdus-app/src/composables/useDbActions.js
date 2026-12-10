import { ref, watch } from 'vue'
import { api } from '@/api'
import { useAuthStore } from '@/stores/auth'

/**
 * The database actions of a table the user can run (admins only: others are not even asked).
 *
 * @param {import('vue').Ref<string|null|undefined>} table  table name
 * @param {'record'|'group'} scope
 */
export function useDbActions(table, scope) {
  const auth    = useAuthStore()
  const actions = ref([])

  watch(table, async name => {
    actions.value = []
    if (!name || name.startsWith('bdus_') || !auth.user?.can_admin) return
    try {
      const res = await api.get(`/api/db-actions?tb=${encodeURIComponent(name)}`)
      if (res.status === 'success' && table.value === name) {
        actions.value = res.actions.filter(a => a.scope === scope)
      }
    } catch {
      // no buttons: the page works without them
    }
  }, { immediate: true })

  return { actions }
}
