import test from 'node:test'
import assert from 'node:assert/strict'
import { IMAGE_PLACEHOLDER, markThumbFailed, thumbFailed, resetThumbFailures } from '../src/utils/thumbFallback.js'

const A = { id: 1, uuid: '3f2b8c1e-5d4a-4b7e-9a10-6c2d8e4f1a77', ext: 'png' }
const B = { id: 2, uuid: '8c1d2e3f-0a1b-4c5d-8e6f-7a8b9c0d1e2f', ext: 'jpg' }

test('a failed thumbnail is remembered per file, not for the others', () => {
  resetThumbFailures()
  assert.equal(thumbFailed(A), false)
  markThumbFailed(A)
  assert.equal(thumbFailed(A), true)
  assert.equal(thumbFailed(B), false)
})

test('a file with no key is never recorded as failed', () => {
  resetThumbFailures()
  markThumbFailed({})
  assert.equal(thumbFailed({}), false)
})

test('the placeholder is a self-contained SVG data URI', () => {
  assert.ok(IMAGE_PLACEHOLDER.startsWith('data:image/svg+xml'))
})
