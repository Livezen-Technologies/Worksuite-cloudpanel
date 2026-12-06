import { defineConfig } from '@playwright/test'

// WorkSuite UI gate: the built app (vite preview) with every API call mocked (page.route), on phone, tablet and desktop.
export default defineConfig({
  testDir: './e2e-ui',
  timeout: 60_000,
  reporter: [['list']],
  use: { baseURL: 'http://127.0.0.1:4317', reducedMotion: 'reduce', timezoneId: 'UTC', locale: 'en-GB' },
  webServer: { command: 'npx vite preview --port 4317 --strictPort --host 127.0.0.1', url: 'http://127.0.0.1:4317', reuseExistingServer: false, timeout: 120_000 },
  projects: [
    { name: 'phone', use: { viewport: { width: 412, height: 915 }, isMobile: true, hasTouch: true } },
    { name: 'tablet', use: { viewport: { width: 834, height: 1112 } } },
    { name: 'desktop', use: { viewport: { width: 1440, height: 900 } } },
  ],
})
