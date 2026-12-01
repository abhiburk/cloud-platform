import { ref, watch, type Ref } from 'vue'

/** A list page's cards / list choice, remembered in this browser per page. */
export function useViewMode(page: string): Ref<'cards' | 'list'> {
  const key = `view-mode:${page}`
  const mode = ref<'cards' | 'list'>(localStorage.getItem(key) === 'list' ? 'list' : 'cards')
  watch(mode, (m) => localStorage.setItem(key, m))
  return mode
}
