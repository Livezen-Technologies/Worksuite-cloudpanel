import { describe, expect, it } from 'vitest'
import type { RegistryClient } from '@worksuite/react'
import { CUSTOMER_FALLBACK_APPS, withCustomerFallback } from '../lib/customerApps'

const ALL = ['smtp', 'mail', 'domain', 'iot-portal', 'aistudio-portal']
const reg = (list: RegistryClient['list']): RegistryClient => ({ list, cached: () => null, setVisibility: async () => {}, recordLaunch: () => {} })
const ids = async (r: RegistryClient) => (await r.list()).apps.map((a) => a.id)

describe('customer launcher fallback (catalog customer apps, never the staff feed)', () => {
  it('lists the customer apps when the feed is empty (no_token / refused)', async () => {
    expect(await ids(withCustomerFallback(reg(async () => ({ apps: [] }))))).toEqual(ALL)
  })
  it('lists them when the feed fails (401, 502, network)', async () => {
    expect(await ids(withCustomerFallback(reg(async () => { throw new Error('HTTP 502') })))).toEqual(ALL)
  })
  it('uses the per-person feed when it has apps', async () => {
    expect(await ids(withCustomerFallback(reg(async () => ({ apps: [CUSTOMER_FALLBACK_APPS[0]!] }))))).toEqual(['smtp'])
  })
  it('has no staff tiles and fills icons from the catalog', async () => {
    const apps = (await withCustomerFallback(reg(async () => ({ apps: [] }))).list()).apps
    expect(apps.some((a) => /manager|admin|staff/.test(a.id))).toBe(false)
    expect(apps.every((a) => !!a.icon)).toBe(true)
  })
})
