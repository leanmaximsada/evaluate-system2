import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import type { VotingSettings } from '@/types'
import { VotingSettingsForm } from './voting-settings-form'

const settings = (overrides: Partial<VotingSettings> = {}): VotingSettings => ({
  enabled: true, mode: 'in_person', style: 'pick', max_picks: 1, status: 'not_started', public_status: 'not_started',
  opens_at: null, closes_at: null, rules_locked: false, eligible_participants: 3,
  codes: { total: 0, unused: 0, used: 0, revoked: 0 }, ballots: { valid: 0, invalid: 0 }, ...overrides,
})

describe('VotingSettingsForm', () => {
  it('saves the chosen mode and style', async () => {
    const onSave = vi.fn().mockResolvedValue(undefined)
    render(<VotingSettingsForm settings={settings()} onSave={onSave} />)

    await userEvent.selectOptions(screen.getByLabelText('Who can vote'), 'online')
    await userEvent.selectOptions(screen.getByLabelText('Vote style'), 'stars')
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }))

    expect(onSave).toHaveBeenCalledWith({ enabled: true, mode: 'online', style: 'stars', max_picks: 1, opens_at: null, closes_at: null })
    expect(await screen.findByText('Voting rules saved.')).toBeInTheDocument()
  })

  it('locks the rules once voting has opened', () => {
    render(<VotingSettingsForm settings={settings({ rules_locked: true })} onSave={vi.fn()} />)

    expect(screen.getByLabelText('Who can vote')).toBeDisabled()
    expect(screen.getByLabelText('Vote style')).toBeDisabled()
    expect(screen.getByLabelText('Closes at (optional)')).toBeEnabled()
  })

  it('rejects a closing time before the opening time', async () => {
    const onSave = vi.fn()
    render(<VotingSettingsForm settings={settings()} onSave={onSave} />)

    await userEvent.type(screen.getByLabelText('Opens at (optional)'), '2030-01-02T10:00')
    await userEvent.type(screen.getByLabelText('Closes at (optional)'), '2030-01-02T09:00')
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }))

    expect(await screen.findByText('The closing time must be after the opening time')).toBeInTheDocument()
    expect(onSave).not.toHaveBeenCalled()
  })
})