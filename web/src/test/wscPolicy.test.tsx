import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '../lib/auth'
import { Login, leadsWithWsc } from '../pages/auth/Auth'

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
const wsc = [{ key: 'wsc', label: 'WorkSuite Cloud' }]

describe('SSO Phase B: WSC_SSO_POLICY on the sign-in page', () => {
  it('leads with WorkSuite Cloud only under preferred / required, with the button, and not with ?local=1', () => {
    const p = (q = '') => new URLSearchParams(q)
    expect(leadsWithWsc({ sso: wsc, wsc_policy: 'oneauth_optional' }, p())).toBe(false)
    expect(leadsWithWsc({ sso: wsc }, p())).toBe(false)
    expect(leadsWithWsc({ sso: wsc, wsc_policy: 'oneauth_preferred' }, p())).toBe(true)
    expect(leadsWithWsc({ sso: wsc, wsc_policy: 'oneauth_required' }, p())).toBe(true)
    expect(leadsWithWsc({ sso: wsc, wsc_policy: 'oneauth_preferred' }, p('local=1'))).toBe(false)
    expect(leadsWithWsc({ sso: [], wsc_policy: 'oneauth_preferred' }, p())).toBe(false)
  })

  describe('page', () => {
    beforeEach(() => {
      sessionStorage.clear(); localStorage.clear()
      localStorage.setItem('wsc_signed_out', '1') // no silent attempt in these tests
      vi.stubGlobal('fetch', vi.fn(async (url: string) => {
        if (String(url).includes('/auth/config')) return json({ data: { captcha: null, sso: wsc, wsc_policy: 'oneauth_preferred' } })
        return json({}, 404)
      }))
    })
    const at = (path: string) => render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><AuthProvider>
        <MemoryRouter initialEntries={[path]}><Routes><Route path="/login" element={<Login />} /></Routes></MemoryRouter>
      </AuthProvider></QueryClientProvider>)

    it('preferred: the password form sits behind "Use a password instead"', async () => {
      at('/login')
      await screen.findByText('Continue with WorkSuite ID')
      expect(screen.queryByLabelText('Password')).toBeNull()
      fireEvent.click(screen.getByText('Use a password instead'))
      expect(screen.getByLabelText('Password')).toBeTruthy()
    })

    it('preferred with ?local=1 shows the password form straight away', async () => {
      at('/login?local=1')
      await screen.findByText('Continue with WorkSuite ID')
      expect(screen.getByLabelText('Password')).toBeTruthy()
      expect(screen.queryByText('Use a password instead')).toBeNull()
    })
  })

  describe('required (F3)', () => {
    beforeEach(() => {
      sessionStorage.clear(); localStorage.clear()
      localStorage.setItem('wsc_signed_out', '1')
      vi.stubGlobal('fetch', vi.fn(async (url: string) => {
        if (String(url).includes('/auth/config')) return json({ data: { captcha: null, sso: wsc, wsc_policy: 'oneauth_required' } })
        return json({}, 404)
      }))
    })
    const at = (path: string) => render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><AuthProvider>
        <MemoryRouter initialEntries={[path]}><Routes><Route path="/login" element={<Login />} /></Routes></MemoryRouter>
      </AuthProvider></QueryClientProvider>)

    it('hides Create an account and Forgot password, and keeps the break-glass password form behind "Administrator sign-in"', async () => {
      at('/login')
      await screen.findByText('Continue with WorkSuite ID')
      expect(screen.queryByText('Create an account')).toBeNull()
      fireEvent.click(screen.getByText('Administrator sign-in'))
      expect(screen.getByLabelText('Password')).toBeTruthy()
      expect(screen.queryByText('Forgot password?')).toBeNull()
      expect(screen.queryByText('Create an account')).toBeNull()
    })
  })

  describe('optional', () => {
    beforeEach(() => {
      sessionStorage.clear(); localStorage.clear()
      localStorage.setItem('wsc_signed_out', '1')
      vi.stubGlobal('fetch', vi.fn(async (url: string) => {
        if (String(url).includes('/auth/config')) return json({ data: { captcha: null, sso: wsc, wsc_policy: 'oneauth_optional' } })
        return json({}, 404)
      }))
    })

    it('draws the kit frame: the password form, the WorkSuite ID button, Register, Forgot and the legal footer', async () => {
      render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><AuthProvider>
          <MemoryRouter initialEntries={['/login']}><Routes><Route path="/login" element={<Login />} /></Routes></MemoryRouter>
        </AuthProvider></QueryClientProvider>)
      await screen.findByText('Continue with WorkSuite ID')
      expect(document.querySelector('.ws-auth')).not.toBeNull()
      expect(screen.getByLabelText('Password').getAttribute('autocomplete')).toBe('current-password')
      expect(screen.getByLabelText('Email').getAttribute('autocomplete')).toBe('email')
      expect(screen.getByText('Forgot password?')).toBeTruthy()
      expect(screen.getByText('Create an account')).toBeTruthy()
      const legal = screen.getByRole('navigation', { name: 'Legal' })
      for (const l of ['Privacy', 'Terms', 'Security', 'Help']) expect(legal.textContent).toContain(l)
    })
  })
})
