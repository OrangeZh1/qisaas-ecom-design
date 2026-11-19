import type { HistoryState, RouterHistory } from 'vue-router'

export const QUERY_ROUTE_KEY = 'route'

const MAX_ROUTE_LENGTH = 4096

type HistoryListener = Parameters<RouterHistory['listen']>[0]

interface LocationLike {
  pathname: string
  search: string
  hash: string
}

function normalizeBase(base: string): string {
  const trimmed = base.trim()
  const withLeadingSlash = trimmed.startsWith('/') ? trimmed : `/${trimmed}`
  return withLeadingSlash.endsWith('/') ? withLeadingSlash : `${withLeadingSlash}/`
}

function normalizeRouteLocation(value: string): string {
  const route = value.trim()
  if (
    route.length === 0 ||
    route.length > MAX_ROUTE_LENGTH ||
    !route.startsWith('/') ||
    route.startsWith('//') ||
    /[\\\p{Cc}]/u.test(route)
  ) {
    return '/'
  }
  return route
}

function routeFromPathname(pathname: string, base: string): string {
  const baseWithoutTrailingSlash = base.slice(0, -1)
  if (pathname === baseWithoutTrailingSlash || pathname === base) return '/'
  if (pathname.startsWith(base)) return `/${pathname.slice(base.length)}`
  if (base === '/') return pathname.startsWith('/') ? pathname : `/${pathname}`
  return '/'
}

export function decodeQueryRouteLocation(
  location: LocationLike,
  base: string,
  key = QUERY_ROUTE_KEY,
): string {
  const normalizedBase = normalizeBase(base)
  const search = new URLSearchParams(location.search)
  const encodedRoute = search.get(key)
  if (encodedRoute !== null) return normalizeRouteLocation(encodedRoute)

  const path = routeFromPathname(location.pathname, normalizedBase)
  return normalizeRouteLocation(`${path}${location.search}${location.hash}`)
}

/**
 * Reads query parameters before or after createQueryHistory has moved them
 * into the encoded route value. OAuth callback windows can be rewritten as
 * soon as the app boots, so consumers must support both representations.
 */
export function queryRouteSearchParams(searchValue: string, key = QUERY_ROUTE_KEY): URLSearchParams {
  const outer = new URLSearchParams(searchValue)
  const encodedRoute = outer.get(key)
  if (encodedRoute === null) return outer

  const params = new URLSearchParams(outer)
  params.delete(key)
  const route = normalizeRouteLocation(encodedRoute)
  const queryAt = route.indexOf('?')
  if (queryAt < 0) return params
  const hashAt = route.indexOf('#', queryAt + 1)
  const internal = new URLSearchParams(route.slice(queryAt + 1, hashAt < 0 ? undefined : hashAt))
  internal.forEach((value, name) => {
    if (!params.has(name)) params.append(name, value)
  })
  return params
}

export function encodeQueryRouteHref(
  location: string,
  base: string,
  key = QUERY_ROUTE_KEY,
): string {
  const normalizedBase = normalizeBase(base)
  const route = normalizeRouteLocation(location)
  if (route === '/') return normalizedBase

  const search = new URLSearchParams([[key, route]])
  return `${normalizedBase}?${search.toString()}`
}

function scrollPosition(): HistoryState {
  return { left: window.scrollX, top: window.scrollY }
}

function statePosition(state: HistoryState | null): number {
  return typeof state?.position === 'number' ? state.position : Math.max(0, window.history.length - 1)
}

function buildState(
  back: string | null,
  current: string,
  forward: string | null,
  position: number,
  replaced = false,
): HistoryState {
  return {
    back,
    current,
    forward,
    position,
    replaced,
    scroll: null,
  }
}

/**
 * Keeps every public URL on the tenant root and stores the Vue route in a
 * query parameter. This avoids server-side SPA rewrites while preserving
 * normal Vue Router navigation, browser history and refresh behavior.
 */
