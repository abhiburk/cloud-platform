/**
 * The theme collection (design pack §8): a theme is the look: its CSS (`[data-theme=…]` variables) and the layouts it
 * uses, picked by name. The words (name, logo, sign-in text) are the operator's branding (admin → Branding), loaded
 * from the API, so one theme serves any operator or region.
 */
export interface Theme {
  id: string
  name: string
  layouts: { shell: 'sidebar'; auth: 'split' }
}

export const themes: Record<string, Theme> = {
  workspace: { id: 'workspace', name: 'Workspace', layouts: { shell: 'sidebar', auth: 'split' } },
}

export let activeTheme: Theme = themes.workspace!

/** Applies the theme the operator chose (falls back to Workspace for an unknown id). */
export function applyTheme(id = 'workspace'): void {
  activeTheme = themes[id] ?? themes.workspace!
  document.documentElement.dataset.theme = activeTheme.id
}
