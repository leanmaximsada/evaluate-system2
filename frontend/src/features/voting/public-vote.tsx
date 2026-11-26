'use client'

import { useQuery } from '@tanstack/react-query'
import { Trophy } from '@phosphor-icons/react'
import { useI18n } from '@/i18n/provider'
import { LanguageSwitcher } from '@/components/ui/language-switcher'
import { ThemeToggle } from '@/theme/theme-toggle'
import { getPublicVote } from './public-api'
import { VoteForm } from './vote-form'
import { LiveTotals } from './live-totals'

export function PublicVote({ eventCode }: { eventCode: string }) {
  const { t, formatDateTime } = useI18n()

  const query = useQuery({
    queryKey: ['public-vote', eventCode],
    queryFn: () => getPublicVote(eventCode),
    retry: false,
    // Pick up "voting opened" or "voting closed" without a reload.
    refetchInterval: 20_000,
  })

  const info = query.data ?? undefined

  return (
    <div className="min-h-screen bg-slate-50">
      <header className="border-b border-slate-200 bg-white">
        <div className="mx-auto flex max-w-xl items-center justify-between gap-3 px-4 py-3">
          <span className="flex items-center gap-2 font-semibold text-slate-900">
            <Trophy weight="fill" className="h-5 w-5 text-amber-500" aria-hidden="true" />
            {t('vote.title')}
          </span>
          <div className="flex items-center gap-2"><LanguageSwitcher /><ThemeToggle /></div>
        </div>
      </header>

      <main className="mx-auto max-w-xl space-y-6 p-4 pb-12 sm:py-8">
        {query.isLoading ? (
          <p role="status" className="py-16 text-center text-slate-500">{t('vote.loading')}</p>
        ) : query.data === null ? (
          <div className="py-16 text-center">
            <p className="text-xl font-semibold text-slate-900">{t('vote.not_available')}</p>
          </div>
        ) : query.isError || !info ? (
          <p role="status" className="py-16 text-center text-slate-500">{t('vote.error')}</p>
        ) : (
          <>
            <div>
              <h1 className="text-2xl font-semibold text-slate-900">{info.event.name}</h1>
              {info.status === 'open' && info.closes_at && <p className="mt-1 text-sm text-slate-500">{t('vote.closes', { date: formatDateTime(info.closes_at) })}</p>}
            </div>

            {info.status === 'not_started' && (
              <div role="status" className="rounded-xl border border-slate-200 bg-white p-6 text-center">
                <p className="text-lg font-semibold text-slate-900">{t('vote.not_started')}</p>
                <p className="mt-1 text-sm text-slate-500">{t('vote.not_started_text')}</p>
              </div>
            )}
            {info.status === 'closed' && (
              <div role="status" className="rounded-xl border border-slate-200 bg-white p-6 text-center">
                <p className="text-lg font-semibold text-slate-900">{t('vote.closed')}</p>
                <p className="mt-1 text-sm text-slate-500">{t('vote.closed_text')}</p>
              </div>
            )}
            {info.status === 'open' && <VoteForm info={info} eventCode={eventCode} />}
            {info.status === 'open' && info.totals && <LiveTotals totals={info.totals} />}
          </>
        )}
      </main>
    </div>
  )
}