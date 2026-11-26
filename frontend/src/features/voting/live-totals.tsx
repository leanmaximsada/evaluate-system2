'use client'

import type { PublicVoteInfo } from '@/types'
import { useI18n } from '@/i18n/provider'

export function LiveTotals({ totals }: { totals: NonNullable<PublicVoteInfo['totals']> }) {
  const { t } = useI18n()

  const unit = (score: string) =>
    totals.style === 'stars' ? `${score} ★` : `${score} ${t(totals.style === 'ranked' ? 'vote.unit_points' : 'vote.unit_votes')}`

  return (
    <section aria-label={t('vote.totals_title')} className="rounded-xl border border-slate-200 bg-white p-4">
      <h2 className="text-base font-semibold text-slate-900">{t('vote.totals_title')}</h2>
      <p className="mt-1 text-xs text-slate-500">{t('vote.totals_hint')}</p>
      <ol className="mt-3 space-y-2">
        {totals.rows.map((row) => (
          <li key={row.number} className="flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate text-slate-900">
              <span className="mr-2 font-semibold">{row.rank}.</span>{row.name}
            </span>
            <span className="shrink-0 font-medium text-slate-700">{unit(row.score)}</span>
          </li>
        ))}
      </ol>
    </section>
  )
}