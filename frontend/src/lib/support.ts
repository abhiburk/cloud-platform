import { api } from '@/lib/api'

/** Support tickets (docs/SUPPORT.md). `waiting_on_customer`: staff answered and wait for you. */
export type TicketStatus = 'open' | 'waiting_on_customer' | 'resolved'
export type TicketCategory = 'machines' | 'network' | 'storage' | 'billing' | 'account' | 'other'
export type TicketPriority = 'low' | 'normal' | 'high' | 'urgent'

export interface TicketSummary {
  id: string
  number: string
  subject: string
  category: TicketCategory
  priority: TicketPriority
  status: TicketStatus
  about: { type: 'machine' | 'reference'; id: string | null; label: string | null } | null
  last_message_at: string
  last_message_by: 'customer' | 'staff'
  preview: string | null
  resolved_at: string | null
  created_at: string
  /** When we aim to answer your latest message (null: not our turn), and the target it was given. */
  respond_by: string | null
  first_response_at: string | null
  target: { plan: string | null; minutes: number; text: string } | null
}
/** The organization's support plan and how soon we answer, by priority. */
export interface SupportPlan { name: string; around_the_clock: boolean; answers: Record<TicketPriority, string> }
export interface TicketMessage { id: string; from: 'customer' | 'staff'; author: string; body: string; /** staff's Markdown as safe HTML (customers: null) */ body_html?: string | null; created_at: string; attachments: { id: string; name: string; mime: string; size: number }[] }
export interface Ticket extends TicketSummary { messages: TicketMessage[] }

export const categoryText: Record<TicketCategory, string> = { machines: 'Machines', network: 'Network', storage: 'Storage', billing: 'Billing', account: 'Account', other: 'Something else' }
export const priorityText: Record<TicketPriority, string> = { low: 'Low', normal: 'Normal', high: 'High', urgent: 'Urgent' }
export const statusText: Record<TicketStatus, string> = { open: 'Open', waiting_on_customer: 'Waiting on you', resolved: 'Resolved' }
export const statusClass: Record<TicketStatus, string> = { open: 'bg-secondary text-secondary-foreground', waiting_on_customer: 'bg-warning text-warning-foreground', resolved: 'bg-muted text-muted-foreground' }

const base = (org: string) => `/api/v1/organizations/${org}/support`
/** A form with its files (multipart), for a new ticket or a reply. */
function form(fields: Record<string, string | null | undefined>, files: File[]): FormData {
  const data = new FormData()
  for (const [k, v] of Object.entries(fields)) if (v !== null && v !== undefined && v !== '') data.append(k, v)
  for (const f of files) data.append('files[]', f)
  return data
}

export const supportApi = {
  tickets: async (org: string, status: 'active' | TicketStatus, q: string) =>
    (await api.get<{ data: TicketSummary[]; counts: Record<TicketStatus, number>; plan: SupportPlan }>(`${base(org)}/tickets`, { params: { status, q: q || undefined } })).data,
  ticket: async (org: string, id: string) => (await api.get<{ data: Ticket }>(`${base(org)}/tickets/${id}`)).data.data,
  open: async (org: string, fields: { subject: string; category: TicketCategory; priority: TicketPriority; body: string; machine_id?: string | null; reference?: string | null }, files: File[]) =>
    (await api.post<{ data: Ticket }>(`${base(org)}/tickets`, form(fields, files))).data.data,
  reply: async (org: string, id: string, body: string, files: File[]) => (await api.post<{ data: Ticket }>(`${base(org)}/tickets/${id}/replies`, form({ body }, files))).data.data,
  resolve: async (org: string, id: string) => (await api.post<{ data: Ticket }>(`${base(org)}/tickets/${id}/resolve`)).data.data,
  attachmentUrl: (org: string, id: string) => `${base(org)}/attachments/${id}`,
}

export const fileSize = (bytes: number) => (bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`)
