'use client'

import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useI18n } from '@/i18n/provider'
import { getErrorMessage } from '@/lib/api'
import { Card } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Alert } from '@/components/ui/alert'
import { ErrorState } from '@/components/ui/error-state'
import { InlineSpinner } from '@/components/ui/spinner'
import { restoreBallots } from './api'
import { useRemoved } from './hooks'

export function RemovedPanel({ eventId }: { eventId: number }) {
  const { t, formatDateTime } = useI18n()
  const queryClient = useQueryClient()
  const removed = useRemoved(eventId, true)
  const [done, setDone] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const restore = useMutation({
    mutationFn: (id: number) => restoreBallots(eventId, [id]),
    onSuccess: () => { setError(null); setDone(true); queryClient.invalidateQueries({ queryKey: ['events'] }) },
    onError: (e) => setError(getErrorMessage(e)),
  })

  return (
    <Card title={t('voting.removed_title')} description={t('voting.removed_hint')}>
      {done && <div className="mb-4"><Alert kind="success">{t('voting.restored_ok')}</Alert></div>}
      {error && <div className="mb-4"><Alert kind="error">{error}</Alert></div>}

      {removed.isLoading ? (
        <InlineSpinner />
      ) : removed.isError || !removed.data ? (
        <ErrorState message={getErrorMessage(removed.error)} onRetry={() => removed.refetch()} />
      ) : removed.data.length === 0 ? (
        <p className="py-4 text-center text-sm text-slate-500">{t('voting.removed_none')}</p>
      ) : (
        <ul className="divide-y divide-slate-100">
          {removed.data.map((b) => (
            <li key={b.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0">
              <div className="text-sm">
                <p className="font-medium text-slate-900">{t('voting.removed_item', { device: b.device })}</p>
                <p className="text-slate-500">
                  {b.reason ? t('voting.removed_reason', { reason: b.reason }) : ''}
                  {b.removed_at ? ` · ${formatDateTime(b.removed_at)}` : ''}
                </p>
              </div>
              <Button variant="secondary" onClick={() => { setDone(false); restore.mutate(b.id) }} loading={restore.isPending && restore.variables === b.id}>
                {t('voting.restore')}
              </Button>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}