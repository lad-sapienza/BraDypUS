// Fields restricted by group rules (`enforce`): the API marks their schema with
// `allowed_values` ([{ value, label }]) and `auto_value` (filled by the server).
// The editor offers only those; the server stays authoritative.

export function isRestricted(schema) {
  return Array.isArray(schema?.allowed_values)
}

/** The value as the server compares it: a string; booleans are '1' / '0'. */
export function asValue(value) {
  if (value === null || value === undefined || value === '') return null
  if (typeof value === 'boolean') return value ? '1' : '0'
  return String(value)
}

export function isAllowed(schema, value) {
  const v = asValue(value)
  return v !== null && schema.allowed_values.some(o => o.value === v)
}

/**
 * What the form of a NEW record starts with: the only possible value; nothing
 * when the server fills the field in or the default is not allowed.
 */
export function initialValue(schema, value) {
  if (!isRestricted(schema)) return value
  if (schema.auto_value) return null
  if (schema.allowed_values.length === 1) return schema.allowed_values[0].value
  return isAllowed(schema, value) ? value : null
}
