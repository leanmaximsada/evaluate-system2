import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { PublicVoteInfo } from '@/types'
import { castVote, requestEmailCode } from './public-api'
import { VoteForm } from './vote-form'

vi.mock('./public-api', () => ({ castVote: vi.fn(), requestEmailCode: vi.fn() }))

const people = [
  { id: 1, number: '1', name: 'Alice', team_name: null },
  { id: 2, number: '2', name: 'Bob', team_name: null },
]
const info = (overrides: Partial<PublicVoteInfo> = {}): PublicVoteInfo => ({
  event: { name: 'Fair', code: 'FAIR' }, mode: 'in_person', style: 'pick', max_picks: 1, status: 'open', closes_at: null, participants: people, ...overrides,
})

describe('VoteForm', () => {
  beforeEach(() => {
    vi.mocked(castVote).mockReset().mockResolvedValue(undefined)
    vi.mocked(requestEmailCode).mockReset().mockResolvedValue(undefined)
  })

  it('needs a choice before a vote is sent', async () => {
    render(<VoteForm info={info()} eventCode="FAIR" />)

    await userEvent.type(screen.getByLabelText('Voting code'), 'ABCDE-FGHJK')
    await userEvent.click(screen.getByRole('button', { name: 'Submit my vote' }))

    expect(await screen.findByText('Choose at least one')).toBeInTheDocument()
    expect(castVote).not.toHaveBeenCalled()
  })

  it('sends the chosen participant and the typed code, then says thank you', async () => {
    render(<VoteForm info={info()} eventCode="FAIR" />)

    await userEvent.click(screen.getAllByRole('button', { name: 'Choose' })[1])
    await userEvent.type(screen.getByLabelText('Voting code'), 'ABCDE-FGHJK')
    await userEvent.click(screen.getByRole('button', { name: 'Submit my vote' }))

    expect(castVote).toHaveBeenCalledWith('FAIR', { items: [{ participant_id: 2 }], code: 'ABCDE-FGHJK' })
    expect(await screen.findByText('Thank you for voting!')).toBeInTheDocument()
  })

  it('ranks in the order the choices are tapped', async () => {
    render(<VoteForm info={info({ style: 'ranked' })} eventCode="FAIR" />)

    await userEvent.click(screen.getAllByRole('button', { name: 'Choose' })[1])
    await userEvent.click(screen.getAllByRole('button', { name: 'Choose' })[0])
    await userEvent.type(screen.getByLabelText('Voting code'), 'CODE')
    await userEvent.click(screen.getByRole('button', { name: 'Submit my vote' }))

    expect(castVote).toHaveBeenCalledWith('FAIR', { items: [{ participant_id: 2 }, { participant_id: 1 }], code: 'CODE' })
  })

  it('online voters get an emailed code first, and cannot submit before asking for it', async () => {
    render(<VoteForm info={info({ mode: 'online' })} eventCode="FAIR" />)

    expect(screen.getByRole('button', { name: 'Submit my vote' })).toBeDisabled()

    await userEvent.type(screen.getByLabelText('Email address'), 'voter@example.test')
    await userEvent.click(screen.getByRole('button', { name: 'Send me a code' }))

    expect(requestEmailCode).toHaveBeenCalledWith('FAIR', 'voter@example.test', '')
    expect(await screen.findByLabelText('Code from your email')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Submit my vote' })).toBeEnabled()
  })
})