export function createQueryHistory(base: string, key = QUERY_ROUTE_KEY): RouterHistory {
  const normalizedBase = normalizeBase(base)
  let currentLocation = decodeQueryRouteLocation(window.location, normalizedBase, key)
  let currentState = {
    ...buildState(null, currentLocation, null, statePosition(window.history.state), true),
    ...window.history.state,
    current: currentLocation,
    position: statePosition(window.history.state),
    replaced: true,
  } as HistoryState
  let listeners: HistoryListener[] = []
  let pauseLocation: string | null = null

  window.history.replaceState(
    currentState,
    '',
    encodeQueryRouteHref(currentLocation, normalizedBase, key),
  )

  function changeLocation(location: string, state: HistoryState, replace: boolean): void {
    const route = normalizeRouteLocation(location)
    const href = encodeQueryRouteHref(route, normalizedBase, key)
    window.history[replace ? 'replaceState' : 'pushState'](state, '', href)
    currentLocation = route
    currentState = state
  }

  function replace(location: string, data: HistoryState = {}): void {
    const route = normalizeRouteLocation(location)
    const state = {
      ...window.history.state,
      ...buildState(
        typeof currentState.back === 'string' ? currentState.back : null,
        route,
        typeof currentState.forward === 'string' ? currentState.forward : null,
        statePosition(currentState),
        true,
      ),
      ...data,
      position: statePosition(currentState),
    } as HistoryState
    changeLocation(route, state, true)
  }

  function push(location: string, data: HistoryState = {}): void {
    const route = normalizeRouteLocation(location)
    const position = statePosition(currentState)
    const previousState = {
      ...currentState,
      ...window.history.state,
      current: currentLocation,
      forward: route,
      scroll: scrollPosition(),
      position,
    } as HistoryState
    window.history.replaceState(
      previousState,
      '',
      encodeQueryRouteHref(currentLocation, normalizedBase, key),
    )

    const nextState = {
      ...buildState(currentLocation, route, null, position + 1),
      ...data,
      position: position + 1,
    } as HistoryState
    changeLocation(route, nextState, false)
  }

  function popStateHandler(event: PopStateEvent): void {
    const to = decodeQueryRouteLocation(window.location, normalizedBase, key)
    const from = currentLocation
    const fromState = currentState
    const state = event.state as HistoryState | null
    let delta = 0

    if (state) {
      currentLocation = to
      currentState = state
      if (pauseLocation === from) {
        pauseLocation = null
        return
      }
      delta = statePosition(state) - statePosition(fromState)
    } else {
      replace(to)
    }

    const direction = delta > 0 ? 'forward' : delta < 0 ? 'back' : ''
    const navigation = {
      delta,
      type: 'pop',
      direction,
    } as Parameters<HistoryListener>[2]
    listeners.forEach((listener) => {
      listener(to, from, navigation)
    })
  }

  function saveScrollPosition(): void {
    if (!window.history.state) return
    const state = { ...window.history.state, scroll: scrollPosition() } as HistoryState
    window.history.replaceState(state, '', encodeQueryRouteHref(currentLocation, normalizedBase, key))
    currentState = state
  }

  function listen(callback: HistoryListener): () => void {
    listeners.push(callback)
    return () => {
      listeners = listeners.filter((listener) => listener !== callback)
    }
  }

  function go(delta: number, triggerListeners = true): void {
    if (!triggerListeners) pauseLocation = currentLocation
    window.history.go(delta)
  }

  function destroy(): void {
    listeners = []
    window.removeEventListener('popstate', popStateHandler)
    window.removeEventListener('pagehide', saveScrollPosition)
    document.removeEventListener('visibilitychange', visibilityChangeHandler)
  }

  function visibilityChangeHandler(): void {
    if (document.visibilityState === 'hidden') saveScrollPosition()
  }

  window.addEventListener('popstate', popStateHandler)
  window.addEventListener('pagehide', saveScrollPosition)
  document.addEventListener('visibilitychange', visibilityChangeHandler)

  return {
    base: normalizedBase,
    get location() {
      return currentLocation
    },
    get state() {
      return currentState
    },
    push,
    replace,
    go,
    listen,
    createHref: (location) => encodeQueryRouteHref(location, normalizedBase, key),
    destroy,
  }
}
