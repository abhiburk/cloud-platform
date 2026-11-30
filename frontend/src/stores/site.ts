import { defineStore } from 'pinia'
import { ref } from 'vue'

import { api } from '@/lib/api'

export interface Brand {
  name: string
  theme: string
  /** ISO code sign-up starts with. */
  default_country: string
  logo_url: string | null
  favicon_url: string | null
  headline: string
  pitch: string | null
  highlights: string[]
  footer_line: string | null
  support_email: string | null
  support_phone: string | null
  company_legal_name: string | null
  company_address: string | null
}
export interface LegalLink { kind: string; slug: string; title: string; version: string; effective_at: string; external_url: string | null; accepted_at_sign_up: boolean }

/** The operator's branding and legal documents (admin → Branding, Legal documents), loaded before the app renders. */
export const useSite = defineStore('site', () => {
  const brand = ref<Brand>({
    name: 'Cloud', theme: 'workspace', default_country: 'IN', logo_url: null, favicon_url: null, headline: '', pitch: null, highlights: [], footer_line: null,
    support_email: null, support_phone: null, company_legal_name: null, company_address: null,
  })
  const legal = ref<LegalLink[]>([])

  async function load(): Promise<void> {
    try {
      const data = (await api.get<{ data: { brand: Brand; legal: LegalLink[] } }>('/api/v1/site')).data.data
      brand.value = data.brand
      legal.value = data.legal
    } catch {
      // The portal still works with neutral defaults if branding cannot be loaded.
    }
    document.title = brand.value.name
    if (brand.value.favicon_url) {
      const icon = document.querySelector<HTMLLinkElement>('link[rel="icon"]') ?? document.head.appendChild(Object.assign(document.createElement('link'), { rel: 'icon' }))
      icon.href = brand.value.favicon_url
    }
  }

  /** Where a legal document is read: our page, or the operator's own site. */
  const href = (doc: LegalLink) => doc.external_url ?? `/legal/${doc.slug}`

  return { brand, legal, load, href }
})
