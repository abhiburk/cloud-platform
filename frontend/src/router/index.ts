import { createRouter, createWebHistory } from 'vue-router'

import { pendingInvitation } from '@/lib/invitations'
import { isStaleBuildError, reloadForNewBuild } from '@/lib/staleBuild'
import { useAuth } from '@/stores/auth'

declare module 'vue-router' {
  interface RouteMeta {
    /** Only for signed-out visitors (sign-in, sign-up…). */
    guest?: boolean
    /** Needs a signed-in user with a verified email. */
    auth?: boolean
    /** Signed in, email not verified yet is fine. */
    signedIn?: boolean
    /** Needs a current organization (the app itself). */
    organization?: boolean
    /** Breadcrumb: the menu section and the page title. */
    section?: string
    title?: string
  }
}

const router = createRouter({
  // The app lives at the site root; only the built assets are under /app/.
  history: createWebHistory('/'),
  routes: [
    { path: '/login', name: 'sign-in', component: () => import('@/views/auth/SignInView.vue'), meta: { guest: true } },
    { path: '/signup', name: 'sign-up', component: () => import('@/views/auth/SignUpView.vue'), meta: { guest: true } },
    { path: '/two-factor', name: 'two-factor', component: () => import('@/views/auth/TwoFactorView.vue'), meta: { guest: true } },
    { path: '/forgot-password', name: 'forgot-password', component: () => import('@/views/auth/ForgotPasswordView.vue'), meta: { guest: true } },
    { path: '/reset-password', name: 'reset-password', component: () => import('@/views/auth/ResetPasswordView.vue'), meta: { guest: true } },
    { path: '/verify-email', name: 'verify-email', component: () => import('@/views/auth/VerifyEmailView.vue'), meta: { signedIn: true } },
    { path: '/organizations/create', name: 'organizations.create', component: () => import('@/views/organization/CreateOrganizationView.vue'), meta: { auth: true } },
    { path: '/onboarding', name: 'onboarding', component: () => import('@/views/onboarding/OnboardingView.vue'), meta: { auth: true, organization: true } },
    { path: '/status', name: 'status', component: () => import('@/views/StatusView.vue') },
    { path: '/legal/:slug', name: 'legal', component: () => import('@/views/legal/LegalDocumentView.vue') },
    { path: '/legal-updates', name: 'legal-updates', component: () => import('@/views/legal/AcceptLegalView.vue'), meta: { auth: true } },
    { path: '/invitations/:token', name: 'invitation', component: () => import('@/views/organization/InvitationView.vue') },
    {
      path: '/',
      component: () => import('@/layouts/AppLayout.vue'),
      meta: { auth: true, organization: true },
      children: [
        { path: '', name: 'dashboard', component: () => import('@/views/app/DashboardView.vue'), meta: { title: 'Dashboard' } },
        // Resources follow Laravel's resource routes: /<plural>, /<plural>/create, /<plural>/:<singular> (docs/SLICE_0_DESIGN.md §2).
        { path: 'virtual-machines', name: 'virtual-machines.index', component: () => import('@/views/compute/MachinesView.vue'), meta: { section: 'Compute', title: 'Virtual machines' } },
        { path: 'support', name: 'support', component: () => import('@/views/support/SupportView.vue'), meta: { title: 'Support' } },
        { path: 'support/new', name: 'support.new', component: () => import('@/views/support/NewTicketView.vue'), meta: { section: 'Support', title: 'New ticket' } },
        { path: 'support/topics/:topic', name: 'support.topic', component: () => import('@/views/support/HelpTopicView.vue'), meta: { section: 'Support', title: 'Help topic' } },
        { path: 'support/guides/:guide', name: 'support.guide', component: () => import('@/views/support/HelpGuideView.vue'), meta: { section: 'Support', title: 'Guide' } },
        { path: 'support/tickets', name: 'support.tickets', component: () => import('@/views/support/SupportView.vue'), meta: { title: 'Support' } },
        { path: 'support/:ticket([0-9a-f-]{36})', name: 'support.ticket', component: () => import('@/views/support/SupportView.vue'), meta: { title: 'Support' } },
        { path: 'marketplace', name: 'marketplace', component: () => import('@/views/marketplace/MarketplaceView.vue'), meta: { title: 'Marketplace' } },
        { path: 'marketplace/:app', name: 'marketplace.app', component: () => import('@/views/marketplace/AppView.vue'), meta: { section: 'Marketplace', title: 'App' } },
        { path: 'virtual-machines/create', name: 'virtual-machines.create', component: () => import('@/views/compute/CreateMachineView.vue'), meta: { section: 'Compute', title: 'New virtual machine' } },
        { path: 'virtual-machines/:virtualMachine/:tab?', name: 'virtual-machines.show', component: () => import('@/views/compute/MachineDetailView.vue'), meta: { section: 'Compute', title: 'Virtual machine' } },
        { path: 'volumes', name: 'volumes.index', component: () => import('@/views/storage/VolumesView.vue'), meta: { section: 'Storage', title: 'Volumes' } },
        { path: 'volumes/create', name: 'volumes.create', component: () => import('@/views/storage/CreateVolumeView.vue'), meta: { section: 'Storage', title: 'New volume' } },
        { path: 'networks', name: 'networks.index', component: () => import('@/views/network/NetworksView.vue'), meta: { section: 'Network', title: 'Networks' } },
        { path: 'networks/create', name: 'networks.create', component: () => import('@/views/network/CreateNetworkView.vue'), meta: { section: 'Network', title: 'New network' } },
        { path: 'networks/:network', name: 'networks.show', component: () => import('@/views/network/NetworkDetailView.vue'), meta: { section: 'Network', title: 'Network' } },
        { path: 'public-ips', name: 'public-ips.index', component: () => import('@/views/network/PublicIpsView.vue'), meta: { section: 'Network', title: 'Public IP addresses' } },
        { path: 'public-ips/:publicIp', name: 'public-ips.show', component: () => import('@/views/network/PublicIpDetailView.vue'), meta: { section: 'Network', title: 'Public IP' } },
        { path: 'network-acls', name: 'network-acls.index', component: () => import('@/views/network/NetworkAclListsView.vue'), meta: { section: 'Network', title: 'Network ACL lists' } },
        { path: 'site-to-site-vpn', name: 'site-to-site-vpn.index', component: () => import('@/views/network/SiteToSiteVpnView.vue'), meta: { section: 'Network', title: 'Site-to-site VPN' } },
        { path: 'security-groups', name: 'security-groups.index', component: () => import('@/views/network/SecurityGroupsView.vue'), meta: { section: 'Network', title: 'Security groups' } },
        { path: 'security-groups/:securityGroup', name: 'security-groups.show', component: () => import('@/views/network/SecurityGroupDetailView.vue'), meta: { section: 'Network', title: 'Security group' } },
        { path: 'vpn-users', name: 'vpn-users.index', component: () => import('@/views/network/VpnUsersView.vue'), meta: { section: 'Network', title: 'VPN users' } },
        { path: 'vpn-customer-gateways', name: 'vpn-customer-gateways.index', component: () => import('@/views/network/VpnCustomerGatewaysView.vue'), meta: { section: 'Network', title: 'VPN customer gateways' } },
        { path: 'vpcs', name: 'vpcs.index', component: () => import('@/views/vpc/VpcsView.vue'), meta: { section: 'Network', title: 'VPCs' } },
        { path: 'vpcs/create', name: 'vpcs.create', component: () => import('@/views/vpc/CreateVpcView.vue'), meta: { section: 'Network', title: 'New VPC' } },
        { path: 'vpcs/:vpc', name: 'vpcs.show', component: () => import('@/views/vpc/VpcDetailView.vue'), meta: { section: 'Network', title: 'VPC' } },
        { path: 'images/:kind(templates|isos)', name: 'images.index', component: () => import('@/views/images/ImagesView.vue'), meta: { section: 'Images', title: 'Images' } },
        { path: 'backups', name: 'backups.index', component: () => import('@/views/storage/BackupsView.vue'), meta: { section: 'Storage', title: 'Backups' } },
        { path: 'snapshots/:tab(machines|volumes)?', name: 'snapshots.index', component: () => import('@/views/storage/SnapshotsView.vue'), meta: { section: 'Compute', title: 'Snapshots' } },
        { path: 'buckets', name: 'buckets.index', component: () => import('@/views/objectStorage/BucketsView.vue'), meta: { section: 'Storage', title: 'Object storage' } },
        { path: 'buckets/create', name: 'buckets.create', component: () => import('@/views/objectStorage/CreateBucketView.vue'), meta: { section: 'Storage', title: 'New bucket' } },
        { path: 'buckets/:bucket/:tab?', name: 'buckets.show', component: () => import('@/views/objectStorage/BucketDetailView.vue'), meta: { section: 'Storage', title: 'Bucket' } },
        { path: 'autoscale-groups', name: 'autoscale.index', component: () => import('@/views/autoscale/AutoscaleGroupsView.vue'), meta: { section: 'Compute', title: 'Autoscale groups' } },
        { path: 'autoscale-groups/create', name: 'autoscale.create', component: () => import('@/views/autoscale/CreateAutoscaleGroupView.vue'), meta: { section: 'Compute', title: 'New autoscale group' } },
        { path: 'autoscale-groups/:group/:tab?', name: 'autoscale.show', component: () => import('@/views/autoscale/AutoscaleGroupDetailView.vue'), meta: { section: 'Compute', title: 'Autoscale group' } },
        { path: 'kubernetes', name: 'kubernetes.index', component: () => import('@/views/kubernetes/ClustersView.vue'), meta: { section: 'Containers', title: 'Kubernetes' } },
        { path: 'kubernetes/create', name: 'kubernetes.create', component: () => import('@/views/kubernetes/CreateClusterView.vue'), meta: { section: 'Containers', title: 'New Kubernetes cluster' } },
        { path: 'kubernetes/:cluster/:tab?', name: 'kubernetes.show', component: () => import('@/views/kubernetes/ClusterDetailView.vue'), meta: { section: 'Containers', title: 'Kubernetes cluster' } },
        { path: 'affinity-groups', name: 'affinity-groups.index', component: () => import('@/views/compute/AffinityGroupsView.vue'), meta: { section: 'Compute', title: 'Affinity groups' } },
        { path: 'ssh-keys', name: 'ssh-keys.index', component: () => import('@/views/compute/SshKeysView.vue'), meta: { section: 'Compute', title: 'SSH keys' } },
        { path: 'billing', name: 'billing', component: () => import('@/views/billing/BillingOverviewView.vue'), meta: { section: 'Billing', title: 'Overview' } },
        { path: 'billing/invoices', name: 'invoices.index', component: () => import('@/views/billing/InvoicesView.vue'), meta: { section: 'Billing', title: 'Invoices' } },
        { path: 'billing/invoices/:invoice', name: 'invoices.show', component: () => import('@/views/billing/InvoiceView.vue'), meta: { section: 'Billing', title: 'Invoice' } },
        { path: 'billing/offers', name: 'offers', component: () => import('@/views/billing/OffersView.vue'), meta: { section: 'Billing', title: 'Discounts & credits' } },
        { path: 'billing/costs', name: 'costs', component: () => import('@/views/billing/CostsView.vue'), meta: { section: 'Billing', title: 'Costs' } },
        { path: 'billing/subscriptions', name: 'subscriptions', component: () => import('@/views/billing/SubscriptionsView.vue'), meta: { section: 'Billing', title: 'Subscriptions' } },
        { path: 'billing/renewals', redirect: { name: 'subscriptions', query: { show: 'renewing' } } },
        { path: 'billing/payments', name: 'payments.index', component: () => import('@/views/billing/PaymentsView.vue'), meta: { section: 'Billing', title: 'Payments' } },
        { path: 'billing/wallet', name: 'wallet-transactions.index', component: () => import('@/views/billing/WalletView.vue'), meta: { section: 'Billing', title: 'Wallet' } },
        { path: 'billing/payment-methods', name: 'payment-methods.index', component: () => import('@/views/billing/PaymentMethodsView.vue'), meta: { section: 'Billing', title: 'Payment methods' } },
        { path: 'billing/add-funds', name: 'add-funds', component: () => import('@/views/billing/AddFundsView.vue'), meta: { section: 'Billing', title: 'Add funds' } },
        { path: 'projects', name: 'projects.index', component: () => import('@/views/projects/ProjectsView.vue'), meta: { section: 'Organization', title: 'Projects' } },
        { path: 'projects/create', name: 'projects.create', component: () => import('@/views/projects/CreateProjectView.vue'), meta: { section: 'Organization', title: 'New project' } },
        { path: 'projects/:project/:tab?', name: 'projects.show', component: () => import('@/views/projects/ProjectView.vue'), meta: { section: 'Organization', title: 'Project' } },
        { path: 'organization/billing-profile/:tab?', name: 'billing-profile', component: () => import('@/views/billing/BillingDetailsView.vue'), meta: { section: 'Organization', title: 'Billing profile' } },
        { path: 'organization/billing-details', redirect: { name: 'billing-profile' } },
        { path: 'billing/details', redirect: { name: 'billing-profile' } },
        { path: 'notifications', name: 'notifications.index', component: () => import('@/views/notifications/NotificationsView.vue'), meta: { section: 'Account', title: 'Notifications' } },
        { path: 'account/:tab?', name: 'account', component: () => import('@/views/app/AccountView.vue'), meta: { section: 'Account', title: 'Settings' } },
        { path: 'security', name: 'security', redirect: { name: 'account', params: { tab: 'two-step' } } },
        { path: 'organization/settings/:tab?', name: 'organization-settings', component: () => import('@/views/organization/OrganizationSettingsView.vue'), meta: { section: 'Organization', title: 'Settings' } },
        { path: 'developers', name: 'developers', component: () => import('@/views/developers/DevelopersView.vue'), meta: { section: 'Organization', title: 'Developers' } },
        { path: 'organization/limits', name: 'limits', component: () => import('@/views/organization/LimitsView.vue'), meta: { section: 'Organization', title: 'Limits' } },
        { path: 'organization/activity', name: 'activity', component: () => import('@/views/organization/ActivityView.vue'), meta: { section: 'Organization', title: 'Activity' } },
        { path: 'team', name: 'team', component: () => import('@/views/organization/TeamView.vue'), meta: { section: 'Organization', title: 'Team' } },
      ],
    },
    { path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('@/views/NotFoundView.vue') },
  ],
})

