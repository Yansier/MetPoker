import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { setTimeout as delay } from 'node:timers/promises'

export const statePath = () => '.cache/e2e-' + (process.env.METPOKER_FRONTEND_PORT ?? '15173') + '.json'

export default async function teardown() {
  const file = statePath()
  if (!existsSync(file)) return
  const { stop, instance } = JSON.parse(readFileSync(file, 'utf8'))
  writeFileSync(stop, instance)
  for (let i = 0; existsSync(file) && i < 100; ++i) await delay(250)
  if (existsSync(file)) throw new Error('The isolated test stack did not acknowledge shutdown.')
}
