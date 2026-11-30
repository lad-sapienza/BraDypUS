// Which thumbnails failed to load, so the UI can step down: thumbnail → original → placeholder.
//
// The server answers a plain 404 when a thumbnail cannot be produced (an image the server cannot
// decode, a disabled preset, …) and never falls back to the original itself. The browser can often
// still show the original, and when it cannot, a neutral icon beats a broken-image glyph.
// Reactive, so every <img>/<AImage> bound to `thumbSrc()` re-renders when a failure is recorded.
import { reactive } from 'vue'

const failed = reactive(new Set())

const key = f => f?.uuid ?? f?.id ?? null

/** Neutral "picture" icon, a self-contained SVG data URI (it cannot fail to load). */
export const IMAGE_PLACEHOLDER =
  'data:image/svg+xml;utf8,' + encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 48" fill="none" stroke="#9aa0a6" stroke-width="2.5">' +
    '<rect x="4" y="4" width="56" height="40" rx="4" fill="#f1f3f4"/>' +
    '<circle cx="20" cy="18" r="4"/><path d="M6 40l16-14 10 9 8-7 18 12" stroke-linejoin="round"/></svg>'
  )

export function thumbFailed(f) { const k = key(f); return k != null && failed.has(k) }
export function markThumbFailed(f) { const k = key(f); if (k != null) failed.add(k) }
export function resetThumbFailures() { failed.clear() }
