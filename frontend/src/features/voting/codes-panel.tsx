'use client'

import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import type { GeneratedCode, VoterCodeItem } from '@/types'
import { useI18n } from '@/i18n/provider'
import { getErrorMessage, getErrorMessages } from '@/lib/api'
import { Card } from '@/components/ui/card'
import { Field } from '@/components/ui/field'
import { Button } from '@/components/ui/button'
import { Alert } from '@/components/ui/alert'
import { ConfirmDialog } from '@/components/ui/confirm-dialog'
import { Pagination } from '@/components/ui/pagination'
import { ErrorState } from '@/components/ui/error-state'
import { InlineSpinner } from '@/components/ui/spinner'
import { generateCodes, revokeCode } from './api'
import { useCodes } from './hooks'
import { CodeCards } from './code-cards'

const tone = {
  unused: 'bg-slate-100 text-slate-600 ring-slate-200',
  used: 'bg-green-50 text-green-700 ring-green-200',
  revoked: 'bg-red-50 text-red-700 ring-red-200',
}

interface Props {
  eventId: number
  eventName: string
  eventCode: string
}

export function CodesPanel({ eventId, eventName, eventCode }: Props) {
  const { t, tx, formatDateTime } = useI18n()
  const queryClient = useQueryClient()
  const [page, setPage] = useState(1)
  const [count, setCount] = useState('50')
  const [batch, setBatch] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [messages, setMessages] = useState<string[]>([])
  const [generated, setGenerated] = useState<GeneratedCode[] | null>(null)
  const [toRevoke, setToRevoke] = useState<VoterCodeItem | null>(null)
  const [feedback, setFeedback] = useState<string | null>(null)

  const codes = useCodes(eventId, page, true)
  const refresh = () => queryClient.invalidateQueries({ queryKey: ['events'] })

  const create = useMutation({
    mutationFn: () => generateCodes(eventId, Number(count), batch.trim()),
    onSuccess: (result) => { setGenerated(result.codes); setMessages([]); setPage(1); refresh() },
    onError: (e) => setMessages(getErrorMessages(e)),
  })
  const revoke = useMutation({
    mutationFn: (code: VoterCodeItem) => revokeCode(eventId, code.id),
    onSuccess: () => { setFeedback(null); refresh() },
    onError: (e) => setFeedback(getErrorMessage(e)),
    onSettled: () => setToRevoke(null),
  })

  function submit() {
    const found: Record<string, string> = {}
    const n = Number(count)
    if (!Number.isInteger(n) || n < 1 || n > 500) found.count = 'voting.err_count'
    if (batch.trim() === '') found.batch = 'voting.err_batch'
    setErrors(found)
    setMessages([])
    if (Object.keys(found).length === 0) create.mutate()
  }

  return (
    <div className="space-y-6">
      <Card title={t('voting.codes_title')} description={t('voting.codes_hint')}>
        <div className="space-y-4">
          {messages.map((m) => <Alert key={m} kind="error">{m}</Alert>)}
          <div className="grid gap-4 sm:grid-cols-3">
            <Field label={t('voting.gen_count')} type="number" min={1} max={500} value={count} error={errors.count} onChange={(e) => setCount(e.target.value)} />
            <div className="sm:col-span-2">
              <Field label={t('voting.gen_batch')} autoComplete="off" value={batch} error={errors.batch} onChange={(e) => setBatch(e.target.value)} />
            </div>
          </div>
          <Button onClick={submit} loading={create.isPending}>{t('voting.gen_btn')}</Button>
        </div>
      </Card>

      {generated && (
        <Card title={t('voting.gen_title')}>
          <div className="space-y-4">
            <Alert kind="info">{t('voting.gen_warning')}</Alert>
            <CodeCards eventName={eventName} eventCode={eventCode} codes={generated} />
          </div>
        </Card>
      )}

      <Card title={t('voting.codes_list')}>
        {feedback && <div className="mb-4"><Alert kind="error">{feedback}</Alert></div>}
        {codes.isLoading ? (
          <InlineSpinner />
        ) : codes.isError || !codes.data ? (
          <ErrorState message={getErrorMessage(codes.error)} onRetry={() => codes.refetch()} />
        ) : codes.data.data.length === 0 ? (
          <p className="py-6 text-center text-sm text-slate-500">{t('voting.codes_none')}</p>
        ) : (
          <div className="space-y-4">
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead className="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                  <tr>
                    <th scope="col" className="px-3 py-2 font-medium">{t('voting.col_label')}</th>
                    <th scope="col" className="px-3 py-2 font-medium">{t('voting.col_batch')}</th>
                    <th scope="col" className="px-3 py-2 font-medium">{t('voting.col_status')}</th>
                    <th scope="col" className="px-3 py-2 font-medium">{t('voting.col_used')}</th>
                    <th scope="col" className="px-3 py-2 text-right font-medium">{t('common.actions')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {codes.data.data.map((c) => (
                    <tr key={c.id}>
                      <td className="px-3 py-2 font-mono">{c.label}</td>
                      <td className="px-3 py-2 text-slate-600">{c.batch}</td>
                      <td className="px-3 py-2">
                        <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset ${tone[c.status]}`}>{t(`voting.code_${c.status}`)}</span>
                      </td>
                      <td className="px-3 py-2 text-slate-600">{c.used_at ? formatDateTime(c.used_at) : '—'}</td>
                      <td className="px-3 py-2 text-right">
                        {c.status === 'unused' && <Button variant="secondary" onClick={() => setToRevoke(c)}>{t('voting.revoke')}</Button>}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination meta={codes.data.meta} onPage={setPage} disabled={codes.isFetching} />
          </div>
        )}
      </Card>

      <ConfirmDialog
        open={toRevoke !== null}
        title={t('voting.revoke_title')}
        message={toRevoke ? t('voting.revoke_text', { label: toRevoke.label }) : ''}
        confirmLabel={t('voting.revoke')}
        danger
        loading={revoke.isPending}
        onConfirm={() => toRevoke && revoke.mutate(toRevoke)}
        onCancel={() => setToRevoke(null)}
      />
      <span className="hidden">{tx('')}</span>
    </div>
  )
}