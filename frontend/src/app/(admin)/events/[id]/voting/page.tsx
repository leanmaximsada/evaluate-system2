'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { useParams } from 'next/navigation'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useAuth } from '@/features/auth/use-auth'
import { useEvent } from '@/features/events/hooks'
import { useRealtimeSignal, type ConnectionState } from '@/features/live/use-realtime'
import { closeVoting, openVoting, updateVoting, type VotingInput } from '@/features/voting/api'
import { useVoting } from '@/features/voting/hooks'
import { VotingSettingsForm } from '@/features/voting/voting-settings-form'
import { LiveCounters } from '@/features/voting/live-counters'
import { CodesPanel } from '@/features/voting/codes-panel'
import { SharePanel } from '@/features/voting/share-panel'
import { TallyPanel } from '@/features/voting/tally-panel'
import { ReviewPanel } from '@/features/voting/review-panel'
import { RemovedPanel } from '@/features/voting/removed-panel'
import { useI18n } from '@/i18n/provider'
import type { MessageKey } from '@/i18n/messages/en'
import { getErrorMessage } from '@/lib/api'
import { Card } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { Alert } from '@/components/ui/alert'
import { ConfirmDialog } from '@/components/ui/confirm-dialog'
import { ErrorState } from '@/components/ui/error-state'
import { InlineSpinner } from '@/components/ui/spinner'

const statusTone = {
  not_started: 'bg-slate-100 text-slate-600 ring-slate-200',
  open: 'bg-green-50 text-green-700 ring-green-200',
  closed: 'bg-amber-50 text-amber-700 ring-amber-200',
}

export default function EventVotingPage() {
  const { t } = useI18n()
  const { can } = useAuth()
  const eventId = Number(useParams<{ id: string }>().id)
  const queryClient = useQueryClient()
  const { data: event } = useEvent(eventId)

  const [conn, setConn] = useState<ConnectionState>('connecting')
  // With live updates the tab only needs a slow safety refresh. Without them it polls every few seconds.
  const voting = useVoting(eventId, conn === 'connected' ? 60_000 : 5_000)

  const [confirm, setConfirm] = useState<'open' | 'close' | null>(null)
  const [feedback, setFeedback] = useState<{ kind: 'success' | 'error'; text: string } | null>(null)

  const refresh = () => queryClient.invalidateQueries({ queryKey: ['events'] })

  // A burst of votes sends many signals. Refresh at most about twice a second, and never miss the last one.
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null)
  const onSignal = useCallback(() => {
    if (timer.current) return
    timer.current = setTimeout(() => {
      timer.current = null
      queryClient.invalidateQueries({
        predicate: (q) => q.queryKey[0] === 'events' && typeof q.queryKey[1] === 'string' && q.queryKey[1].startsWith('voting'),
      })
    }, 400)
  }, [queryClient])

  useEffect(() => () => { if (timer.current) clearTimeout(timer.current) }, [])
  useRealtimeSignal(`events.${eventId}.voting`, 'voting.updated', true, onSignal, setConn)

  const save = useMutation({ mutationFn: (input: VotingInput) => updateVoting(eventId, input), onSuccess: () => { setFeedback(null); refresh() } })
  const open = useMutation({
    mutationFn: () => openVoting(eventId),
    onSuccess: () => { setFeedback({ kind: 'success', text: t('voting.opened_ok') }); refresh() },
    onError: (e) => setFeedback({ kind: 'error', text: getErrorMessage(e) }),
    onSettled: () => setConfirm(null),
  })
  const close = useMutation({
    mutationFn: () => closeVoting(eventId),
    onSuccess: () => { setFeedback({ kind: 'success', text: t('voting.closed_ok') }); refresh() },
    onError: (e) => setFeedback({ kind: 'error', text: getErrorMessage(e) }),
    onSettled: () => setConfirm(null),
  })

  if (voting.isLoading || !event) return <InlineSpinner />
  if (voting.isError || !voting.data) return <ErrorState message={getErrorMessage(voting.error)} onRetry={() => voting.refetch()} />

  const v = voting.data
  const isOpen = v.status === 'open'

  return (
    <div className="max-w-4xl space-y-6">
      <p className="text-sm text-slate-600">{t('voting.intro')}</p>

      {feedback && <Alert kind={feedback.kind}>{feedback.text}</Alert>}

      {v.enabled && (
        <Card title={t('voting.status_title')}>
          <div className="flex flex-wrap items-center justify-between gap-4">
            <div className="space-y-2">
              <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${statusTone[v.public_status]}`}>
                {t(`voting.status_${v.public_status}`)}
              </span>
              <p className="text-sm text-slate-600">{t('voting.status_method', { method: t(`voting.method_${v.ranking_method}` as MessageKey) })}</p>
            </div>
            <div className="flex gap-2">
              {isOpen ? (
                <Button variant="danger" onClick={() => setConfirm('close')}>{t('voting.close_btn')}</Button>
              ) : (
                <Button onClick={() => setConfirm('open')}>{t(v.status === 'closed' ? 'voting.reopen_btn' : 'voting.open_btn')}</Button>
              )}
            </div>
          </div>
        </Card>
      )}

      {v.enabled && <LiveCounters settings={v} connection={conn} />}

      <Card title={t('voting.settings_title')} description={t('voting.settings_hint')}>
        <VotingSettingsForm settings={v} onSave={(input) => save.mutateAsync(input)} />
      </Card>

      {v.enabled && v.mode === 'in_person' && <CodesPanel eventId={eventId} eventName={event.name} eventCode={event.code} />}
      {v.enabled && v.mode === 'online' && <SharePanel eventCode={event.code} />}
      {v.enabled && can('results.view') && <TallyPanel eventId={eventId} />}
      {v.enabled && v.ballots.valid > 0 && <ReviewPanel eventId={eventId} />}
      {v.enabled && v.ballots.invalid > 0 && <RemovedPanel eventId={eventId} />}

      <ConfirmDialog
        open={confirm === 'open'}
        title={t('voting.open_title')}
        message={t('voting.open_text')}
        confirmLabel={t('voting.open_btn')}
        loading={open.isPending}
        onConfirm={() => open.mutate()}
        onCancel={() => setConfirm(null)}
      />
      <ConfirmDialog
        open={confirm === 'close'}
        title={t('voting.close_title')}
        message={t('voting.close_text')}
        confirmLabel={t('voting.close_btn')}
        danger
        loading={close.isPending}
        onConfirm={() => close.mutate()}
        onCancel={() => setConfirm(null)}
      />
    </div>
  )
}