router.beforeEach(async (to) => {
  const auth = useAuth()
  if (!auth.loaded) await auth.fetchUser()
  const user = auth.user

  const invitation = pendingInvitation()
  const home = invitation ? { name: 'invitation', params: { token: invitation } } : '/'

  if (to.meta.guest && user) return user.email_verified ? home : { name: 'verify-email' }
  if ((to.meta.auth || to.meta.signedIn) && !user) return { name: 'sign-in', query: to.fullPath === '/' ? {} : { redirect: to.fullPath } }
  if (to.meta.auth && user && !user.email_verified) return { name: 'verify-email' }
  if (to.name === 'verify-email' && user?.email_verified) return home
  // A new version of the terms (or another document) that must be accepted before going on.
  if (to.meta.auth && user && user.pending_legal?.length && to.name !== 'legal-updates') return { name: 'legal-updates', query: { redirect: to.fullPath } }
  if (to.name === 'legal-updates' && user && !user.pending_legal?.length) return home
  // No organization yet: join the one they were invited to, or get one made for them (named after them; billing
  // setup renames it to the legal name). Naming it is not a sign-up step.
  if (to.meta.organization && user && !user.current_organization) {
    if (invitation) return home
    try {
      await auth.createOrganization(user.name)
      return to.fullPath
    } catch {
      return { name: 'organizations.create' }
    }
  }
  return true
})

// A page file from an older build could not be loaded: reload into the new build instead of failing.
router.onError((error, to) => {
  if (isStaleBuildError(error)) reloadForNewBuild(to.fullPath)
})

export default router
