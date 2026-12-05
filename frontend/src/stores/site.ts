import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { api } from '@/lib/api'

export interface Brand {
  name: string
  theme: string
  /** ISO code sign-up starts with. */
  default_country: string
  logo_url: string | null
  /** For dark backgrounds (dark mode); falls back to logo_url. */
  logo_dark_url: string | null
  website_url: string | null
  /** Where customers check for outages. */
  status_page_url: string | null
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
/** The robot check in use (admin → Settings → Captcha); no provider: none. */
export interface CaptchaSettings { provider: 'turnstile' | 'recaptcha_v2' | 'recaptcha_v3' | 'hcaptcha' | null; site_key: string | null; sign_in_after: number }
export interface Language { code: string; name: string }
export interface LegalLink { kind: string; slug: string; title: string; version: string; effective_at: string; external_url: string | null; accepted_at_sign_up: boolean }

/** The operator's branding and legal documents (admin → Branding, Legal documents), loaded before the app renders. */
export const useSite = defineStore('site', () => {
  const brand = ref<Brand>({
    name: 'Cloud', theme: 'workspace', default_country: 'IN', logo_url: null, logo_dark_url: null, website_url: null, status_page_url: null, favicon_url: null, headline: '', pitch: null, highlights: [], footer_line: null,
    support_email: null, support_phone: null, company_legal_name: null, company_address: null,
  })
  const legal = ref<LegalLink[]>([])
  const captcha = ref<CaptchaSettings>({ provider: null, site_key: null, sign_in_after: 3 })
  /** Languages offered for emails (admin → Settings → Languages), English first. */
  const languages = ref<Language[]>([{ code: 'en', name: 'English' }])

  async function load(): Promise<void> {
    try {
      const data = (await api.get<{ data: { brand: Brand; legal: LegalLink[]; captcha?: CaptchaSettings; languages?: Language[] } }>('/api/v1/site')).data.data
      if (data.languages?.length) languages.value = data.languages
      brand.value = data.brand
      legal.value = data.legal
      if (data.captcha) captcha.value = data.captcha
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
  /** The operator's own status page, else the portal's (/status). */
  const statusHref = computed(() => brand.value.status_page_url ?? '/status')

  return { brand, legal, captcha, languages, load, href, statusHref }
})
