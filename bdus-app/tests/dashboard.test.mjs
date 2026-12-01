import { test } from 'node:test'
import assert from 'node:assert/strict'
import { moveId, savedSearchRoute, blockTitle, MODULES } from '../src/utils/dashboard.js'

test('moveId swaps with the neighbour and stops at the ends', () => {
  assert.deepEqual(moveId([1, 2, 3], 2, -1), [2, 1, 3])
  assert.deepEqual(moveId([1, 2, 3], 2, 1), [1, 3, 2])
  assert.deepEqual(moveId([1, 2, 3], 1, -1), [1, 2, 3])
  assert.deepEqual(moveId([1, 2, 3], 3, 1), [1, 2, 3])
  assert.deepEqual(moveId([1, 2, 3], 9, 1), [1, 2, 3])
})

test('a saved filter and a saved SQL search open the Data view', () => {
  const f = savedSearchRoute('demo', 'us', { filter: { a: { _eq: 1 } } })
  assert.equal(f.path, '/demo/data')
  assert.deepEqual(JSON.parse(f.query.filter), { a: { _eq: 1 } })
  assert.deepEqual(savedSearchRoute('demo', 'us', { search_type: 'sqlExpert', querytext: 'x=1' }).query, { tb: 'us', qt: 'expert', q: 'x=1' })
  assert.deepEqual(savedSearchRoute('demo', 'us', { search_type: 'fast', search: 'ab' }).query, { tb: 'us', qt: 'fast', q: 'ab' })
  assert.deepEqual(savedSearchRoute('demo', 'us', null).query, { tb: 'us' })
})

test('blockTitle ignores blank titles; every module has label and description keys', () => {
  assert.equal(blockTitle({ config: { title: '  ' } }), null)
  assert.equal(blockTitle({ config: { title: ' Hi ' } }), 'Hi')
  for (const m of Object.values(MODULES)) assert.ok(m.path && m.labelKey && m.descKey)
})
