import { defineConfig } from '@playwright/test'

const origin = 'http://127.0.0.1:' + (process.env.METPOKER_FRONTEND_PORT ?? '15173')
export default defineConfig({
  testDir: './e2e',
  testMatch: '**/*.spec.ts',
  globalTeardown: './e2e/teardown.ts',
  timeout: 90_000,
  outputDir: 'test-results/' + (process.env.METPOKER_FRONTEND_PORT ?? '15173'),
  workers: 1,
  use: { baseURL: origin, browserName: 'chromium', viewport: { width: 1440, height: 900 } },
  webServer: {
    command: 'node ../scripts/local-stack.mjs test',
    wait: { stdout: /MetPoker ready at/ },
    timeout: 55_000,
    reuseExistingServer: false,
  },
})
