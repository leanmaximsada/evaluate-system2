'use client'

import { useEffect, useState } from 'react'
import type { RankingMethod, VotingMode, VotingSettings, VotingStyle } from '@/types'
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
const initialMix = (settings: VotingSettings) => String(settings.mix_audience_percent > 0 ? settings.mix_audience_percent : 30)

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
  const [method, setMethod] = useState<RankingMethod>(settings.ranking_method)
  const [mix, setMix] = useState(initialMix(settings))
  const [top, setTop] = useState(String(settings.people_choice_top))
  const [liveTotals, setLiveTotals] = useState(settings.show_live_totals)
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
    setMethod(settings.ranking_method)
    setMix(initialMix(settings))
    setTop(String(settings.people_choice_top))
    setLiveTotals(settings.show_live_totals)
    setOpens(toLocalInput(settings.opens_at))
    setCloses(toLocalInput(settings.closes_at))
  }, [settings])

  const locked = settings.rules_locked
  const touch = () => setSaved(false)

  const share = Number(mix)
  const shareOk = Number.isInteger(share) && share >= 1 && share <= 99
  // A team with a judge score of 80 that also leads the audience vote.
  const example = shareOk ? Math.round(((80 * (100 - share)) / 100 + share) * 100) / 100 : null

  async function save() {
    const picks = Number(maxPicks)
    const topValue = Number(top)
    setSaved(false)
    setMessages([])

    if (!Number.isInteger(picks) || picks < 1 || picks > 10) return setError('voting.err_picks')
    if (method === 'combined' && !shareOk) return setError('voting.err_mix')
    if (!Number.isInteger(topValue) || topValue < 1 || topValue > 10) return setError('voting.err_top')
    if (opens && closes && new Date(closes) <= new Date(opens)) return setError('voting.err_window')
    setError(null)

    setBusy(true)
    try {
      await onSave({
        enabled, mode, style, max_picks: picks,
        ranking_method: method,
        show_live_totals: liveTotals,
        mix_audience_percent: method === 'combined' ? share : 0,
        people_choice_top: topValue,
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

      <SelectField
        label={t('voting.method')}
        hint={t(`voting.method_hint_${method}` as MessageKey)}
        value={method}
        disabled={locked}
        onChange={(e) => { touch(); setMethod(e.target.value as RankingMethod) }}
      >
        <option value="judges">{t('voting.method_judges')}</option>
        <option value="audience">{t('voting.method_audience')}</option>
        <option value="combined">{t('voting.method_combined')}</option>
      </SelectField>

      {method === 'audience' && <Alert kind="info">{t('voting.no_judges_note')}</Alert>}

      {method === 'combined' && (
        <div className="space-y-2">
          <Field label={t('voting.mix')} type="number" min={1} max={99} value={mix} disabled={locked} onChange={(e) => { touch(); setMix(e.target.value) }} />
          {example !== null && <p className="text-sm text-slate-700">{t('voting.mix_example', { score: example, judges: 100 - share, audience: share })}</p>}
          <p className="text-xs text-slate-500">{t('voting.mix_hint')}</p>
        </div>
      )}

      <Field label={t('voting.people_choice_top')} type="number" min={1} max={10} value={top} disabled={locked} onChange={(e) => { touch(); setTop(e.target.value) }} />
      <p className="-mt-3 text-xs text-slate-500">{t('voting.people_choice_top_hint')}</p>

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