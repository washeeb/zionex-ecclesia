// jsdom has no ResizeObserver or matchMedia; Fluent UI and the theme switch use them.
class NoResize {
  observe() {}
  unobserve() {}
  disconnect() {}
}
globalThis.ResizeObserver ??= NoResize as unknown as typeof ResizeObserver
window.matchMedia ??= ((query: string) => ({
  matches: false, media: query, onchange: null, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {}, dispatchEvent: () => false,
})) as unknown as typeof window.matchMedia

// Pages load lazily; with every test file running at once the first screen can take more than the default second.
import { configure } from '@testing-library/react'
configure({ asyncUtilTimeout: 5000 })
