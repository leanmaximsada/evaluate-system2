'use client'

import { useEffect, useState } from 'react'
import { Star } from '@phosphor-icons/react'
import type { PublicVoteInfo } from '@/types'
import { useI18n } from '@/i18n/provider'
import { getErrorMessages } from '@/lib/api'
import { Field } from '@/components/ui/field'
import { Button } from '@/components/ui/button'
import { Alert } from '@/components/ui/alert'
import { castVote, requestEmailCode, type BallotItemInput } from './public-api'
import { TURNSTILE_SITE_KEY, Turnstile } from './turnstile'

function buildItems(style: PublicVoteInfo['style'], picks: number[], stars: Record<number, number>): BallotItemInput[] {
  if (style === 'stars') {
    return Object.entries(stars).filter(([, value]) => value > 0).map(([id, value]) => ({ participant_id: Number(id), value }))
  }
  // Pick: any order. Ranked: the order tapped is the ranking.
  return picks.map((id) => ({ participant_id: id }))
}

export function VoteForm({ info, eventCode }: { info: PublicVoteInfo; eventCode: string }) {
  const { t } = useI18n()
  const [picks, setPicks] = useState<number[]>([])
  const [stars, setStars] = useState<Record<number, number>>({})
  const [code, setCode] = useState('')
  const [email, setEmail] = useState('')
  const [emailCode, setEmailCode] = useState('')
  const [token, setToken] = useState('')
  const [resetSignal, setResetSignal] = useState(0)
  const [sentTo, setSentTo] = useState<string | null>(null)
  const [errors, setErrors] = useState<string[]>([])
  const [busy, setBusy] = useState<'send' | 'vote' | null>(null)
  const [done, setDone] = useState(false)

  // A scanned card opens /vote/EVENT#c=CODE, so the code is filled in for the voter.
  useEffect(() => {
    const match = window.location.hash.match(/[#&]c=([A-Za-z0-9-]+)/)
    if (match) setCode(match[1])
  }, [])

  const limit = info.style === 'ranked' ? Math.min(3, info.participants.length) : info.max_picks
  const needsHumanCheck = info.mode === 'online' && TURNSTILE_SITE_KEY !== ''

  function toggle(id: number) {
    setPicks((current) => {
      if (current.includes(id)) return current.filter((x) => x !== id)
      if (info.style === 'pick' && limit === 1) return [id]
      return current.length >= limit ? current : [...current, id]
    })
  }

  async function sendCode() {
    setErrors([])
    if (!/^\S+@\S+\.\S+$/.test(email.trim())) return setErrors([t('vote.err_email')])

    setBusy('send')
    try {
      await requestEmailCode(eventCode, email.trim(), token)
      setSentTo(email.trim())
    } catch (error) {
      setErrors(getErrorMessages(error))
    } finally {
      setBusy(null)
      setToken('')
      setResetSignal((n) => n + 1)
    }
  }

  async function submit() {
    setErrors([])
    const items = buildItems(info.style, picks, stars)

    if (items.length === 0) return setErrors([t('vote.err_choose')])
    if (info.mode === 'in_person' && code.trim() === '') return setErrors([t('vote.err_code')])
    if (info.mode === 'online' && !/^\d{6}$/.test(emailCode.trim())) return setErrors([t('vote.err_email_code')])

    setBusy('vote')
    try {
      await castVote(eventCode, info.mode === 'in_person' ? { items, code: code.trim() } : { items, email: (sentTo ?? email).trim(), email_code: emailCode.trim() })
      setDone(true)
    } catch (error) {
      setErrors(getErrorMessages(error))
    } finally {
      setBusy(null)
    }
  }

  if (done) {
    return (
      <div role="status" className="rounded-xl border border-green-200 bg-green-50 p-8 text-center">
        <p className="text-2xl font-semibold text-green-700">{t('vote.thanks_title')}</p>
        <p className="mt-2 text-sm text-slate-700">{t('vote.thanks_text')}</p>
      </div>
    )
  }

  const hint =
    info.style === 'stars' ? t('vote.stars_hint')
    : info.style === 'ranked' ? t('vote.ranked_hint')
    : limit === 1 ? t('vote.pick_hint_one')
    : t('vote.pick_hint_many', { n: limit })

  return (
    <div className="space-y-6">
      <p className="text-sm font-medium text-slate-700">{hint}</p>

      <ul className="space-y-3">
        {info.participants.map((p) => {
          const position = picks.indexOf(p.id) + 1
          const chosen = position > 0
          const given = stars[p.id] ?? 0

          return (
            <li key={p.id} className={`rounded-xl border p-4 ${chosen || given > 0 ? 'border-slate-900 bg-slate-50' : 'border-slate-200 bg-white'}`}>
              <div className="flex items-center justify-between gap-3">
                <div className="min-w-0">
                  <p className="truncate font-medium text-slate-900">#{p.number} · {p.name}</p>
                  {p.team_name && <p className="truncate text-sm text-slate-500">{p.team_name}</p>}
                </div>

                {info.style === 'stars' ? (
                  <div role="group" aria-label={p.name} className="flex shrink-0 gap-1">
                    {[1, 2, 3, 4, 5].map((n) => (
                      <button
                        key={n}
                        type="button"
                        aria-label={t('vote.stars_label', { n })}
                        aria-pressed={given >= n}
                        onClick={() => setStars((s) => ({ ...s, [p.id]: s[p.id] === n ? 0 : n }))}
                        className="rounded p-1"
                      >
                        <Star weight={given >= n ? 'fill' : 'regular'} className={`h-7 w-7 ${given >= n ? 'text-amber-500' : 'text-slate-400'}`} aria-hidden="true" />
                      </button>
                    ))}
                  </div>
                ) : (
                  <button
                    type="button"
                    aria-pressed={chosen}
                    onClick={() => toggle(p.id)}
                    className={`inline-flex h-11 min-w-24 shrink-0 items-center justify-center rounded-lg px-4 text-sm font-medium ${
                      chosen ? 'bg-slate-900 text-white' : 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    }`}
                  >
                    {chosen ? (info.style === 'ranked' ? t('vote.rank_n', { n: position }) : t('vote.chosen')) : t('vote.choose')}
                  </button>
                )}
              </div>
            </li>
          )
        })}
      </ul>

      <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4">
        {info.mode === 'in_person' ? (
          <Field label={t('vote.code_label')} autoComplete="off" autoCapitalize="characters" value={code} onChange={(e) => setCode(e.target.value)} />
        ) : (
          <>
            <Field label={t('vote.email_label')} type="email" autoComplete="email" value={email} disabled={sentTo !== null} onChange={(e) => setEmail(e.target.value)} />
            {sentTo === null ? (
              <>
                <p className="text-xs text-slate-500">{t('vote.email_hint')}</p>
                <Turnstile onToken={setToken} resetSignal={resetSignal} />
                <Button onClick={() => void sendCode()} loading={busy === 'send'} disabled={needsHumanCheck && token === ''}>{t('vote.send_code')}</Button>
              </>
            ) : (
              <>
                <Alert kind="success">{t('vote.code_sent', { email: sentTo })}</Alert>
                <Field label={t('vote.email_code_label')} inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={emailCode} onChange={(e) => setEmailCode(e.target.value)} />
                <button type="button" className="text-sm text-slate-600 underline" onClick={() => { setSentTo(null); setEmailCode('') }}>{t('vote.change_email')}</button>
              </>
            )}
          </>
        )}
      </div>

      {errors.map((message) => <Alert key={message} kind="error">{message}</Alert>)}

      <Button onClick={() => void submit()} loading={busy === 'vote'} disabled={info.mode === 'online' && sentTo === null} className="h-12 w-full text-base">
        {t('vote.submit')}
      </Button>
      <p className="text-center text-xs text-slate-500">{t('vote.footer')}</p>
    </div>
  )
}