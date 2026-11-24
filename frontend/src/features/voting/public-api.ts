import { api, ensureCsrfCookie } from '@/lib/api'
import type { PublicVoteInfo } from '@/types'

const path = (eventCode: string) => `/public/events/${encodeURIComponent(eventCode)}/vote`

/** Returns null when voting is not used for this event (a normal state, not an error). */
export async function getPublicVote(eventCode: string): Promise<PublicVoteInfo | null> {
  const res = await api.get<{ data: PublicVoteInfo }>(path(eventCode), {
    validateStatus: (status) => (status >= 200 && status < 300) || status === 404,
  })
  return res.status === 404 ? null : res.data.data
}

export async function requestEmailCode(eventCode: string, email: string, turnstileToken: string): Promise<void> {
  await ensureCsrfCookie()
  await api.post(`${path(eventCode)}/email-code`, { email, ...(turnstileToken ? { turnstile_token: turnstileToken } : {}) })
}

export interface BallotItemInput {
  participant_id: number
  value?: number
}

export interface CastPayload {
  items: BallotItemInput[]
  code?: string
  email?: string
  email_code?: string
}

export async function castVote(eventCode: string, payload: CastPayload): Promise<void> {
  await ensureCsrfCookie()
  await api.post(path(eventCode), payload)
}