// Home page blocks: what a `link` block can open, and the route of a saved search.

/** module → { route suffix, icon, label/description keys }. Same cards the home page always had. */
export const MODULES = {
  'data':         { path: 'data',         icon: 'pi-database',   labelKey: 'data_mng',         descKey: 'module_data_desc' },
  'users':        { path: 'users',        icon: 'pi-users',      labelKey: 'user_mng',         descKey: 'module_users_desc' },
  'config':       { path: 'config',       icon: 'pi-cog',        labelKey: 'sys_config',       descKey: 'module_settings_desc' },
  'templates':    { path: 'templates',    icon: 'pi-palette',    labelKey: 'design_templates', descKey: 'module_templates_desc' },
  'vocabularies': { path: 'vocabularies', icon: 'pi-book',       labelKey: 'vocabulary_mng',   descKey: 'module_vocabularies_desc' },
  'backups':      { path: 'backups',      icon: 'pi-server',     labelKey: 'backup',           descKey: 'module_backup_desc' },
  'import':       { path: 'import',       icon: 'pi-download',   labelKey: 'import_data',      descKey: 'module_import_desc' },
  'history':      { path: 'history',      icon: 'pi-clock',      labelKey: 'history',          descKey: 'module_history_desc' },
  'find-replace': { path: 'find-replace', icon: 'pi-search-plus', labelKey: 'find_replace',    descKey: 'module_find_replace_desc' },
  'charts':       { path: 'charts',       icon: 'pi-chart-bar',  labelKey: 'charts',           descKey: 'block_module_charts_desc' },
  'files':        { path: 'files',        icon: 'pi-image',      labelKey: 'files',            descKey: 'block_module_files_desc' },
}

export const BLOCK_TYPES = ['text', 'link', 'query_count', 'query_list', 'chart', 'recent_activity']

/** Route that opens the Data view on a saved search (same URL shape DataView writes). */
export function savedSearchRoute(app, tb, payload) {
  const query = { tb }
  if (payload?.filter && typeof payload.filter === 'object') {
    query.filter = JSON.stringify(payload.filter)
  } else if (payload?.search_type === 'fast' && payload.search) {
    query.qt = 'fast'
    query.q = payload.search
  } else if (payload?.search_type === 'sqlExpert' && payload.querytext) {
    query.qt = 'expert'
    query.q = payload.querytext
  }
  return { path: `/${app}/data`, query }
}

/** The block's own title if it has one, else null (the caller falls back to the object's name). */
export function blockTitle(block) {
  return block?.config?.title?.trim() || null
}

/** Moves item `id` one place up (-1) or down (+1) in a list of ids; returns the new list. */
export function moveId(ids, id, delta) {
  const i = ids.indexOf(id)
  const j = i + delta
  if (i < 0 || j < 0 || j >= ids.length) return ids
  const out = [...ids]
  ;[out[i], out[j]] = [out[j], out[i]]
  return out
}
