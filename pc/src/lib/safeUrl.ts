const EXPLICIT_SCHEME = /^[a-z][a-z\d+.-]*:/i
const SAFE_IMAGE_DATA = /^data:image\/(?:avif|gif|jpe?g|png|webp);base64,[a-z\d+/=\s]+$/i

function hasControlCharacters(value: string): boolean {
  return Array.from(value).some((character) => {
    const code = character.charCodeAt(0)
    return code <= 0x1f || code === 0x7f
  })
}

function browserOrigin(explicitOrigin = ''): string {
  const candidate = explicitOrigin || (typeof window !== 'undefined' ? window.location.origin : '')
  try {
    const url = new URL(candidate)
    return url.protocol === 'http:' || url.protocol === 'https:' ? url.origin : ''
  } catch {
    return ''
  }
}

/**
 * Normalizes an asset URL accepted from an API response. Root/route-relative URLs
 * stay on the current origin; absolute URLs must use HTTP(S). Protocol-relative,
 * credential-bearing, script and data URLs fail closed.
 */
export function normalizeWebResourceUrl(value: unknown, explicitOrigin = ''): string {
  const raw = String(value ?? '').trim()
  const origin = browserOrigin(explicitOrigin)
  if (!raw || !origin || hasControlCharacters(raw) || raw.includes('\\') || raw.startsWith('//')) return ''

  try {
    const url = new URL(raw, `${origin}/`)
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) return ''
    if (!EXPLICIT_SCHEME.test(raw) && url.origin !== origin) return ''
    return url.toString()
  } catch {
    return ''
  }
}

/** Navigation links intentionally accept only anchors, root-relative paths and HTTP(S). */
export function normalizeNavigationLink(value: unknown, fallback = '', explicitOrigin = ''): string {
  const raw = String(value ?? '').trim()
  if (!raw || hasControlCharacters(raw) || raw.includes('\\') || raw.startsWith('//')) return fallback
  if (raw.startsWith('#')) return raw
  if (raw.startsWith('/')) {
    const normalized = normalizeWebResourceUrl(raw, explicitOrigin)
    if (!normalized) return fallback
    const url = new URL(normalized)
    return `${url.pathname}${url.search}${url.hash}`
  }
  return /^https?:\/\//i.test(raw) ? normalizeWebResourceUrl(raw, explicitOrigin) || fallback : fallback
}

/** Local previews may additionally use same-origin blob URLs or raster-only data URLs. */
export function normalizeImagePreviewUrl(value: unknown, explicitOrigin = ''): string {
  const raw = String(value ?? '').trim()
  const origin = browserOrigin(explicitOrigin)
  if (!raw || !origin || hasControlCharacters(raw)) return ''
  if (SAFE_IMAGE_DATA.test(raw)) return raw
  if (raw.startsWith(`blob:${origin}/`)) return raw
  return normalizeWebResourceUrl(raw, origin)
}
