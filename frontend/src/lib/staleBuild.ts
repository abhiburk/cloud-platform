/**
 * After a deploy, an open tab still references the previous build's file names, which no longer exist. When loading
 * one of them fails, load the page again (once per path) so the tab picks up the new build instead of breaking.
 */
const KEY = 'stale-build-reload'

export function isStaleBuildError(error: unknown): boolean {
  const message = error instanceof Error ? error.message : String(error)
  return /Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed|Unable to preload CSS/i.test(message)
}

export function reloadForNewBuild(path: string): void {
  if (sessionStorage.getItem(KEY) === path) return // already tried for this path: let the error surface
  sessionStorage.setItem(KEY, path)
  window.location.assign(path)
}

export function installStaleBuildRecovery(): void {
  // Vite reports failed chunk preloads with this event.
  window.addEventListener('vite:preloadError', (event) => {
    event.preventDefault()
    reloadForNewBuild(window.location.pathname + window.location.search)
  })
  // A successful load clears the marker, so a later deploy can recover again.
  window.addEventListener('load', () => sessionStorage.removeItem(KEY))
}
