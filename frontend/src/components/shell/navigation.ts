import type { Component } from 'vue'
import { Boxes, CreditCard, HardDrive, LayoutGrid, LifeBuoy, Network, Server, Store, Users, Disc3 } from 'lucide-vue-next'

/** `model`: shown only to organizations billed that way (prepaid tops up a wallet; pay later saves a card). */
export interface NavLink { title: string; to?: string; model?: 'prepaid' | 'postpaid'; /** shown only with this permission */ permission?: string }
export interface NavSection { title: string; icon: Component; to?: string; items?: NavLink[] }

/**
 * The portal menu. A link without `to` belongs to a later slice and shows as "soon" instead of leading nowhere.
 * The command palette and breadcrumbs read the same list.
 */
export const navigation: NavSection[] = [
  { title: 'Dashboard', icon: LayoutGrid, to: '/' },
  // Grouped like CloudStack's console (Compute, Storage, Network, later Images); new kinds join their group as they ship.
  { title: 'Compute', icon: Server, items: [{ title: 'Virtual machines', to: '/virtual-machines' }, { title: 'Autoscale groups', to: '/autoscale-groups' }, { title: 'VM snapshots', to: '/snapshots/machines' }, { title: 'SSH key pairs', to: '/ssh-keys' }, { title: 'Affinity groups', to: '/affinity-groups' }] },
  { title: 'Containers', icon: Boxes, items: [{ title: 'Kubernetes', to: '/kubernetes' }] },
  { title: 'Storage', icon: HardDrive, items: [{ title: 'Volumes', to: '/volumes' }, { title: 'Object storage', to: '/buckets' }, { title: 'Volume snapshots', to: '/snapshots/volumes' }, { title: 'Backups', to: '/backups' }] },
  { title: 'Images', icon: Disc3, items: [{ title: 'My templates', to: '/images/templates' }, { title: 'My ISOs', to: '/images/isos' }] },
  { title: 'Network', icon: Network, items: [{ title: 'Guest networks', to: '/networks' }, { title: 'VPCs', to: '/vpcs' }, { title: 'Public IP addresses', to: '/public-ips' }, { title: 'Network ACL lists', to: '/network-acls' }, { title: 'Security groups', to: '/security-groups' }, { title: 'Site-to-site VPN', to: '/site-to-site-vpn' }, { title: 'VPN customer gateways', to: '/vpn-customer-gateways' }, { title: 'VPN users', to: '/vpn-users' }] },
  { title: 'Marketplace', icon: Store, to: '/marketplace' },
  { title: 'Billing', icon: CreditCard, items: [{ title: 'Overview', to: '/billing' }, { title: 'Invoices', to: '/billing/invoices' }, { title: 'Payments', to: '/billing/payments' }, { title: 'Subscriptions', to: '/billing/subscriptions' }, { title: 'Costs', to: '/billing/costs' }, { title: 'Discounts & credits', to: '/billing/offers' }, { title: 'Wallet', to: '/billing/wallet', model: 'prepaid' }, { title: 'Add funds', to: '/billing/add-funds', model: 'prepaid' }, { title: 'Payment methods', to: '/billing/payment-methods', model: 'postpaid' }] },
  { title: 'Support', icon: LifeBuoy, to: '/support' },
  { title: 'Organization', icon: Users, items: [{ title: 'Projects', to: '/projects' }, { title: 'Team', to: '/team' }, { title: 'Activity', to: '/organization/activity', permission: 'members.manage' }, { title: 'Limits', to: '/organization/limits' }, { title: 'Billing profile', to: '/organization/billing-profile' }, { title: 'Developers', to: '/developers' }, { title: 'Settings', to: '/organization/settings' }] },
]
