import { useRoute, useRouter } from 'vue-router'
import { api, filterToSearchParams } from '@/api'
import { useListNavigation } from '@/stores/listNavigation'
import { useToast } from '@/composables/useNotify'
import { useI18n } from '@/i18n'
import { SEARCH, geofaceQuery } from '@/utils/recordQuery'

/**
 * What the record list can do with its results and its table: open a record,
 * add one, export, chart, map, timeline, matrix. All of them are navigation
 * (or a download) carrying the current query along.
 *
 * @param {object} deps
 * @param {import('vue').Ref<{name: string, label: string}|null>} deps.table
 * @param {ReturnType<import('./useRecordQuery').useRecordQuery>}  deps.query
 * @param {ReturnType<import('./useRecordList').useRecordList>}    deps.list
 */
export function useResultActions({ table, query, list }) {
  const route   = useRoute()
  const router  = useRouter()
  const listNav = useListNavigation()
  const toast   = useToast()
  const { t }   = useI18n()

  const app = () => route.params.app
  const tb  = () => table.value?.name

  function addRecord() {
    if (tb()) router.push(`/${app()}/record/${encodeURIComponent(tb())}/new`)
  }

  /** Open a record from the list, remembering the list for Previous/Next. */
  function openRecord(id) {
    if (!tb() || id == null) return
    const last = list.request()
    // Only if the remembered request belongs to the table being opened.
    if (last?.tb === tb()) listNav.rememberRecordList(tb(), last.body, route.fullPath)
    else listNav.clearRecordList()
    router.push({
      path:  `/${app()}/record/${encodeURIComponent(tb())}/${id}`,
      query: { back: route.fullPath },
    })
  }

  /** The map shows only the records matching the current search. */
  function openGeoface() {
    if (!tb()) return
    router.push({
      path:  `/${app()}/geoface/${encodeURIComponent(tb())}`,
      query: geofaceQuery({
        activeSearch: query.activeSearch.value,
        activeFilter: query.activeFilter.value,
        expertQuery:  query.expertQuery.value,
      }),
    })
  }

  /**
   * The chart wizard, pre-filled with the table and — when a builder / SQL
   * search is applied — the filter shape Chart.php::getData() already takes, so
   * the chart runs over what is on screen rather than the whole table.
   */
  function createChart() {
    if (!tb()) return
    const q = { tb: tb() }
    if (query.currentSearch.value) q.filter = JSON.stringify(query.currentSearch.value)
    router.push({ path: `/${app()}/charts/new`, query: q })
  }

  function openTimeline() {
    if (!tb()) return
    router.push({
      path:  `/${app()}/chrono/${encodeURIComponent(tb())}`,
      query: { back: route.fullPath, backLabel: table.value.label },
    })
  }

  /** MatrixView / getRsMatrix() take the same search params as getRecords(): forward the whole query. */
  function openMatrix() {
    if (!tb()) return
    router.push({
      path:  `/${app()}/matrix/${encodeURIComponent(tb())}`,
      query: { ...route.query, back: route.fullPath },
    })
  }

  /**
   * Download what the list shows. The URL is built from the route query
   * (which already encodes the search); the browser navigates to it and PHP
   * answers with Content-Disposition: attachment.
   */
  function exportAs(format, options = {}) {
    // `lap` and `drawings` are not formats of the records: they are the LAP drawings of those found,
    // for the LAP or as SVG to compose plates with.
    const lap      = format === 'lap'
    const drawings = format === 'drawings'
    const zip      = lap || drawings
    const qs = new URLSearchParams(zip ? {} : { format })
    if (drawings) {
      qs.set('scale', options.scale)
      qs.set('photo', options.photo ? 1 : 0)
      qs.set('format', options.format ?? 'A0')
      qs.set('orientation', options.orientation ?? 'portrait')
      if (options.pdf) qs.set('pdf', 1)
      if (options.reduce) qs.set('reduce', 1)
      // In the order of the list on screen.
      const sort = list.request()?.body ?? {}
      if (sort.sort_field) {
        qs.set('sort_field', sort.sort_field)
        qs.set('sort_dir', sort.sort_dir ?? 'asc')
      }
    }
    if (query.activeSearch.value === SEARCH.FILTER && query.activeFilter.value) {
      // Bracket notation, so PHP parses the filter as a nested array.
      filterToSearchParams(query.activeFilter.value).forEach((v, k) => qs.set(k, v))
    } else {
      if (route.query.qt) qs.set('qt', route.query.qt)
      if (route.query.q)  qs.set('q',  route.query.q)
    }
    // fetch + blob: a new tab would not carry the Authorization header. The browser shows nothing
    // until the whole file has arrived, so say that it is being prepared.
    const done = toast.loading(t('export_preparing'))
    const name = encodeURIComponent(tb() ?? '')
    const path = drawings ? `/api/lap/${name}/sheets` : `${lap ? `/api/lap/${name}` : `/api/records/${name}`}/export`
    return api.download(
      `${path}?${qs.toString()}`,
      `${tb() ?? 'export'}${drawings ? '_drawings' : ''}.${zip ? 'zip' : format}`,
      { binary: zip },
    ).then(headers => {
      if (!drawings) return
      // Some drawings did not fit the page, or were drawn again at a scale of their own
      const oversize = Number(headers?.get('X-Lap-Oversize') ?? 0)
      const reduced  = Number(headers?.get('X-Lap-Reduced') ?? 0)
      oversize > 0 && toast.add({ severity: 'warn', summary: t('lap_sheets_oversize', { n: oversize }), life: 9000 })
      reduced  > 0 && toast.add({ severity: 'info', summary: t('lap_sheets_reduced', { n: reduced }), life: 9000 })
    }).catch(e => {
      console.error('export failed', e)
      toast.add({ severity: 'error', summary: t(e.message), life: 5000 })
    }).finally(done)
  }

  return { addRecord, openRecord, openGeoface, createChart, openTimeline, openMatrix, exportAs }
}
