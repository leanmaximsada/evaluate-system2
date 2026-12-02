import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import type { VotingSettings } from '@/types'
import { VotingSettingsForm } from './voting-settings-form'

const settings = (overrides: Partial<VotingSettings> = {}): VotingSettings => ({
  enabled: true, mode: 'in_person', style: 'pick', max_picks: 1, ranking_method: 'judges', show_live_totals: false, mix_audience_percent: 0, people_choice_top: 3,
  status: 'not_started', public_status: 'not_started', opens_at: null, closes_at: null, rules_locked: false, eligible_participants: 3,
  codes: { total: 0, unused: 0, used: 0, revoked: 0 }, ballots: { valid: 0, invalid: 0, last_minute: 0 }, ...overrides,
})

const MIX = 'Audience share of the final ranking (%)'

describe('VotingSettingsForm', () => {
  it('saves the chosen mode and style, with judges only by default', async () => {
    const onSave = vi.fn().mockResolvedValue(undefined)
    render(<VotingSettingsForm settings={settings()} onSave={onSave} />)

    await userEvent.selectOptions(screen.getByLabelText('Who can vote'), 'online')
    await userEvent.selectOptions(screen.getByLabelText('Vote style'), 'stars')
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }))

    expect(onSave).toHaveBeenCalledWith({
      enabled: true, mode: 'online', style: 'stars', max_picks: 1, ranking_method: 'judges',
      show_live_totals: false, mix_audience_percent: 0, people_choice_top: 3, opens_at: null, closes_at: null,
    })
    expect(await screen.findByText('Voting rules saved.')).toBeInTheDocument()
  })

  it('hides the share unless the ranking is combined, and explains audience only', async () => {
    render(<VotingSettingsForm settings={settings()} onSave={vi.fn()} />)

    expect(screen.queryByLabelText(MIX)).not.toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText('How is the final ranking decided?'), 'audience')
    expect(screen.queryByLabelText(MIX)).not.toBeInTheDocument()
    expect(screen.getByText(/needs no judges and no evaluation form/)).toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText('How is the final ranking decided?'), 'combined')
    expect(screen.getByLabelText(MIX)).toBeInTheDocument()
  })

  it('saves a combined ranking with the chosen share and shows a worked example', async () => {
    const onSave = vi.fn().mockResolvedValue(undefined)
    render(<VotingSettingsForm settings={settings()} onSave={onSave} />)

    await userEvent.selectOptions(screen.getByLabelText('How is the final ranking decided?'), 'combined')
    expect(screen.getByText(/would get 86/)).toBeInTheDocument()

    const mix = screen.getByLabelText(MIX)
    await userEvent.clear(mix)
    await userEvent.type(mix, '25')
    expect(screen.getByText(/would get 85/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }))

    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ ranking_method: 'combined', mix_audience_percent: 25 }))
  })

  it('rejects a share outside 1 to 99', async () => {
    const onSave = vi.fn()
    render(<VotingSettingsForm settings={settings()} onSave={onSave} />)

    await userEvent.selectOptions(screen.getByLabelText('How is the final ranking decided?'), 'combined')
    const mix = screen.getByLabelText(MIX)
    await userEvent.clear(mix)
    await userEvent.type(mix, '100')
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }))

    expect(await screen.findByText('Enter a number from 1 to 99')).toBeInTheDocument()
    expect(onSave).not.toHaveBeenCalled()
  })

  it('saves the running totals choice', async () => {
    const onSave = vi.fn().mockResolvedValue(undefined)
    render(<VotingSettingsForm settings={settings()} onSave={onSave} />)

    await userEvent.click(screen.getByLabelText('Show running totals to voters while voting is open'))
    await userEvent.click(screen.getByRole('button', { name: 'Save rules' }))

    expect(onSave).toHaveBeenCalledWith(expect.objectContaining({ show_live_totals: true }))
  })

  it('locks the rules once voting has opened', () => {
    render(<VotingSettingsForm settings={settings({ rules_locked: true, ranking_method: 'combined', mix_audience_percent: 30 })} onSave={vi.fn()} />)

    expect(screen.getByLabelText('Who can vote')).toBeDisabled()
    expect(screen.getByLabelText('Vote style')).toBeDisabled()
    expect(screen.getByLabelText('How is the final ranking decided?')).toBeDisabled()
    expect(screen.getByLabelText(MIX)).toBeDisabled()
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