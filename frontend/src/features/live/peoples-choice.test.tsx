import { render, screen } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import type { PublicAudience } from './live-results'
import { PeoplesChoice } from './peoples-choice'

const audience = (overrides: Partial<PublicAudience> = {}): PublicAudience => ({
  style: 'pick', top: 3,
  rows: [
    { number: '3', name: 'Cara', team_name: null, rank: 1, tied: false, score: '9' },
    { number: '2', name: 'Bob', team_name: 'Team B', rank: 2, tied: true, score: '4' },
  ],
  ...overrides,
})

describe('PeoplesChoice', () => {
  it('lists the places with ordinals and the unit that fits the vote style', () => {
    render(<PeoplesChoice audience={audience()} showTie />)

    expect(screen.getByText("People's Choice")).toBeInTheDocument()
    expect(screen.getByText('Cara')).toBeInTheDocument()
    expect(screen.getByText('1st')).toBeInTheDocument()
    expect(screen.getByText('9 votes')).toBeInTheDocument()
    expect(screen.getByText('Tied')).toBeInTheDocument()
  })

  it('uses points for ranked voting, stars for ratings, and hides scores for rank-only', () => {
    const { rerender } = render(<PeoplesChoice audience={audience({ style: 'ranked' })} showTie={false} />)
    expect(screen.getByText('9 points')).toBeInTheDocument()
    expect(screen.queryByText('Tied')).not.toBeInTheDocument()

    rerender(<PeoplesChoice audience={audience({ style: 'stars' })} showTie={false} />)
    expect(screen.getByText('9 ★')).toBeInTheDocument()

    rerender(<PeoplesChoice audience={audience({ rows: [{ number: '3', name: 'Cara', team_name: null, rank: 1, tied: false }] })} showTie={false} />)
    expect(screen.queryByText(/votes/)).not.toBeInTheDocument()
  })
})