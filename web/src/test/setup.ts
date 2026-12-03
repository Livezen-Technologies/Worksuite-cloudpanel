import '@testing-library/jest-dom/vitest'
import { cleanup } from '@testing-library/react'
import { afterEach, vi } from 'vitest'
afterEach(() => { cleanup(); localStorage.clear() })

// jsdom has no ResizeObserver; Headless UI's anchored menus use it to position themselves.
if (!('ResizeObserver' in globalThis)) {
  globalThis.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} } as unknown as typeof ResizeObserver
}

// Pages read the shared WorkSuite theme (useTheme), which the app's WorkSuiteApp root provides; tests that render a
// page on its own get the same ThemeProvider around it.
vi.mock('@testing-library/react', async (importOriginal) => {
  const rtl = await importOriginal<typeof import('@testing-library/react')>()
  const { ThemeProvider } = await import('@worksuite/react')
  const { createElement } = await import('react')
  const Wrapper = ({ children }: { children: React.ReactNode }) => createElement(ThemeProvider, null, children)
  return { ...rtl, render: ((ui: React.ReactElement, options?: Parameters<typeof rtl.render>[1]) => rtl.render(ui, { wrapper: Wrapper, ...options })) as typeof rtl.render }
})
