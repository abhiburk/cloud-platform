import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h, nextTick, ref } from 'vue'

import type { CustomPlan } from '@/lib/compute'

import CustomSizePicker from '../CustomSizePicker.vue'

const plan: CustomPlan = { min_cpu: 1, max_cpu: 16, min_memory_gb: 1, max_memory_gb: 64, min_memory_per_cpu_gb: 1, max_memory_per_cpu_gb: 8,
  memory_prices: { hourly: { unit: 'hour', amount: { amount: '0.25', currency: 'INR' }, monthly: null, excludes_tax: true } } }
const vcpu = { unit: 'hour', amount: { amount: '0.55', currency: 'INR' }, monthly: null, excludes_tax: true as const }

describe('CustomSizePicker', () => {
  it('keeps the choice within the plan\'s limits, memory following the vCPU, and shows the unit prices', async () => {
    const cpu = ref(20)
    const memory = ref(200)
    // As a page uses it: v-model on both.
    const Host = defineComponent({ setup: () => () => h(CustomSizePicker, { plan, vcpuPrice: vcpu, cycle: 'hourly',
      cpu: cpu.value, 'onUpdate:cpu': (v: number) => { cpu.value = v }, memoryGb: memory.value, 'onUpdate:memoryGb': (v: number) => { memory.value = v } }) })
    const wrapper = mount(Host)
    await nextTick()
    await nextTick()
    expect(cpu.value).toBe(16)   // at most 16 vCPU
    expect(memory.value).toBe(64)   // at most 64 GB (16 × 8 would allow 128)
    expect(wrapper.text()).toContain('₹0.55/h each')
    expect(wrapper.text()).toContain('₹0.25/h per GB')

    cpu.value = 2
    await nextTick()
    await nextTick()
    expect(memory.value).toBe(16)   // 2 vCPU take at most 8 GB each
    expect(wrapper.text()).toContain('2–16 GB with 2 vCPU')
  })
})
