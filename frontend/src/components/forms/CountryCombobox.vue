<script setup lang="ts">
import { getCountryCallingCode, type CountryCode } from 'libphonenumber-js/min'
import { Check, ChevronsUpDown } from 'lucide-vue-next'
import { computed } from 'vue'

import { Button } from '@/components/ui/button'
import { Combobox, ComboboxAnchor, ComboboxEmpty, ComboboxGroup, ComboboxInput, ComboboxItem, ComboboxItemIndicator, ComboboxList, ComboboxTrigger } from '@/components/ui/combobox'
import { countries, type Country } from '@/lib/countries'
import { cn } from '@/lib/utils'

/**
 * A searchable country picker (shadcn-vue Combobox). `dial` shows the calling code (+91) for phone numbers; only
 * countries with a calling code are offered there.
 */
const props = defineProps<{ id?: string; dial?: boolean; invalid?: boolean; class?: string; codes?: string[] }>()
const code = defineModel<string>({ required: true })

const callingCode = (c: string): string | null => {
  try {
    return getCountryCallingCode(c as CountryCode)
  } catch {
    return null
  }
}
const options = computed(() => {
  // `codes` limits the list (e.g. to the countries CloudBill supports); `dial` keeps those with a calling code.
  const allowed = props.codes ? new Set(props.codes) : null
  return countries.filter((c) => (!allowed || allowed.has(c.code)) && (!props.dial || callingCode(c.code) !== null))
})
const selected = computed({
  get: () => options.value.find((c) => c.code === code.value),
  set: (c?: Country) => {
    if (c) code.value = c.code
  },
})
const label = (c: Country) => (props.dial ? `${c.flag} +${callingCode(c.code)}` : `${c.flag} ${c.name}`)
</script>

<template>
  <Combobox v-model="selected" by="code">
    <ComboboxAnchor as-child>
      <ComboboxTrigger as-child>
        <Button
          :id="id"
          type="button"
          variant="outline"
          role="combobox"
          :aria-invalid="invalid || undefined"
          :class="cn('h-10 w-full justify-between px-3 font-normal', props.class)"
        >
          <span class="truncate">{{ selected ? label(selected) : 'Choose…' }}</span>
          <ChevronsUpDown class="size-4 shrink-0 opacity-50" aria-hidden="true" />
        </Button>
      </ComboboxTrigger>
    </ComboboxAnchor>
    <ComboboxList :class="dial ? 'w-72 p-0' : 'w-(--reka-combobox-trigger-width) min-w-72 p-0'" align="start">
      <ComboboxInput :placeholder="dial ? 'Search country or code…' : 'Search country…'" />
      <ComboboxEmpty class="py-6 text-center text-sm text-muted-foreground">No country found.</ComboboxEmpty>
      <ComboboxGroup class="max-h-72 overflow-y-auto">
        <ComboboxItem
          v-for="c in options"
          :key="c.code"
          :value="c"
          :text-value="dial ? `${c.name} +${callingCode(c.code)}` : c.name"
          class="gap-2"
        >
          <span aria-hidden="true">{{ c.flag }}</span>
          <span class="flex-1 truncate">{{ c.name }}</span>
          <span v-if="dial" class="font-mono text-xs text-muted-foreground">+{{ callingCode(c.code) }}</span>
          <ComboboxItemIndicator><Check class="size-4" /></ComboboxItemIndicator>
        </ComboboxItem>
      </ComboboxGroup>
    </ComboboxList>
  </Combobox>
</template>
