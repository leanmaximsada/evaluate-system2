'use client'

import { useEffect, useRef, useState } from 'react'
import type { VotingSettings } from '@/types'
import { useI18n } from '@/i18n/provider'
import { Card } from '@/components/ui/card'
import { LiveIndicator } from '@/features/live/live-indicator'
import type { ConnectionState } from '@/features/live/use-realtime'

function Counter({ label, value, big = false }: { label: string; value: number; big?: boolean }) {
  const previous = useRef(value)
  const [bump, setBump] = useState(false)

  // A short pulse whenever the number goes up, so a vote arriving is easy to notice.
  useEffect(() => {
    if (value > previous.current) {
      setBump(true)
      const timer = setTimeout(() => setBump(false), 700)
      previous.current = value
      return () => clearTimeout(timer)
    }
    previous.current = value
  }, [value])

  return (
    <div className="rounded-xl border border-slate-200 bg-slate-50 p-4">
      <p className="text-sm font-medium text-slate-600">{label}</p>
      <p className={`mt-2 font-semibold tabular-nums tracking-tight text-slate-900 transition-transform duration-300 ${big ? 'text-5xl' : 'text-3xl'} ${bump ? 'scale-110 text-green-600' : ''}`}>
        {value}
      </p>
    </div>
  )
}

export function LiveCounters({ settings, connection }: { settings: VotingSettings; connection: ConnectionState }) {
  const { t } = useI18n()
  const { valid, invalid, last_minute } = settings.ballots
  const { used, total } = settings.codes
  const percent = total > 0 ? Math.round((used / total) * 100) : 0

  return (
    <Card title={t('voting.live_title')} action={<LiveIndicator state={connection} />}>
      <div className="grid gap-4 sm:grid-cols-3">
        <Counter label={t('voting.live_valid')} value={valid} big />
        <Counter label={t('voting.live_minute')} value={last_minute} />
        <Counter label={t('voting.live_removed')} value={invalid} />
      </div>

      {settings.mode === 'in_person' && total > 0 && (
        <div className="mt-5 space-y-2">
          <p className="text-sm text-slate-600">{t('voting.stat_codes', { used, total })}</p>
          <div className="h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-valuenow={percent} aria-valuemin={0} aria-valuemax={100}>
            <div className="h-full rounded-full bg-slate-900 transition-all duration-500" style={{ width: `${percent}%` }} />
          </div>
        </div>
      )}
    </Card>
  )
}