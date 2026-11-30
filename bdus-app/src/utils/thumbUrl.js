import { apiUrl } from '@/api'
import { originalPath, thumbPath } from '@/utils/filePaths'
import { IMAGE_PLACEHOLDER, markThumbFailed, thumbFailed } from '@/utils/thumbFallback'

export { IMAGE_PLACEHOLDER }

/**
 * URL of the system `thumb` version of an image file (generated on first
 * request, cached server-side). Other image types (svg, avif, …) cannot be
 * derived: for those the caller keeps using the original.
 */
export function thumbUrl(f, fallback) {
  const path = thumbPath(f)
  return path ? apiUrl(path) : fallback
}

/**
 * Source to show for an image file: its thumbnail, or the original once the thumbnail has failed
 * to load (see `onThumbError` / `markThumbFailed`).
 */
export function thumbSrc(f, fallback) {
  if (thumbFailed(f)) {
    const p = originalPath(f)
    return p ? apiUrl(p) : fallback
  }
  return thumbUrl(f, fallback)
}

/**
 * `@error` handler for a plain <img> bound to `thumbSrc(f, …)`: the first failure switches to the
 * original, a second one (the original cannot be shown either) to a neutral placeholder.
 */
export function onThumbError(ev, f) {
  const img = ev.target
  if (!thumbFailed(f) && thumbPath(f)) {
    markThumbFailed(f)
  } else if (img.src !== IMAGE_PLACEHOLDER) {
    img.src = IMAGE_PLACEHOLDER
  }
}
