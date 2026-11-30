/**
 * The theme collection (design pack §8). A theme names its CSS (`[data-theme=…]` variables) and the layouts it uses,
 * picked by name, so a theme can change the whole shell and the sign-in screens. Only Workspace exists today; the
 * admin will choose the active theme later (served by the API). Until then it is fixed here.
 */
export interface Theme {
  id: string
  name: string
  layouts: { shell: 'sidebar'; auth: 'split' }
  brand: { name: string; tagline: string; pitch: string }
}

export const themes: Record<string, Theme> = {
  workspace: {
    id: 'workspace',
    name: 'Workspace',
    layouts: { shell: 'sidebar', auth: 'split' },
    brand: {
      name: 'Jeev Cloud',
      tagline: 'Servers in Mumbai and Pune, billed by the hour.',
      pitch: 'Launch a machine in under a minute. Pay from a prepaid wallet or later by invoice, with GST invoices every month.',
    },
  },
}

export const activeTheme: Theme = themes.workspace!

export function applyTheme(theme: Theme = activeTheme): void {
  document.documentElement.dataset.theme = theme.id
}
