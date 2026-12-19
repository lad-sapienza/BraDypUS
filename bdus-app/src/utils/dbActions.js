/**
 * Pure helpers of the database actions: the values asked to whoever runs one, and the parameter
 * definitions a super admin edits. No Vue, no DOM.
 */

export const PARAM_TYPES = ['text', 'number', 'boolean', 'date', 'select', 'user', 'vocabulary']

/** Starting values of the run dialog: a switch starts off, everything else empty. */
export function initialValues(params) {
  return Object.fromEntries(params.map(p => [p.name, p.type === 'boolean' ? false : null]))
}

const isEmpty = v => v === null || v === undefined || (typeof v === 'string' && v.trim() === '')

/** The names of the required parameters still empty. */
export function missingParams(params, values) {
  return params.filter(p => p.required && isEmpty(values[p.name])).map(p => p.name)
}

/** The `params` of a run request: empty values are left out. */
export function paramPayload(params, values) {
  return Object.fromEntries(
    params.filter(p => !isEmpty(values[p.name])).map(p => [p.name, values[p.name]])
  )
}

/** A row of the parameter editor; `options` is text, one "value | label" per line. */
export function paramToRow(param = {}) {
  return {
    name:       param.name ?? '',
    label:      param.label ?? '',
    type:       param.type ?? 'text',
    required:   !!param.required,
    options:    (param.options ?? []).map(o => (String(o.value) === o.label ? o.label : `${o.value} | ${o.label}`)).join('\n'),
    vocabulary: param.vocabulary ?? null,
  }
}

/** A line without `|` is both the value and the label. */
export function parseOptions(text) {
  return String(text ?? '').split('\n').map(l => l.trim()).filter(Boolean).map(line => {
    const at = line.indexOf('|')
    if (at < 0) return { value: line, label: line }
    const value = line.slice(0, at).trim()
    return { value, label: line.slice(at + 1).trim() || value }
  })
}

/** The definition the API takes, with only the keys of the row's type. */
export function rowToParam(row) {
  const param = { name: row.name.trim(), label: row.label.trim(), type: row.type, required: !!row.required }
  if (row.type === 'select') param.options = parseOptions(row.options)
  if (row.type === 'vocabulary') param.vocabulary = row.vocabulary ?? ''
  return param
}

/** The function to start from, per engine and scope: the contract the server expects. */
export const FUNCTION_TEMPLATES = {
  pgsql: {
    record: `create function my_action(p_id bigint, p_params jsonb, p_caller jsonb)
returns jsonb language plpgsql as $$
begin
  update my_table set my_field = p_params->>'value' where id = p_id;
  return jsonb_build_object('message', 'Done');
end $$;`,
    group: `create function my_group_action(p_ids bigint[], p_params jsonb, p_caller jsonb)
returns jsonb language plpgsql as $$
begin
  update my_table set my_field = p_params->>'value' where id = any(p_ids);
  return jsonb_build_object('message', 'Done');
end $$;`,
  },
  mysql: {
    record: `create function my_action(p_id bigint, p_params json, p_caller json)
returns json modifies sql data
begin
  update my_table set my_field = json_value(p_params, '$.value') where id = p_id;
  return json_object('message', 'Done');
end`,
    group: `create function my_group_action(p_ids json, p_params json, p_caller json)
returns json modifies sql data
begin
  update my_table as t
    join json_table(p_ids, '$[*]' columns (id bigint path '$')) as picked on picked.id = t.id
     set t.my_field = json_value(p_params, '$.value');
  return json_object('message', 'Done');
end`,
  },
}
