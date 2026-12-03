import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'

import { api } from '@/lib/api'

/** A marketplace app: a ready machine (an image plus a startup script run on first boot). */
export interface MarketplaceApp {
  id: string
  slug: string
  name: string
  summary: string
  category: string
  category_name: string
  logo_url: string | null
  /** Catalogue images (by name) it can be made on now. */
  images: string[]
  requirements: { vcpus: number | null; memory_mb: number | null; disk_gb: number | null; public_ip: boolean }
  ports: { port: number; protocol: string; purpose: string }[]
  install_minutes: number | null
  /** A paid add-on suggested with it (its code; the price is in the catalog's add-ons). */
  addon: string | null
  description?: string | null
  /** Notes for once it is installed; {{public_ip}} etc. are filled in on the machine's page. */
  after_install?: string | null
}

const base = (org: string) => `/api/v1/organizations/${org}/marketplace`
export const marketplaceApi = {
  apps: async (org: string) => (await api.get<{ data: MarketplaceApp[] }>(`${base(org)}/apps`)).data.data,
  app: async (org: string, slug: string) => (await api.get<{ data: MarketplaceApp }>(`${base(org)}/apps/${slug}`)).data.data,
}

export function useMarketplace(org: Ref<string | undefined>) {
  return useQuery({ queryKey: computed(() => ['marketplace', org.value]), queryFn: () => marketplaceApi.apps(org.value!), enabled: computed(() => !!org.value), staleTime: 300_000 })
}

/** Short words for what an app needs: its images, memory, public IP. */
export function appTags(a: MarketplaceApp): string[] {
  const memory = a.requirements.memory_mb ? `${Math.round((a.requirements.memory_mb / 1024) * 10) / 10} GB+` : null
  return [...a.images.slice(0, 2), ...(memory ? [memory] : []), ...(a.requirements.public_ip ? ['Public IP'] : [])]
}

/** "{{public_ip}}" and friends, for the app page where there is no machine yet. */
export const withoutMachine = (text: string) => text.replace(/\{\{\s*public_ip\s*\}\}/g, "<your machine's IP>").replace(/\{\{\s*username\s*\}\}/g, 'the default user')
  .replace(/\{\{\s*(machine_name|hostname)\s*\}\}/g, 'your machine')
