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

/** One of the organization's account services: `pending` while staff set it up (not billed yet), `ended` once cancelled. */
export interface ServiceSubscription { id: string; code: string; name: string; group: string | null; status: 'pending' | 'active' | 'ended' | 'cancelled'; billing_cycle: 'monthly' | 'annual'; note: string | null; delivered_at: string | null; ended_at: string | null; created_at: string }

/** A one-time service ordered: `requested` until our team has done it (then charged), or `cancelled` (never charged). */
export interface ServiceOrder { id: string; code: string; name: string; quantity: number; details: string | null; status: 'requested' | 'done' | 'cancelled'; note: string | null; done_at: string | null; cancelled_at: string | null; created_at: string }

const base = (org: string) => `/api/v1/organizations/${org}/marketplace`
export const marketplaceApi = {
  apps: async (org: string) => (await api.get<{ data: MarketplaceApp[] }>(`${base(org)}/apps`)).data.data,
  app: async (org: string, slug: string) => (await api.get<{ data: MarketplaceApp }>(`${base(org)}/apps/${slug}`)).data.data,
  services: async (org: string) => (await api.get<{ data: ServiceSubscription[] }>(`${base(org)}/services`)).data.data,
  subscribe: async (org: string, code: string, billing_cycle: 'monthly' | 'annual') => (await api.post<{ data: ServiceSubscription }>(`${base(org)}/services`, { code, billing_cycle })).data.data,
  orders: async (org: string) => (await api.get<{ data: ServiceOrder[] }>(`${base(org)}/orders`)).data.data,
  order: async (org: string, body: { code: string; quantity: number; details: string | null }) => (await api.post<{ data: ServiceOrder }>(`${base(org)}/orders`, body)).data.data,
  cancelOrder: async (org: string, id: string) => (await api.delete<{ data: ServiceOrder }>(`${base(org)}/orders/${id}`)).data.data,
  cancel: async (org: string, id: string) => (await api.delete<{ data: ServiceSubscription }>(`${base(org)}/services/${id}`)).data.data,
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
