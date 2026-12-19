import { test } from 'node:test'
import assert from 'node:assert/strict'
import { initialValues, missingParams, paramPayload, paramToRow, parseOptions, rowToParam } from '../src/utils/dbActions.js'

const params = [
  { name: 'who', type: 'user', required: true },
  { name: 'force', type: 'boolean', required: true },
  { name: 'n', type: 'number' },
  { name: 'note', type: 'text' },
]

test('a switch starts off, the rest empty', () => {
  assert.deepEqual(initialValues(params), { who: null, force: false, n: null, note: null })
})

test('required values: false and 0 are values, blank text is not', () => {
  assert.deepEqual(missingParams(params, { who: null, force: false }), ['who'])
  assert.deepEqual(missingParams([{ name: 'n', required: true }], { n: 0 }), [])
  assert.deepEqual(missingParams([{ name: 't', required: true }], { t: '  ' }), ['t'])
})

test('empty values are not sent', () => {
  assert.deepEqual(paramPayload(params, { who: 3, force: false, n: 0, note: '' }), { who: 3, force: false, n: 0 })
})

test('options: one per line, value and label split by the first |', () => {
  assert.deepEqual(parseOptions('a\n 1 | One | uno \n\n2 |'), [
    { value: 'a', label: 'a' },
    { value: '1', label: 'One | uno' },
    { value: '2', label: '2' },
  ])
})

test('a definition survives the editor', () => {
  const def = { name: 'k', label: 'K', type: 'select', required: true, options: [{ value: 'a', label: 'a' }, { value: '1', label: 'One' }] }
  assert.deepEqual(rowToParam(paramToRow(def)), def)
  const voc = { name: 'v', label: 'V', type: 'vocabulary', required: false, vocabulary: 'colours' }
  assert.deepEqual(rowToParam(paramToRow(voc)), voc)
  assert.deepEqual(rowToParam(paramToRow({ name: 't', label: 'T', type: 'text' })), { name: 't', label: 'T', type: 'text', required: false })
})
