<script setup lang="ts">
import { RouterLink } from 'vue-router'

import NoticeBox from '@/components/layout/NoticeBox.vue'
import type { OnboardingState } from '@/lib/onboarding'

// Why nothing can be created yet, as a warning. Once setup was finished, an empty wallet is "add funds", never setup again.
defineProps<{ state: OnboardingState; what: string }>()
</script>

<template>
  <NoticeBox>
    <template v-if="state.onboarded && state.readiness_reason === 'awaiting_top_up'">
      Your wallet is below the minimum balance. Add funds before creating {{ what }}.
      <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">Add funds</RouterLink>
    </template>
    <template v-else-if="state.onboarded">Your billing account is on hold, so nothing new can be created right now.</template>
    <template v-else>
      Finish setting up billing before creating {{ what }}.
      <RouterLink :to="{ name: 'onboarding' }" class="font-semibold underline">Continue setup</RouterLink>
    </template>
  </NoticeBox>
</template>
