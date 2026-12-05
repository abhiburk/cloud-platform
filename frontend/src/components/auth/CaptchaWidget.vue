<script setup lang="ts">
// The robot check on the sign-in screens (admin → Settings → Captcha): Cloudflare Turnstile, Google reCAPTCHA v2
// (checkbox) or v3 (invisible), or hCaptcha, whichever is in use. The page asks it for a token when submitting.
import { onBeforeUnmount, onMounted, ref } from 'vue'

import { useSite } from '@/stores/site'

interface Widgets {
  render: (el: HTMLElement, options: Record<string, unknown>) => unknown
  reset: (id?: unknown) => void
  ready?: (callback: () => void) => void
  execute?: (key: string, options: { action: string }) => Promise<string>
  remove?: (id: unknown) => void
}
type CaptchaWindow = Window & { turnstile?: Widgets; grecaptcha?: Widgets; hcaptcha?: Widgets }

const props = defineProps<{ action: string }>()
const site = useSite()
const el = ref<HTMLElement | null>(null)
const token = ref<string | null>(null)
const failed = ref(false)
let widget: unknown = null

const provider = site.captcha.provider
const key = site.captcha.site_key ?? ''
const SCRIPTS: Record<string, string> = {
  turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
  recaptcha_v2: 'https://www.google.com/recaptcha/api.js?render=explicit',
  recaptcha_v3: `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(key)}`,
  hcaptcha: 'https://js.hcaptcha.com/1/api.js?render=explicit',
}
const GLOBALS: Record<string, keyof CaptchaWindow> = { turnstile: 'turnstile', recaptcha_v2: 'grecaptcha', recaptcha_v3: 'grecaptcha', hcaptcha: 'hcaptcha' }

const api = (): Widgets | undefined => {
  const name = provider ? GLOBALS[provider] : undefined
  return name ? ((window as CaptchaWindow)[name] as Widgets | undefined) : undefined
}

function load(src: string): Promise<void> {
  const existing = document.querySelector<HTMLScriptElement>(`script[src="${src}"]`)
  if (existing?.dataset.loaded) return Promise.resolve()
  return new Promise((resolve, reject) => {
    const script = existing ?? Object.assign(document.createElement('script'), { src, async: true, defer: true })
    script.addEventListener('load', () => { script.dataset.loaded = '1'; resolve() })
    script.addEventListener('error', () => reject(new Error('captcha script')))
    if (!existing) document.head.appendChild(script)
  })
}

/** The provider's script may still be setting itself up after it loads. */
async function ready(): Promise<Widgets> {
  for (let i = 0; i < 50; i++) {
    const widgets = api()
    if (widgets) {
      if (widgets.ready) await new Promise<void>((resolve) => widgets.ready?.(resolve))
      return widgets
    }
    await new Promise((resolve) => setTimeout(resolve, 100))
  }
  throw new Error('captcha not ready')
}

onMounted(async () => {
  if (!provider || !key) return
  try {
    await load(SCRIPTS[provider] ?? '')
    if (provider === 'recaptcha_v3' || !el.value) return
    const widgets = await ready()
    widget = widgets.render(el.value, { sitekey: key, callback: (t: string) => { token.value = t }, 'expired-callback': () => { token.value = null } })
  } catch {
    failed.value = true
  }
})

onBeforeUnmount(() => {
  if (widget !== null) api()?.remove?.(widget)
})

/** The token to send: v3 asks Google now; the others give the one the person earned (null: not done yet). */
async function getToken(): Promise<string | null> {
  if (provider === 'recaptcha_v3') {
    const widgets = await ready()
    return (await widgets.execute?.(key, { action: props.action })) ?? null
  }
  return token.value
}

/** A token is used once: after a refused attempt, the check starts again. */
function reset(): void {
  token.value = null
  if (widget !== null) api()?.reset(widget)
}

defineExpose({ getToken, reset })
</script>

<template>
  <div v-if="provider && provider !== 'recaptcha_v3'" data-testid="captcha">
    <div ref="el" class="min-h-[65px]" />
    <p v-if="failed" class="text-sm text-destructive">The robot check couldn't load. Check your connection or ad blocker, then reload the page.</p>
  </div>
</template>
