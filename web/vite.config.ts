/// <reference types="vitest/config" />
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// Dev proxy targets (overridable for parallel e2e stacks).
declare const process: { env: Record<string, string | undefined> }
const API_PROXY = process.env.DMP_API_PROXY ?? 'http://localhost:8000'
const RELAY_PROXY = process.env.DMP_RELAY_PROXY ?? 'http://localhost:8090'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  build: { chunkSizeWarningLimit: 800 },
  server: {
    fs: { allow: ['..'] }, // the website's Changelog page reads ../CHANGELOG.md
    proxy: {
      '/api': { target: API_PROXY, changeOrigin: true },
      // Terminal relay (agent/cmd/relay); Host is kept so the relay's same-origin check passes.
      '/relay': { target: RELAY_PROXY, ws: true, changeOrigin: false },
    },
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    exclude: ['node_modules/**', 'e2e-ui/**'],
    css: false,
    // Multi-step wizard tests take 2-5 s; on a shared, loaded gate box (load 15) 5 s timed out. Real hangs still fail.
    testTimeout: 20_000,
  },
})
