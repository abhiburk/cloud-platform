import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

import { useSite } from '@/stores/site'

import BrandMark from '../BrandMark.vue'

describe('BrandMark', () => {
  it('shows the dark-background logo in dark mode and on dark panels, the normal one otherwise', () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const site = useSite()
    site.brand = { ...site.brand, name: 'Acme Cloud', logo_url: '/logo.png', logo_dark_url: '/logo-dark.png' }
    const plain = mount(BrandMark, { props: { showName: true }, global: { plugins: [pinia] } })
    const imgs = plain.findAll('img')
    expect(imgs.map((i) => i.attributes('src'))).toEqual(['/logo.png', '/logo-dark.png'])
    expect(imgs[0]?.classes()).toContain('dark:hidden')
    expect(imgs[1]?.classes()).toContain('dark:block')
    expect(plain.text()).toContain('Acme Cloud')

    const inverse = mount(BrandMark, { props: { inverse: true }, global: { plugins: [pinia] } })
    expect(inverse.findAll('img').map((i) => i.attributes('src'))).toEqual(['/logo-dark.png'])

    site.brand = { ...site.brand, logo_dark_url: null }
    const single = mount(BrandMark, { global: { plugins: [pinia] } })
    expect(single.findAll('img').map((i) => i.attributes('src'))).toEqual(['/logo.png'])
  })
})
