import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { FALLBACK_APPS as SHELL_FALLBACK_APPS } from '@worksuite/admin-shell'
import { AppLauncher, FALLBACK_APPS, LAUNCHER_FEED, isStaff, resetLauncherCache } from '../components/AppLauncher'
import type { Me } from '../api/types'

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })

describe('AppLauncher (staff SSO)', () => {
  beforeEach(() => { resetLauncherCache() })

  it('shows the feed, highlights CloudPanel, opens in the same tab, and Esc returns focus', async () => {
    const fetchMock = vi.fn(async () => json({ apps: [{ id: 'admin', name: 'Cloud Admin', url: 'https://account.worksuitecloud.com/admin/' }, { id: 'panel', name: 'CloudPanel', url: 'https://panel.livezentech.com/admin' }, { id: 'x', name: 'Bad', url: 'javascript:alert(1)' }] }))
    vi.stubGlobal('fetch', fetchMock)
    render(<AppLauncher />)
    await waitFor(() => expect(fetchMock).toHaveBeenCalledWith(LAUNCHER_FEED, expect.anything()))
    const btn = screen.getByRole('button', { name: 'Apps' })
    await userEvent.click(btn)
    // The shared layout's grid (@worksuite/admin-shell 0.1.8): one link per app, each with its embedded icon.
    await waitFor(() => expect(screen.getAllByRole('link').map((i) => i.textContent)).toEqual(['Cloud Admin', 'CloudPanel']))
    for (const l of screen.getAllByRole('link')) expect(l.querySelector('img')?.getAttribute('src')).toMatch(/^data:image\/svg\+xml/)
    expect(screen.getByText('Staff tools')).toBeTruthy()
    const panel = screen.getByRole('link', { name: /CloudPanel/ })
    expect(panel.getAttribute('aria-current')).toBe('page')
    expect(panel.getAttribute('target')).toBeNull()
    await userEvent.keyboard('{Escape}')
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(document.activeElement).toBe(btn)
  })

  it('falls back to the built-in list when the feed cannot be reached', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => { throw new Error('offline') }))
    render(<AppLauncher />)
    await userEvent.click(screen.getByRole('button', { name: 'Apps' }))
    expect((await screen.findAllByRole('link')).length).toBe(FALLBACK_APPS.length)
    // The shell's built-in list (admin-shell 0.1.11: the 12 staff tiles plus Meet, under "Customer apps"). CloudPanel
    // is in it, so selfId adds no EXTRA_APPS tile.
    expect(FALLBACK_APPS).toHaveLength(SHELL_FALLBACK_APPS.length)
    expect(FALLBACK_APPS.map((a) => a.id)).toEqual(SHELL_FALLBACK_APPS.map((a) => a.id))
    expect(FALLBACK_APPS.find((a) => a.id === 'meet')).toMatchObject({ url: 'https://meet.worksuitecloud.com/', group: 'Customer apps' })
    expect(screen.getByRole('link', { name: /Meet/ })).toBeTruthy()
    expect(screen.getByText('Products')).toBeTruthy()
    expect(screen.getByText('Customer apps')).toBeTruthy()
  })

  it('is for platform staff only', () => {
    const me = (role: string, orgs: string[] = []) => ({ role, organizations: orgs.map((r, i) => ({ id: String(i), name: null, role: r })) }) as unknown as Me
    expect(isStaff(me('super_admin'))).toBe(true)
    expect(isStaff(me('owner', ['devops']))).toBe(true)
    expect(isStaff(me('owner', ['owner']))).toBe(false)
    expect(isStaff(null)).toBe(false)
  })
})
