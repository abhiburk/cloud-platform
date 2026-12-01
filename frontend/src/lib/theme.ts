import { useColorMode } from '@vueuse/core'

/** Light, dark or the system's choice; saved in this browser and applied before paint by index.html. */
export const colorMode = useColorMode({ storageKey: 'vueuse-color-scheme', emitAuto: true, disableTransition: false })
