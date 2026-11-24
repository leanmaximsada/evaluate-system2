'use client'

import { Printer } from '@phosphor-icons/react'
import type { GeneratedCode } from '@/types'
import { useI18n } from '@/i18n/provider'
import { Button } from '@/components/ui/button'
import { QrImage } from './qr-image'

interface Props {
  eventName: string
  eventCode: string
  codes: GeneratedCode[]
}

export function CodeCards({ eventName, eventCode, codes }: Props) {
  const { t } = useI18n()
  const origin = typeof window === 'undefined' ? '' : window.location.origin

  return (
    <div className="space-y-4">
      <div className="print:hidden">
        <Button variant="secondary" onClick={() => window.print()}>
          <Printer className="h-4 w-4" aria-hidden="true" />{t('voting.print')}
        </Button>
      </div>

      {/* The theme-light class keeps the cards black on white when printed from dark mode. */}
      <div className="print-area theme-light grid grid-cols-2 gap-3 bg-[#ffffff] p-2 sm:grid-cols-3">
        {codes.map((item) => (
          <div key={item.label} className="break-inside-avoid rounded-lg border border-[#d4d4d8] bg-[#ffffff] p-3 text-center text-[#111827]">
            <p className="truncate text-sm font-semibold">{eventName}</p>
            <div className="mt-2 flex justify-center">
              <QrImage value={`${origin}/vote/${encodeURIComponent(eventCode)}#c=${item.code}`} size={112} alt={`${t('voting.card_scan')} ${item.label}`} />
            </div>
            <p className="mt-1 text-xs">{t('voting.card_scan')}</p>
            <p className="mt-2 text-xs text-[#52525b]">{t('voting.card_or_type')}</p>
            <p className="font-mono text-lg font-bold tracking-widest">{item.code}</p>
            <p className="mt-1 text-xs text-[#71717a]">{item.label}</p>
          </div>
        ))}
      </div>
    </div>
  )
}