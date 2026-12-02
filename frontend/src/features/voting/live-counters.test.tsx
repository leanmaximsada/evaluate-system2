import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import type { VotingSettings } from '@/types'
import { LiveCounters } from './live-counters'

const settings = (overrides: Partial<VotingSettings> = {}): VotingSettings => ({
  enabled: true, mode: 'in_person', style: 'pick', max_picks: 1, ranking_method: 'audience', show_live_totals: false, mix_audience_percent: 0, people_choice_top: 3,
  status: 'open', public_status: 'open', opens_at: null, closes_at: null, rules_locked: true, eligible_participants: 4,
  codes: { total: 40, unused: 28, used: 12, revoked: 0 }, ballots: { valid: 12, invalid: 2, last_minute: 5 }, ...overrides,
})

describe('LiveCounters', () => {
  it('shows the turnout, the connection and how many codes are used', () => {
    render(<LiveCounters settings={settings()} connection="connected" />)

    expect(screen.getByText('Valid votes')).toBeInTheDocument()
    expect(screen.getByText('12', { selector: 'p.font-semibold' })).toBeInTheDocument()
    expect(screen.getByText('5')).toBeInTheDocument()
    expect(screen.getByText('2')).toBeInTheDocument()
    expect(screen.getByText('12 of 40 codes used')).toBeInTheDocument()
    expect(screen.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '30')
    expect(screen.getByText('Live')).toBeInTheDocument()
  })

  it('has no code progress for online voting and follows new numbers', () => {
    const { rerender } = render(<LiveCounters settings={settings({ mode: 'online' })} connection="offline" />)
    expect(screen.queryByRole('progressbar')).not.toBeInTheDocument()

    rerender(<LiveCounters settings={settings({ mode: 'online', ballots: { valid: 13, invalid: 2, last_minute: 6 } })} connection="offline" />)
    expect(screen.getByText('13')).toBeInTheDocument()
  })
})