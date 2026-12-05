<script setup lang="ts">
import { computed, watch } from 'vue'
import { Input } from '@/components/ui/input'
import { formatMoney } from '@/lib/onboarding'
import { unitShort, type BillingCycle, type CustomPlan, type Price } from '@/lib/compute'

/**
 * A custom plan's vCPU and memory (docs/CUSTOM_COMPUTE.md): two pickers within its limits, kept valid (memory follows the
 * per-vCPU range), and its unit prices. The total is CloudBill's (the order's estimate), never added up here.
 */
const props = defineProps<{ plan: CustomPlan; vcpuPrice: Price | null; cycle: BillingCycle }>()
const cpu = defineModel<number>('cpu', { required: true })
const memoryGb = defineModel<number>('memoryGb', { required: true })

const memoryMin = computed(() => Math.max(props.plan.min_memory_gb, cpu.value * props.plan.min_memory_per_cpu_gb))
const memoryMax = computed(() => Math.min(props.plan.max_memory_gb, cpu.value * props.plan.max_memory_per_cpu_gb))
const clamp = (n: number, min: number, max: number) => Math.min(max, Math.max(min, Math.round(Number.isFinite(n) ? n : min)))
// Within the plan's limits whenever the plan or the vCPU changes.
watch([() => props.plan, cpu], () => {
  cpu.value = clamp(cpu.value, props.plan.min_cpu, props.plan.max_cpu)
  memoryGb.value = clamp(memoryGb.value, memoryMin.value, memoryMax.value)
}, { immediate: true })

const memoryPrice = computed(() => props.plan.memory_prices[props.cycle] ?? null)
const per = (p: Price) => `${formatMoney(p.amount.amount, p.amount.currency)}/${unitShort(p.unit)}`
</script>

<template>
  <div class="flex flex-col gap-4 rounded-2xl bg-muted p-4">
    <div class="grid gap-4 sm:grid-cols-2">
      <label class="flex flex-col gap-2 text-sm">
        <span class="flex items-baseline justify-between gap-2"><span class="font-medium">vCPU</span><span v-if="vcpuPrice" class="font-mono text-[12px] text-muted-foreground">{{ per(vcpuPrice) }} each</span></span>
        <span class="flex items-center gap-3">
          <input v-model.number="cpu" type="range" :min="plan.min_cpu" :max="plan.max_cpu" step="1" class="flex-1 accent-primary" aria-label="vCPU" />
          <Input v-model.number="cpu" type="number" :min="plan.min_cpu" :max="plan.max_cpu" class="h-9 w-20 font-mono" aria-label="vCPU count" @change="cpu = clamp(cpu, plan.min_cpu, plan.max_cpu)" />
        </span>
      </label>
      <label class="flex flex-col gap-2 text-sm">
        <span class="flex items-baseline justify-between gap-2"><span class="font-medium">Memory (GB)</span><span v-if="memoryPrice" class="font-mono text-[12px] text-muted-foreground">{{ per(memoryPrice) }} per GB</span></span>
        <span class="flex items-center gap-3">
          <input v-model.number="memoryGb" type="range" :min="memoryMin" :max="memoryMax" step="1" class="flex-1 accent-primary" aria-label="Memory in GB" />
          <Input v-model.number="memoryGb" type="number" :min="memoryMin" :max="memoryMax" class="h-9 w-20 font-mono" aria-label="Memory GB" @change="memoryGb = clamp(memoryGb, memoryMin, memoryMax)" />
        </span>
      </label>
    </div>
    <p class="text-[13px] text-muted-foreground">
      {{ plan.min_cpu }}–{{ plan.max_cpu }} vCPU; {{ plan.min_memory_per_cpu_gb }}–{{ plan.max_memory_per_cpu_gb }} GB of memory per vCPU ({{ memoryMin }}–{{ memoryMax }} GB with {{ cpu }} vCPU).
    </p>
  </div>
</template>
