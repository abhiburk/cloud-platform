<script setup lang="ts">
import { RouterLink } from 'vue-router'

import { Alert, AlertDescription } from '@/components/ui/alert'
import type { OnboardingState } from '@/lib/onboarding'

// Why nothing can be created yet. Once setup was finished, an empty wallet is "add funds", never setup again.
defineProps<{ state: OnboardingState; what: string }>()
</script>

<template>
  <Alert>
    <AlertDescription>
      <template v-if="state.onboarded && state.readiness_reason === 'awaiting_top_up'">
        Your wallet is below the minimum balance. Add funds before creating {{ what }}.
        <RouterLink :to="{ name: 'add-funds' }" class="font-semibold text-primary hover:underline">Add funds</RouterLink>
      </template>
      <template v-else-if="state.onboarded">Your billing account is on hold, so nothing new can be created right now.</template>
      <template v-else>
        Finish setting up billing before creating {{ what }}.
        <RouterLink :to="{ name: 'onboarding' }" class="font-semibold text-primary hover:underline">Continue setup</RouterLink>
      </template>
    </AlertDescription>
  </Alert>
</template>
