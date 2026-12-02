import { afterEach, describe, expect, it, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { useState } from 'react'
import { Tabs } from '../components/Tabs'

const NAMES = ['Overview', 'Containers', 'Applications', 'Networks', 'Volumes', 'Storage', 'Monitoring', 'Logs', 'Security', 'SSH', 'Firewall', 'Backups']

function Harness({ start = 'Overview' }: { start?: string }) {
  const [v, setV] = useState(start)
  return <Tabs tabs={NAMES.map((n) => ({ id: n, label: n }))} value={v} onChange={setV} label="Server sections" />
}

// Each tab measures 80px and gaps are 24px. In a 500px row, a 4th tab would need 80*4+24*3+24+88 = 504px, so 3 fit.
function narrow(width: number) {
  vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(width)
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(80)
}

afterEach(() => vi.restoreAllMocks())

describe('Tabs overflow', () => {
  it('shows every tab and no More button when they fit', () => {
    narrow(5000)
    render(<Harness />)
    expect(screen.getAllByRole('tab')).toHaveLength(NAMES.length)
    expect(screen.queryByRole('button', { name: /more/i })).toBeNull()
  })

  it('moves the tabs that do not fit into a More menu at the end', () => {
    narrow(500)
    render(<Harness />)
    expect(screen.getAllByRole('tab').map((t) => t.textContent)).toEqual(['Overview', 'Containers', 'Applications'])
    fireEvent.click(screen.getByRole('button', { name: /more/i }))
    expect(screen.getAllByRole('menuitem').map((t) => t.textContent)).toEqual(NAMES.slice(3))
    fireEvent.click(screen.getByRole('menuitem', { name: 'SSH' }))
    // The chosen tab is now visible and selected, in the last slot; the menu closed.
    const tabs = screen.getAllByRole('tab')
    expect(tabs.map((t) => t.textContent)).toEqual(['Overview', 'Containers', 'SSH'])
    expect(tabs[2].getAttribute('aria-selected')).toBe('true')
    expect(screen.queryByRole('menu')).toBeNull()
  })

  it('keeps a selected tab visible even when it would overflow', () => {
    narrow(500)
    render(<Harness start="Backups" />)
    expect(screen.getByRole('tab', { name: 'Backups' }).getAttribute('aria-selected')).toBe('true')
  })
})
