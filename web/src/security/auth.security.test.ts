import { afterEach, describe, expect, it } from 'vitest'
import { safeNext } from '../lib/wscAuto'
import { tokenStore } from '../api/client'

// Security gate (release.config.json `security`): browser-side sign-in rules.
describe('security: sign-in return path (open redirect)', () => {
  it.each(['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '', '/login?x=1', '/auth/callback', 'x'.repeat(10)])(
    'refuses %s', (v) => { expect(safeNext(v)).toBeNull() },
  )
  it('keeps same-origin paths', () => { expect(safeNext('/admin/servers?x=1')).toBe('/admin/servers?x=1') })
  it('refuses non-strings and overlong values', () => {
    expect(safeNext(null)).toBeNull()
    expect(safeNext({ toString: () => '/x' })).toBeNull()
    expect(safeNext('/' + 'a'.repeat(2001))).toBeNull()
  })
})

describe('security: API token storage', () => {
  afterEach(() => { tokenStore.clear(); localStorage.clear(); sessionStorage.clear() })
  it('clear() removes the token everywhere (sign-out)', () => {
    tokenStore.set('1|secret-token')
    tokenStore.clear()
    expect(tokenStore.get()).toBeNull()
    expect(JSON.stringify({ ...localStorage, ...sessionStorage })).not.toContain('secret-token')
  })
  // SECURITY: the Sanctum bearer token is kept in localStorage (api/client.ts tokenStore, key dmp.token), readable by
  // any script on the origin and kept after the tab closes. Owned by the SSO work (BFF / HttpOnly cookie); drop
  // `it.fails` when it lands.
  it.fails('the API token is not kept in Web Storage (SECURITY: token in localStorage)', () => {
    tokenStore.set('1|secret-token')
    expect(JSON.stringify({ ...localStorage, ...sessionStorage })).not.toContain('secret-token')
  })
})
