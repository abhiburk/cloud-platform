import { createRouter, createWebHistory } from 'vue-router'

import { useAuth } from '@/stores/auth'

declare module 'vue-router' {
  interface RouteMeta {
    /** Only for signed-out visitors (sign-in, sign-up…). */
    guest?: boolean
    /** Needs a signed-in user with a verified email. */
    auth?: boolean
    /** Signed in, email not verified yet is fine. */
    signedIn?: boolean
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
    {
      path: '/',
      component: () => import('@/layouts/AppLayout.vue'),
      meta: { auth: true },
      children: [
        { path: '', name: 'dashboard', component: () => import('@/views/app/DashboardView.vue'), meta: { title: 'Dashboard' } },
        { path: 'security', name: 'security', component: () => import('@/views/app/SecurityView.vue'), meta: { section: 'Organization', title: 'Security' } },
      ],
    },
    { path: '/:pathMatch(.*)*', name: 'not-found', component: () => import('@/views/NotFoundView.vue') },
  ],
})

router.beforeEach(async (to) => {
  const auth = useAuth()
  if (!auth.loaded) await auth.fetchUser()
  const user = auth.user

  if (to.meta.guest && user) return user.email_verified ? '/' : { name: 'verify-email' }
  if ((to.meta.auth || to.meta.signedIn) && !user) return { name: 'sign-in', query: to.fullPath === '/' ? {} : { redirect: to.fullPath } }
  if (to.meta.auth && user && !user.email_verified) return { name: 'verify-email' }
  if (to.name === 'verify-email' && user?.email_verified) return '/'
  return true
})

export default router
