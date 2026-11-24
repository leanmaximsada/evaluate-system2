'use client'

import { useEffect, useState } from 'react'
import QRCode from 'qrcode'

/** A QR code drawn in the browser. Nothing is sent to any service. */
export function QrImage({ value, size = 160, alt }: { value: string; size?: number; alt: string }) {
  const [src, setSrc] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    QRCode.toDataURL(value, { width: size * 2, margin: 1, errorCorrectionLevel: 'M' })
      .then((url) => { if (!cancelled) setSrc(url) })
      .catch(() => { if (!cancelled) setSrc(null) })
    return () => { cancelled = true }
  }, [value, size])

  if (!src) return <div style={{ width: size, height: size }} className="rounded bg-[#e5e7eb]" aria-hidden="true" />

  // eslint-disable-next-line @next/next/no-img-element
  return <img src={src} alt={alt} width={size} height={size} className="bg-[#ffffff]" />
}