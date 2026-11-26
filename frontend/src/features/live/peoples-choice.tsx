'use client'

import { Medal, UsersThree } from '@phosphor-icons/react'
import { useI18n } from '@/i18n/provider'
import { ordinal } from '@/i18n/ordinal'
import type { PublicAudience } from './live-results'

const PODIUM: Record<number, { row: string; medal: string }> = {
  1: { row: 'bg-gradient-to-r from-amber-200 via-yellow-200 to-amber-300', medal: 'text-amber-600' },
  2: { row: 'bg-gradient-to-r from-slate-100 via-slate-200 to-slate-300', medal: 'text-slate-500' },
  3: { row: 'bg-gradient-to-r from-orange-100 via-orange-200 to-amber-300', medal: 'text-orange-700' },
}

export function PeoplesChoice({ audience, showTie }: { audience: PublicAudience; showTie: boolean }) {
  const { t, locale } = useI18n()

  const unit = (score: string) =>
    audience.style === 'stars' ? `${score} ★` : `${score} ${t(audience.style === 'ranked' ? 'vote.unit_points' : 'vote.unit_votes')}`

  return (
    <section aria-label={t('live.peoples_choice')} className="reveal-in mt-10">
      <h2 className="mb-4 flex items-center gap-3 text-[clamp(1.4rem,3vw,2.5rem)] font-semibold">
        <UsersThree weight="fill" className="h-[1.2em] w-[1.2em] text-amber-300" aria-hidden="true" />
        {t('live.peoples_choice')}
      </h2>

      <ol className="space-y-3">
        {audience.rows.map((row) => {
          const podium = PODIUM[row.rank]
          return (
            <li
              key={row.number}
              className={`grid grid-cols-[auto_auto_1fr_auto] items-center gap-3 rounded-2xl px-4 py-3 text-slate-900 shadow-lg sm:gap-5 sm:px-8 sm:py-4 ${podium ? podium.row : 'bg-white/95'}`}
            >
              <span className="block h-[clamp(1.5rem,2.6vw,2.75rem)] w-[clamp(1.5rem,2.6vw,2.75rem)]">
                {podium && <Medal weight="fill" className={`h-full w-full ${podium.medal}`} aria-hidden="true" />}
              </span>
              <span className="min-w-[3ch] text-[clamp(1rem,2vw,2rem)] font-semibold text-slate-700">{ordinal(locale, row.rank)}</span>
              <div className="min-w-0">
                <p className="truncate text-[clamp(1rem,2.2vw,2.2rem)] font-semibold">{row.name}</p>
                <p className="truncate text-[clamp(0.8rem,1.2vw,1.2rem)] text-slate-600">
                  #{row.number}
                  {row.team_name ? ` · ${row.team_name}` : ''}
                  {showTie && row.tied && <span className="ml-3 rounded bg-black/10 px-2 py-0.5 text-sm font-medium text-slate-700">{t('results.tied')}</span>}
                </p>
              </div>
              {row.score !== undefined && <span className="text-right text-[clamp(1.1rem,2.2vw,2.2rem)] font-bold tabular-nums">{unit(row.score)}</span>}
            </li>
          )
        })}
      </ol>
    </section>
  )
}