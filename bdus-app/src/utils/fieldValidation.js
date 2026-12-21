// Synchronous, per-field validation rules shared by the record form.
//
// Single source of truth for FieldEditor (inline message) and RecordView
// (pre-save gate): both used to carry their own copy of these rules.
// The server (Record::validateFieldValue) stays authoritative and mirrors them.
// `no_dupl` is asynchronous and lives in FieldEditor.

import { isAllowed, isRestricted } from './allowedValues.js'

const RE_INT   = /^-?\d+$/
const RE_REAL  = /^-?\d+(\.\d+)?$/          // decimal point only, no comma, no exponent
const RE_EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

/**
 * Must the user give a value? Marked `required` in the configuration, or demanded by the
 * database column itself (NOT NULL, no default: `db_required`).
 */
export function isMandatory(schema) {
  return !!(schema.required || schema.db_required)
}

/**
 * The value a new record starts with for a boolean field. A switch always shows yes or no, so a
 * field left `null` would show "No" and still be sent as NULL, which a NOT NULL column refuses:
 * start from the configured default, else from "no" when the column cannot be empty and has
 * no default of its own (with one, the field is left out and the database default applies).
 */
export function initialBoolean(schema, value) {
  if (schema.type !== 'boolean' || (value !== null && value !== undefined && value !== '')) return value
  if (schema.def_value !== null && schema.def_value !== undefined && schema.def_value !== '') return schema.def_value
  return schema.db_required ? '0' : value
}

/**
 * @param {object} schema  field schema (check[], required, min, max, max_length, pattern, type)
 * @param {*}      value
 * @returns {null | [string, ...any[]]}  null when valid, else [i18nKey, ...i18nArgs]
 */
export function validateField(schema, value) {
  const check   = schema.check ?? []
  const isEmpty = value === null || value === undefined || value === ''

  // Group rules: only the allowed values (type checks do not matter then).
  if (isRestricted(schema) && !schema.readonly) {
    if (isEmpty) return schema.auto_value ? null : ['field_required']
    return isAllowed(schema, value) ? null : ['value_not_allowed']
  }

  if (isMandatory(schema) && isEmpty) return ['field_required']
  if (isEmpty) return null

  const s = String(value)

  if (check.includes('int')   && !RE_INT.test(s))   return ['value_must_be_integer']
  if (check.includes('real')  && !RE_REAL.test(s))  return ['value_must_be_real']
  if (check.includes('email') && !RE_EMAIL.test(s)) return ['invalid_email']

  if (schema.type === 'date') {
    if (schema.min && s < String(schema.min)) return ['value_too_small', schema.min]
    if (schema.max && s > String(schema.max)) return ['value_too_large', schema.max]
  } else {
    if (schema.min != null && Number(value) < Number(schema.min)) return ['value_too_small', schema.min]
    if (schema.max != null && Number(value) > Number(schema.max)) return ['value_too_large', schema.max]
  }

  if (schema.max_length && s.length > Number(schema.max_length)) return ['value_too_long', schema.max_length]

  if (schema.pattern) {
    try {
      if (!new RegExp(schema.pattern).test(s)) return ['invalid_format']
    } catch { /* invalid regex in config — ignore */ }
  }

  return null
}
