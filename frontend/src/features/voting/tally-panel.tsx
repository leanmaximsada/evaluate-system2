'use client'

import { useI18n } from '@/i18n/provider'
import { getErrorMessage } from '@/lib/api'
import { Card } from '@/components/ui/card'
import { ErrorState } from '@/components/ui/error-state'
import { InlineSpinner } from '@/components/ui/spinner'
import { useTally } from './hooks'

export function TallyPanel({ eventId }: { eventId: number }) {
  const { t } = useI18n()
  const tally = useTally(eventId, true)

  return (
    <Card title={t('voting.tally_title')} description={t('voting.tally_hint')}>
      {tally.isLoading ? (
        <InlineSpinner />
      ) : tally.isError || !tally.data ? (
        <ErrorState message={getErrorMessage(tally.error)} onRetry={() => tally.refetch()} />
      ) : tally.data.summary.valid_ballots === 0 ? (
        <p className="py-6 text-center text-sm text-slate-500">{t('voting.tally_none')}</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
              <tr>
                <th scope="col" className="px-3 py-2 font-medium">{t('results.col_rank')}</th>
                <th scope="col" className="px-3 py-2 font-medium">{t('results.col_participant')}</th>
                <th scope="col" className="px-3 py-2 font-medium">{t('voting.col_votes')}</th>
                <th scope="col" className="px-3 py-2 font-medium">{t(tally.data.style === 'stars' ? 'voting.col_average' : 'voting.col_points')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {tally.data.rows.map((r) => (
                <tr key={r.participant_id}>
                  <td className="px-3 py-2 font-semibold text-slate-900">
                    {r.rank ?? '—'}
                    {r.tied && <span className="ml-2 rounded bg-slate-100 px-1.5 py-0.5 text-xs font-medium text-slate-600">{t('results.tied')}</span>}
                  </td>
                  <td className="px-3 py-2">
                    <span className="font-medium text-slate-900">{r.name}</span>
                    <span className="ml-2 text-slate-500">#{r.number}</span>
                  </td>
                  <td className="px-3 py-2 text-slate-600">{r.votes}</td>
                  <td className="px-3 py-2 font-medium text-slate-900">{r.score ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Card>
  )
}