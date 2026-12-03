import { api } from '@/lib/api'
import type { TicketCategory } from '@/lib/support'

/** Help guides (docs/SUPPORT.md §4): topics, and guides written by staff, rendered on the server (no raw HTML). */
export interface HelpTopic { slug: string; name: string; description: string | null; count: number }
export interface HelpGuide { slug: string; title: string; summary: string; topic: { slug: string; name: string }; updated_at: string }
export interface HelpGuideFull extends HelpGuide { html: string; ticket_category: TicketCategory | null; related: HelpGuide[] }

export const helpApi = {
  topics: async () => (await api.get<{ data: HelpTopic[] }>('/api/v1/help/topics')).data.data,
  guides: async (params: { topic?: string; q?: string; category?: TicketCategory; limit?: number }) =>
    (await api.get<{ data: HelpGuide[] }>('/api/v1/help/articles', { params })).data.data,
  guide: async (slug: string) => (await api.get<{ data: HelpGuideFull }>(`/api/v1/help/articles/${slug}`)).data.data,
}

/** Two letters for a topic's tile: "Virtual machines" → "Vi", from the first word. */
export const topicInitials = (name: string) => name.trim().slice(0, 2)
