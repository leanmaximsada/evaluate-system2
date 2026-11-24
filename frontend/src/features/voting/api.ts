import { api } from '@/lib/api'
import type { GeneratedCode, Paginated, Tally, VoteReview, VoterCodeItem, VotingMode, VotingSettings, VotingStyle } from '@/types'

export interface VotingInput {
  enabled: boolean
  mode: VotingMode
  style: VotingStyle
  max_picks: number
  opens_at: string | null
  closes_at: string | null
}

const base = (eventId: number) => `/events/${eventId}/voting`

export async function getVoting(eventId: number): Promise<VotingSettings> {
  return (await api.get<{ data: VotingSettings }>(base(eventId))).data.data
}

export async function updateVoting(eventId: number, input: VotingInput): Promise<VotingSettings> {
  return (await api.put<{ data: VotingSettings }>(base(eventId), input)).data.data
}

export async function openVoting(eventId: number): Promise<VotingSettings> {
  return (await api.post<{ data: VotingSettings }>(`${base(eventId)}/open`)).data.data
}

export async function closeVoting(eventId: number): Promise<VotingSettings> {
  return (await api.post<{ data: VotingSettings }>(`${base(eventId)}/close`)).data.data
}

export async function listCodes(eventId: number, page: number): Promise<Paginated<VoterCodeItem>> {
  return (await api.get<Paginated<VoterCodeItem>>(`${base(eventId)}/codes`, { params: { page } })).data
}

/** The readable codes are in this response only. */
export async function generateCodes(eventId: number, count: number, batch: string): Promise<{ batch: string; codes: GeneratedCode[] }> {
  return (await api.post<{ data: { batch: string; codes: GeneratedCode[] } }>(`${base(eventId)}/codes`, { count, batch })).data.data
}

export async function revokeCode(eventId: number, codeId: number): Promise<void> {
  await api.post(`${base(eventId)}/codes/${codeId}/revoke`)
}

export async function getTally(eventId: number): Promise<Tally> {
  return (await api.get<{ data: Tally }>(`${base(eventId)}/tally`)).data.data
}

export async function getReview(eventId: number): Promise<VoteReview> {
  return (await api.get<{ data: VoteReview }>(`${base(eventId)}/review`)).data.data
}

export async function invalidateBallots(eventId: number, ballotIds: number[], reason: string): Promise<number> {
  return (await api.post<{ data: { changed: number } }>(`${base(eventId)}/ballots/invalidate`, { ballot_ids: ballotIds, reason })).data.data.changed
}