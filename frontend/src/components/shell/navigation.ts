import type { Component } from 'vue'
import { CreditCard, LayoutGrid, LifeBuoy, Network, Server, Store, Users } from 'lucide-vue-next'

/** `model`: shown only to organizations billed that way (prepaid tops up a wallet; pay later saves a card). */
export interface NavLink { title: string; to?: string; model?: 'prepaid' | 'postpaid' }
export interface NavSection { title: string; icon: Component; to?: string; items?: NavLink[] }

/**
 * The portal menu. A link without `to` belongs to a later slice and shows as "soon" instead of leading nowhere.
 * The command palette and breadcrumbs read the same list.
 */
export const navigation: NavSection[] = [
  { title: 'Dashboard', icon: LayoutGrid, to: '/' },
  { title: 'Compute', icon: Server, items: [{ title: 'Virtual machines', to: '/virtual-machines' }, { title: 'Volumes', to: '/volumes' }, { title: 'Snapshots', to: '/snapshots' }, { title: 'SSH keys', to: '/ssh-keys' }] },
  { title: 'Networking', icon: Network, items: [{ title: 'Networks', to: '/networks' }, { title: 'VPCs', to: '/vpcs' }] },
  { title: 'Marketplace', icon: Store, to: '/marketplace' },
  { title: 'Billing', icon: CreditCard, items: [{ title: 'Overview', to: '/billing' }, { title: 'Invoices', to: '/billing/invoices' }, { title: 'Payments', to: '/billing/payments' }, { title: 'Subscriptions', to: '/billing/subscriptions' }, { title: 'Costs', to: '/billing/costs' }, { title: 'Discounts & credits', to: '/billing/offers' }, { title: 'Wallet', to: '/billing/wallet', model: 'prepaid' }, { title: 'Add funds', to: '/billing/add-funds', model: 'prepaid' }, { title: 'Payment methods', to: '/billing/payment-methods', model: 'postpaid' }] },
  { title: 'Support', icon: LifeBuoy, to: '/support' },
  { title: 'Organization', icon: Users, items: [{ title: 'Projects', to: '/projects' }, { title: 'Team', to: '/team' }, { title: 'Limits', to: '/organization/limits' }, { title: 'Billing profile', to: '/organization/billing-profile' }, { title: 'Developers', to: '/developers' }, { title: 'Settings', to: '/organization/settings' }] },
]
