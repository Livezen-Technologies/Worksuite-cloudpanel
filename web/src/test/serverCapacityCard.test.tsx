import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router'
import { ServerCapacityCard } from '../components/ServerCapacityCard'
import { ToastProvider } from '../components/Toasts'

function json(status: number, body: unknown) { return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }) }

const server = {
  id: 's1', auto_deploy: true, deploy_lock: false, scheduling_weight: 100, reserved_cpu: 0, cpu_overcommit: 1,
  reserved_ram_mb: 0, reserved_disk_gb: 0, max_containers: null, max_cpu_pct: null, max_ram_pct: null, max_disk_pct: null,
  capacity: { allocatable_ram_mb: 3814, free_ram_mb: 1796, allocatable_cpu: 2, reserved_by_apps_cpu: 0, containers: 3, max_containers: null, free_disk_gb: 28.6 },
}

describe('ServerCapacityCard', () => {
  const calls: { url: string; method: string; body?: string }[] = []
  beforeEach(() => {
    calls.length = 0
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      calls.push({ url, method: init?.method ?? 'GET', body: init?.body as string })
      return json(200, { data: {} })
    }))
  })
  const renderIt = () => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><ToastProvider><MemoryRouter><ServerCapacityCard server={server} /></MemoryRouter></ToastProvider></QueryClientProvider>)

  it('shows usage in grouped tiles and keeps Save off until something changes', async () => {
    renderIt()
    expect(screen.getByText('2,018 / 3,814 MB')).toBeInTheDocument()
    expect(screen.getByText('No limit set')).toBeInTheDocument()
    expect(screen.getByText('28.6 GB')).toBeInTheDocument()
    expect(screen.getByRole('group', { name: 'Kept for the system' })).toBeInTheDocument()
    const save = screen.getByRole('button', { name: 'Save capacity' })
    expect(save).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Reset' })).toBeNull()

    await userEvent.type(screen.getByLabelText('Stop placing above RAM %'), '80')
    expect(save).toBeEnabled()
    await userEvent.click(save)
    const patch = calls.find((c) => c.method === 'PATCH' && c.url.endsWith('/servers/s1'))!
    expect(JSON.parse(patch.body!)).toMatchObject({ max_ram_pct: 80, max_cpu_pct: null, max_containers: null, scheduling_weight: 100 })
  })

  it('Reset puts the form back', async () => {
    renderIt()
    await userEvent.type(screen.getByLabelText(/^Max containers/), '12')
    await userEvent.click(screen.getByRole('button', { name: 'Reset' }))
    expect(screen.getByLabelText(/^Max containers/)).toHaveValue(null)
    expect(screen.getByRole('button', { name: 'Save capacity' })).toBeDisabled()
  })
})
