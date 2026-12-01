import type { Component } from 'vue'
import { CreditCard, LayoutGrid, Network, Server, Users } from 'lucide-vue-next'

export interface NavLink { title: string; to?: string }
export interface NavSection { title: string; icon: Component; to?: string; items?: NavLink[] }

/**
 * The portal menu. A link without `to` belongs to a later slice and shows as "soon" instead of leading nowhere.
 * The command palette and breadcrumbs read the same list.
 */
export const navigation: NavSection[] = [
  { title: 'Dashboard', icon: LayoutGrid, to: '/' },
  { title: 'Compute', icon: Server, items: [{ title: 'Virtual machines', to: '/virtual-machines' }, { title: 'Volumes', to: '/volumes' }, { title: 'SSH keys', to: '/ssh-keys' }] },
  { title: 'Networking', icon: Network, items: [{ title: 'Networks', to: '/networks' }] },
  { title: 'Billing', icon: CreditCard, items: [{ title: 'Overview', to: '/billing' }, { title: 'Invoices', to: '/billing/invoices' }, { title: 'Payments', to: '/billing/payments' }, { title: 'Wallet', to: '/billing/wallet' }, { title: 'Payment methods', to: '/billing/payment-methods' }, { title: 'Add funds', to: '/billing/add-funds' }, { title: 'Billing details', to: '/billing/details' }] },
  { title: 'Organization', icon: Users, items: [{ title: 'Team', to: '/team' }, { title: 'Settings' }, { title: 'Security', to: '/security' }] },
]
