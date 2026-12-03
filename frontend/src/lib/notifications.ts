import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'

import { api } from '@/lib/api'
import type { ListMeta } from '@/lib/compute'

/** The inbox: one organization's notifications plus the person's own (security), newest first. */
export type NotificationLevel = 'info' | 'success' | 'warning' | 'danger'
export interface PortalNotification {
  id: string
  category: 'security' | 'resources' | 'billing' | 'team' | 'support' | 'product' | null
  title: string
  body: string
  /** a portal path to open, e.g. /virtual-machines/… */
  link: string | null
  level: NotificationLevel
  organization_id: string | null
  read_at: string | null
  created_at: string
}
export interface NotificationSetting {
  category: string; label: string; description: string
  email: boolean; portal: boolean; locked: boolean; portal_available: boolean; per_organization: boolean
}

export const notificationsApi = {
  list: async (org: string | undefined, query: { status?: string; page?: number; per_page?: number } = {}) =>
    (await api.get<{ data: PortalNotification[]; meta: ListMeta }>('/api/v1/me/notifications', { params: { organization_id: org, ...query } })).data,
  unread: async (org: string | undefined) => (await api.get<{ data: { unread: number } }>('/api/v1/me/notifications/unread-count', { params: { organization_id: org } })).data.data.unread,
  read: async (id: string) => (await api.post<{ data: PortalNotification }>(`/api/v1/me/notifications/${id}/read`)).data.data,
  readAll: async (org: string | undefined) => (await api.post('/api/v1/me/notifications/read-all', { organization_id: org })).data,
  settings: async (org: string) => (await api.get<{ data: NotificationSetting[] }>(`/api/v1/organizations/${org}/notification-preferences`)).data.data,
  saveSettings: async (org: string, preferences: Record<string, { email?: boolean; portal?: boolean }>) =>
    (await api.put<{ data: NotificationSetting[] }>(`/api/v1/organizations/${org}/notification-preferences`, { preferences })).data.data,
}

/** The bell's number: checked every minute (and whenever the inbox changes). */
export function useUnreadCount(org: Ref<string | undefined>) {
  return useQuery({
    queryKey: computed(() => ['notifications', org.value, 'unread']),
    queryFn: () => notificationsApi.unread(org.value),
    refetchInterval: 60_000,
    refetchOnWindowFocus: true,
  })
}
