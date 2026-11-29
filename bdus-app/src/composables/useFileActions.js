import { ref, computed, watch } from 'vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'
import { useToast, useConfirm } from '@/composables/useNotify'
import { deletable, updatable } from '@/utils/filesList'

/**
 * What can be done with the files of the generic list (the files table, #91): open the details
 * drawer, replace the binary, delete, and the bulk actions on a selection. Every write goes through
 * the file endpoints (`/api/file/…`), never the generic record ones: a file is more than a row (its
 * binary, links and derived images go with it) and who may change it is decided per file.
 *
 * @param {object} deps
 * @param {import('vue').Ref<object[]>} deps.records  the rows of the list (carry can_update / can_delete)
 * @param {() => Promise<void>} deps.reload           refetch the list
 * @param {() => ({ body: object }|null)} deps.listRequest  the last list request (for Previous/Next in the preview)
 */
export function useFileActions({ records, reload, listRequest = () => null }) {
  const { t } = useI18n()
  const toast = useToast()
  const confirm = useConfirm()

  const fail = (detail, life = 5000) =>
    toast.add({ severity: 'error', summary: t('generic_error'), detail, life })

  // ── Selection (ids), pruned to the rows of the current list ─────────────────
  const selected = ref([])
  watch(records, rows => {
    const ids = new Set(rows.map(r => r.id))
    selected.value = selected.value.filter(id => ids.has(id))
  })
  const selectedUpdatable = computed(() => updatable(records.value, selected.value))
  const selectedDeletable = computed(() => deletable(records.value, selected.value))
  function toggleSelected(id) {
    selected.value = selected.value.includes(id) ? selected.value.filter(i => i !== id) : [...selected.value, id]
  }

  // ── Details drawer ──────────────────────────────────────────────────────────
  const detailsOpen   = ref(false)
  const detailsFile   = ref(null)
  const detailsSaving = ref(false)

  // The drawer shows every field: the list carries only the shown columns, so the whole file is read.
  async function openDetails(id) {
    try {
      const res = await api.get(`/api/files?ids=${encodeURIComponent(id)}`)
      if (res.status === 'error') return fail(t(res.code), 4000)
      const file = res.files?.[0]
      if (!file) return
      detailsFile.value = file
      detailsOpen.value = true
    } catch (e) {
      fail(e.message, 4000)
    }
  }

  async function saveDetails({ file, changes }) {
    detailsSaving.value = true
    try {
      const res = await api.patch(`/api/file/${file.id}`, changes)
      if (res.status === 'error') return fail(t(res.code), 4000)
      toast.add({ severity: 'success', summary: t('files_details'), detail: t('ok_file_updated'), life: 2500 })
      detailsOpen.value = false
      reload()
    } catch (e) {
      fail(e.message, 4000)
    } finally {
      detailsSaving.value = false
    }
  }

  // ── Preview, with Previous/Next across every file the list matches ──────────
  const previewOpen      = ref(false)
  const previewFile      = ref(null)
  const previewIds       = ref([])
  const previewTruncated = ref(false)
  let previewToken = 0

  async function openPreview(file) {
    previewFile.value = file
    previewOpen.value = true
    previewIds.value = []
    previewTruncated.value = false
    const body = listRequest()?.body
    if (!body) return
    const token = ++previewToken
    try {
      // The same query, columns and sort as the list, the whole result set (capped)
      const res = await api.post('/api/records/bdus_files', { ...body, ids_only: 1 })
      // Closed, or reopened on another file, while the request was in flight.
      if (token !== previewToken || res.status !== 'success') return
      previewIds.value = res.ids ?? []
      previewTruncated.value = !!res.truncated
    } catch {
      // No list → no Previous/Next; the preview itself still works.
    }
  }

  const previewNav = computed(() => {
    if (!previewFile.value) return null
    const ids = previewIds.value
    const index = ids.indexOf(previewFile.value.id)
    if (index < 0) return null
    return { index, total: ids.length, prev: ids[index - 1] ?? null, next: ids[index + 1] ?? null }
  })

  async function goToPreview(id) {
    if (id == null) return
    try {
      const res = await api.get(`/api/files?ids=${encodeURIComponent(id)}`)
      if (res.files?.[0]) previewFile.value = res.files[0]
    } catch { /* stays on the current file */ }
  }

  watch(previewOpen, open => { if (!open) previewToken++ })

  // ── Replace the binary ──────────────────────────────────────────────────────
  const replaceInput    = ref(null)   // the hidden <input type="file">, bound by the view
  const replacingFileId = ref(null)

  function startReplace(file) {
    replacingFileId.value = file.id
    replaceInput.value?.click()
  }

  async function onReplaceSelected(evt) {
    const file = evt.target.files?.[0]
    evt.target.value = ''
    if (!file || !replacingFileId.value) return
    try {
      const res = await api.upload(`/api/file/${replacingFileId.value}/replace`, file, 'file')
      if (res.status === 'error') return fail(t(res.code))
      toast.add({ severity: 'success', summary: t('replace_file'), detail: t('ok_file_replaced'), life: 3000 })
      detailsOpen.value = false
      reload()
    } catch (e) {
      fail(e.message)
    } finally {
      replacingFileId.value = null
    }
  }

  // ── Delete ──────────────────────────────────────────────────────────────────
  function confirmDelete(file) {
    confirm.require({
      message: t('confirm_delete_file'),
      header: t('delete_file'),
      icon: 'pi pi-exclamation-triangle',
      severity: 'danger',
      accept: () => doDelete(file),
    })
  }

  async function doDelete(file) {
    try {
      const res = await api.delete(`/api/file/${file.id}`)
      if (res.status === 'error') return fail(t(res.code))
      toast.add({ severity: 'success', summary: t('delete_file'), detail: t('ok_file_deleted'), life: 3000 })
      selected.value = selected.value.filter(id => id !== file.id)
      reload()
    } catch (e) {
      fail(e.message)
    }
  }

  // ── Bulk: only on the files the principal may change; the rest are left alone ──
  function confirmBulkDelete() {
    confirm.require({
      message: t('confirm_delete_files', { n: selectedDeletable.value.length }),
      header: t('delete_file'),
      icon: 'pi pi-exclamation-triangle',
      severity: 'danger',
      accept: doBulkDelete,
    })
  }

  async function doBulkDelete() {
    let done = 0
    for (const f of selectedDeletable.value) {
      try {
        if ((await api.delete(`/api/file/${f.id}`)).status !== 'error') done++
      } catch { /* counted as not deleted */ }
    }
    toast.add({ severity: done ? 'success' : 'error', summary: t('delete_file'), detail: t('files_bulk_done', { n: done }), life: 4000 })
    selected.value = []
    reload()
  }

  async function bulkPublic(value) {
    let done = 0
    for (const f of selectedUpdatable.value) {
      try {
        if ((await api.patch(`/api/file/${f.id}`, { public: value })).status !== 'error') done++
      } catch { /* counted as not changed */ }
    }
    toast.add({ severity: done ? 'success' : 'error', summary: t('files_col_public'), detail: t('files_bulk_done', { n: done }), life: 3000 })
    reload()
  }

  return {
    selected, selectedUpdatable, selectedDeletable, toggleSelected,
    detailsOpen, detailsFile, detailsSaving, openDetails, saveDetails,
    previewOpen, previewFile, previewNav, previewTruncated, openPreview, goToPreview,
    replaceInput, startReplace, onReplaceSelected,
    confirmDelete, confirmBulkDelete, bulkPublic,
  }
}
