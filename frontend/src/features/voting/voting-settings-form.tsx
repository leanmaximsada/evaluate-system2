'use client'

import { useEffect, useState } from 'react'
import type { VotingMode, VotingSettings, VotingStyle } from '@/types'
import { useI18n } from '@/i18n/provider'
import type { MessageKey } from '@/i18n/messages/en'
import { getErrorMessages } from '@/lib/api'
import { Field } from '@/components/ui/field'
import { SelectField } from '@/components/ui/select-field'
import { CheckboxField } from '@/components/ui/checkbox-field'
import { Button } from '@/components/ui/button'
import { Alert } from '@/components/ui/alert'
import type { VotingInput } from './api'

const pad = (n: number) => String(n).padStart(2, '0')

export const toLocalInput = (iso: string | null): string => {
  if (!iso) return ''
  const d = new Date(iso)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`
}
const toIso = (value: string): string | null => (value ? new Date(value).toISOString() : null)

interface Props {
  settings: VotingSettings
  onSave: (input: VotingInput) => Promise<unknown>
}

export function VotingSettingsForm({ settings, onSave }: Props) {
  const { t } = useI18n()
  const [enabled, setEnabled] = useState(settings.enabled)
  const [mode, setMode] = useState<VotingMode>(settings.mode)
  const [style, setStyle] = useState<VotingStyle>(settings.style)
  const [maxPicks, setMaxPicks] = useState(String(settings.max_picks))
  const [liveTotals, setLiveTotals] = useState(settings.show_live_totals)
  const [mix, setMix] = useState(String(settings.mix_audience_percent))
  const [top, setTop] = useState(String(settings.people_choice_top))
  const [opens, setOpens] = useState(toLocalInput(settings.opens_at))
  const [closes, setCloses] = useState(toLocalInput(settings.closes_at))
  const [error, setError] = useState<string | null>(null)
  const [messages, setMessages] = useState<string[]>([])
  const [saved, setSaved] = useState(false)
  const [busy, setBusy] = useState(false)

  useEffect(() => {
    setEnabled(settings.enabled)
    setMode(settings.mode)
    setStyle(settings.style)
    setMaxPicks(String(settings.max_picks))
    setLiveTotals(settings.show_live_totals)
    setMix(String(settings.mix_audience_percent))
    setTop(String(settings.people_choice_top))
    setOpens(toLocalInput(settings.opens_at))
    setCloses(toLocalInput(settings.closes_at))
  }, [settings])

  const locked = settings.rules_locked
  const touch = () => setSaved(false)

  async function save() {
    const picks = Number(maxPicks)
    const mixValue = Number(mix)
    const topValue = Number(top)
    setSaved(false)
    setMessages([])

    if (!Number.isInteger(picks) || picks < 1 || picks > 10) return setError('voting.err_picks')
    if (!Number.isInteger(mixValue) || mixValue < 0 || mixValue > 90) return setError('voting.err_mix')
    if (!Number.isInteger(topValue) || topValue < 1 || topValue > 10) return setError('voting.err_top')
    if (opens && closes && new Date(closes) <= new Date(opens)) return setError('voting.err_window')
    setError(null)

    setBusy(true)
    try {
      await onSave({
        enabled, mode, style, max_picks: picks,
        show_live_totals: liveTotals, mix_audience_percent: mixValue, people_choice_top: topValue,
        opens_at: toIso(opens), closes_at: toIso(closes),
      })
      setSaved(true)
    } catch (e) {
      setMessages(getErrorMessages(e))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="space-y-5">
      {locked && <Alert kind="info">{t('voting.locked_note')}</Alert>}
      {saved && <Alert kind="success">{t('voting.saved')}</Alert>}
      {error && <Alert kind="error">{t(error as MessageKey)}</Alert>}
      {messages.map((m) => <Alert key={m} kind="error">{m}</Alert>)}

      <CheckboxField label={t('voting.enabled')} hint={t('voting.enabled_hint')} checked={enabled} disabled={locked} onChange={(e) => { touch(); setEnabled(e.target.checked) }} />

      <SelectField
        label={t('voting.mode')}
        hint={t(mode === 'in_person' ? 'voting.mode_hint_in_person' : 'voting.mode_hint_online')}
        value={mode}
        disabled={locked}
        onChange={(e) => { touch(); setMode(e.target.value as VotingMode) }}
      >
        <option value="in_person">{t('voting.mode_in_person')}</option>
        <option value="online">{t('voting.mode_online')}</option>
      </SelectField>

      <SelectField label={t('voting.style')} value={style} disabled={locked} onChange={(e) => { touch(); setStyle(e.target.value as VotingStyle) }}>
        <option value="pick">{t('voting.style_pick')}</option>
        <option value="ranked">{t('voting.style_ranked')}</option>
        <option value="stars">{t('voting.style_stars')}</option>
      </SelectField>

      {style === 'pick' && (
        <Field label={t('voting.max_picks')} type="number" min={1} max={10} value={maxPicks} disabled={locked} onChange={(e) => { touch(); setMaxPicks(e.target.value) }} />
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        <Field label={t('voting.people_choice_top')} type="number" min={1} max={10} value={top} disabled={locked} onChange={(e) => { touch(); setTop(e.target.value) }} />
        <Field label={t('voting.mix')} type="number" min={0} max={90} value={mix} disabled={locked} onChange={(e) => { touch(); setMix(e.target.value) }} />
      </div>
      <p className="text-xs text-slate-500">{t('voting.people_choice_top_hint')} {t('voting.mix_hint')}</p>

      <CheckboxField label={t('voting.live_totals')} hint={t('voting.live_totals_hint')} checked={liveTotals} disabled={locked} onChange={(e) => { touch(); setLiveTotals(e.target.checked) }} />

      <div className="grid gap-4 sm:grid-cols-2">
        <Field label={t('voting.opens_at')} type="datetime-local" value={opens} onChange={(e) => { touch(); setOpens(e.target.value) }} />
        <Field label={t('voting.closes_at')} type="datetime-local" value={closes} onChange={(e) => { touch(); setCloses(e.target.value) }} />
      </div>
      <p className="text-xs text-slate-500">{t('voting.window_hint')}</p>

      <Button onClick={() => void save()} loading={busy}>{t('voting.save')}</Button>
    </div>
  )
}