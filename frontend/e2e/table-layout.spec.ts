import { expect, test } from '@playwright/test'
import { writeFile } from 'node:fs/promises'
import type { LayoutAction, showAction } from './fixtures/table-layout'

test('3A.2.1 Chromium 中各座位的长行动金额不遮挡牌桌', async ({ page }, info) => {
  await page.route('**/table-layout-fixture', route => route.fulfill({
    contentType: 'text/html',
    body: '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><div id="app"></div><script type="module" src="/e2e/fixtures/table-layout.ts"></script></html>',
  }))
  await page.goto('/table-layout-fixture')
  await page.waitForFunction(() => 'showAction' in window)
  const results = []
  for (const width of [1440, 1332, 1331, 1280, 1152, 1151, 1024, 961, 960, 760, 390, 320]) {
    await page.setViewportSize({ width, height: width < 760 ? 800 : 900 })
    const checks = await page.evaluate(async ({ width, capacities }) => {
      const results = []
      const show = (window as unknown as { showAction: typeof showAction }).showAction
      for (const capacity of capacities) {
        for (let seat = 1; seat <= capacity; seat++) {
          for (const action of ['raise', 'all_in'] as LayoutAction[]) {
            await show(capacity, seat, action)
            const table = document.querySelector('.poker-table')!.getBoundingClientRect()
            const shell = document.querySelector('.table-shell')!.getBoundingClientRect()
            const badges = Array.from(document.querySelectorAll<HTMLElement>('.table-action-pop')).filter(item => item.getClientRects().length)
            const badge = badges[0]
            const box = badge.getBoundingClientRect()
            const amount = badge.querySelector('.table-action-amount') ?? badge
            const obstacles = [...document.querySelectorAll('.poker-card, .seat-card, .seat-markers > span, .table-pot')]
              .flatMap(item => {
                const rect = item.getBoundingClientRect()
                const overlaps = Math.min(box.right, rect.right) - Math.max(box.left, rect.left) > 1
                  && Math.min(box.bottom, rect.bottom) - Math.max(box.top, rect.top) > 1
                return overlaps ? [{ element: item.className, seat: item.closest('.seat-position')?.getAttribute('data-seat-number'),
                  top: Math.round(rect.top - table.top), bottom: Math.round(rect.bottom - table.top) }] : []
              })
            results.push({ width, table: table.width, capacity, seat, action, badges: badges.length,
              central: badge.classList.contains('table-action-center'), text: amount.textContent,
              truncated: amount.scrollWidth > amount.clientWidth + 1, obstacles,
              top: Math.round(box.top - table.top), bottom: Math.round(box.bottom - table.top),
              outside: box.left < shell.left || box.right > shell.right || box.top < shell.top || box.bottom > shell.bottom })
          }
        }
      }
      return results
    }, { width, capacities: [4, 5, 6, 9] })
    results.push(...checks)
  }
  const failures = results.filter(row => row.badges !== 1 || row.truncated || row.outside || row.obstacles.length
    || ((row.table <= 760 || row.capacity === 9) && !row.central)
    || (row.width === 1440 && row.capacity < 7 && row.central)
    || !row.text?.includes(row.action === 'raise' ? '87,654,321,000' : '98,765,432,100'))
  const geometry = info.outputPath('geometry.json')
  await writeFile(geometry, JSON.stringify(results, null, 2))
  await info.attach('geometry', { path: geometry, contentType: 'application/json' })
  for (const example of [results.find(row => row.width === 1440 && row.capacity === 4 && row.seat === 1 && row.action === 'all_in')!,
    results.find(row => row.width === 1024 && row.capacity === 4 && row.seat === 2 && row.action === 'all_in')!,
    results.find(row => row.width === 320 && row.capacity === 9 && row.seat === 2 && row.action === 'all_in')!]) {
    await page.setViewportSize({ width: example.width, height: example.width < 760 ? 800 : 900 })
    await page.evaluate(async ({ capacity, seat, action }) => {
      await (window as unknown as { showAction: typeof showAction }).showAction(capacity, seat, action)
    }, example)
    const screenshot = info.outputPath('table-' + example.width + '.png')
    await page.locator('.table-shell').screenshot({ path: screenshot })
    await info.attach('Chromium ' + example.width, { path: screenshot, contentType: 'image/png' })
  }
  expect([...new Set(results.map(row => row.table))]).toEqual(expect.arrayContaining([650, 651, 760, 761, 940, 941]))
  expect(failures, JSON.stringify(failures.slice(0, 12))).toHaveLength(0)
})
