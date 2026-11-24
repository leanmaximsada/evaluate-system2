'use client'

import { useState } from 'react'
import { Copy } from '@phosphor-icons/react'
import { useI18n } from '@/i18n/provider'
import { Card } from '@/components/ui/card'
import { Button } from '@/components/ui/button'
import { QrImage } from './qr-image'

export function SharePanel({ eventCode }: { eventCode: string }) {
  const { t } = useI18n()
  const [copied, setCopied] = useState(false)
  const url = `${typeof window === 'undefined' ? '' : window.location.origin}/vote/${encodeURIComponent(eventCode)}`

  async function copy() {
    try {
      await navigator.clipboard.writeText(url)
      setCopied(true)
    } catch {
      setCopied(false)
    }
  }

  return (
    <Card title={t('voting.share_title')} description={t('voting.share_hint')}>
      <div className="flex flex-wrap items-center gap-6">
        <div className="rounded-lg border border-slate-200 bg-[#ffffff] p-2">
          <QrImage value={url} size={140} alt={t('voting.share_title')} />
        </div>
        <div className="min-w-0 space-y-3">
          <p className="break-all font-mono text-sm text-slate-900">{url}</p>
          <Button variant="secondary" onClick={() => void copy()}>
            <Copy className="h-4 w-4" aria-hidden="true" />{copied ? t('voting.share_copied') : t('voting.share_copy')}
          </Button>
        </div>
      </div>
    </Card>
  )
}