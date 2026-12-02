import { test } from 'node:test'
import assert from 'node:assert/strict'
import { initialValue, isAllowed } from '../src/utils/allowedValues.js'
import { validateField } from '../src/utils/fieldValidation.js'

const opt = (...v) => v.map(value => ({ value, label: value }))
const one = { name: 'f', allowed_values: opt('a'), auto_value: false }
const two = { name: 'f', allowed_values: opt('a', 'b'), auto_value: false }
const auto = { name: 'f', allowed_values: [], auto_value: true, required: true }

test('a new record starts with the only possible value, else with an allowed one or nothing', () => {
  assert.equal(initialValue(one, null), 'a')
  assert.equal(initialValue(one, 'x'), 'a')
  assert.equal(initialValue(two, 'b'), 'b')
  assert.equal(initialValue(two, 'x'), null)
  assert.equal(initialValue(auto, 'x'), null)
  assert.equal(initialValue({ name: 'f' }, 'x'), 'x')
})

test('numbers and booleans are compared as the server does', () => {
  assert.ok(isAllowed({ allowed_values: opt('3') }, 3))
  assert.ok(isAllowed({ allowed_values: opt('1') }, true))
  assert.ok(!isAllowed({ allowed_values: opt('1') }, false))
})

test('validation of a restricted field', () => {
  assert.deepEqual(validateField(two, null), ['field_required'])
  assert.deepEqual(validateField(two, 'x'), ['value_not_allowed'])
  assert.equal(validateField(two, 'a'), null)
  // a multi_select pinned to single values: the whole stored string is what counts
  assert.deepEqual(validateField({ ...two, type: 'multi_select' }, 'a;b'), ['value_not_allowed'])
  // filled by the server: an empty field is fine, even when mandatory
  assert.equal(validateField(auto, null), null)
  // the client cannot write a readonly field: nothing to ask of the user
  assert.equal(validateField({ ...two, readonly: true }, null), null)
})
