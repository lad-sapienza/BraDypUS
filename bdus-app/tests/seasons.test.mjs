import { test } from 'node:test'
import assert from 'node:assert/strict'
import { seasonOn } from '../src/seasonal/seasons.js'

test('snow from December to mid January, across the new year', () => {
  assert.equal(seasonOn(new Date(2026, 11, 1)), 'snow')
  assert.equal(seasonOn(new Date(2027, 0, 15)), 'snow')
  assert.equal(seasonOn(new Date(2027, 0, 16)), null)
  assert.equal(seasonOn(new Date(2026, 10, 30)), null)
})
