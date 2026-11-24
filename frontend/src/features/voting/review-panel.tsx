'use client'

import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import type { ReviewCluster } from '@/types'
import { useI18n } from '@/i18n/provider'
import { getErrorMessage, getErrorMessages } from '@/lib/api'
import { Card } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Alert } from '@/components/ui/alert'
import { Modal } from '@/components/ui/modal'
import { ErrorState } from '@/components/ui/error-state'
import { InlineSpinner } from '@/components/ui/spinner'
import { invalidateBallots } from './api'
import { useReview } from './hooks'

export function ReviewPanel({ eventId }: { eventId: number }) {
  const { t, formatDateTime } = useI18n()
  const queryClient = useQueryClient()
  const review = useReview(eventId, true)

  const [target, setTarget] = useState<ReviewCluster | null>(null)
  const [reason, setReason] = useState('')
  const [reasonError, setReasonError] = useState(false)
  const [messages, setMessages] = useState<string[]>([])
  const [done, setDone] = useState(false)

  const remove = useMutation({
    mutationFn: (cluster: ReviewCluster) => invalidateBallots(eventId, cluster.ballot_ids, reason.trim()),
    onSuccess: () => { setTarget(null); setReason(''); setDone(true); queryClient.invalidateQueries({ queryKey: ['events'] }) },
    onError: (e) => setMessages(getErrorMessages(e)),
  })

  function close() {
    setTarget(null)
    setReason('')
    setReasonError(false)
    setMessages([])
  }

  function confirm() {
    if (reason.trim().length < 3) return setReasonError(true)
    setReasonError(false)
    if (target) remove.mutate(target)
  }

  return (
    <Card title={t('voting.review_title')} description={t('voting.review_hint')}>
      {done && <div className="mb-4"><Alert kind="success">{t('voting.invalidated_ok')}</Alert></div>}

      {review.isLoading ? (
        <InlineSpinner />
      ) : review.isError || !review.data ? (
        <ErrorState message={getErrorMessage(review.error)} onRetry={() => review.refetch()} />
      ) : review.data.clusters.length === 0 ? (
        <p className="py-4 text-center text-sm text-slate-500">{t('voting.review_none', { n: review.data.threshold })}</p>
      ) : (
        <ul className="space-y-3">
          {review.data.clusters.map((c) => (
            <li key={c.device} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 p-4">
              <p className="text-sm text-amber-900">
                {t('voting.review_cluster', { count: c.count, device: c.device, from: formatDateTime(c.first_at), to: formatDateTime(c.last_at) })}
              </p>
              <Button variant="danger" onClick={() => { setDone(false); setTarget(c) }}>{t('voting.review_remove')}</Button>
            </li>
          ))}
        </ul>
      )}

      <Modal open={target !== null} title={t('voting.invalidate_title')} onClose={close}>
        <p className="text-sm text-slate-600">{target ? t('voting.invalidate_text', { count: target.count }) : ''}</p>
        {messages.map((m) => <Alert key={m} kind="error">{m}</Alert>)}
        <div className="space-y-1.5">
          <label htmlFor="invalidate-reason" className="block text-sm font-medium text-slate-900">{t('voting.review_reason')}</label>
          <textarea
            id="invalidate-reason"
            rows={2}
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            className="block w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm shadow-sm focus:border-slate-900 focus:outline-none focus:ring-2 focus:ring-slate-900/10"
          />
          {reasonError && <p role="alert" className="text-sm text-red-600">{t('voting.err_reason')}</p>}
        </div>
        <div className="flex justify-end gap-2 pt-2">
          <Button variant="secondary" onClick={close} disabled={remove.isPending}>{t('common.cancel')}</Button>
          <Button variant="danger" onClick={confirm} loading={remove.isPending}>{t('voting.review_remove')}</Button>
        </div>
      </Modal>
    </Card>
  )
}