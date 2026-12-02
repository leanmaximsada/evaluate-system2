import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { getReview, getTally, getVoting, listCodes, listRemoved } from './api'

// Every key starts with "events", so invalidating ['events'] refreshes all of them.
export const votingKey = (eventId: number) => ['events', 'voting', eventId] as const

export const useVoting = (eventId: number, refetchInterval: number | false = 15_000) =>
  useQuery({ queryKey: votingKey(eventId), queryFn: () => getVoting(eventId), enabled: Number.isFinite(eventId), refetchInterval })

export const useCodes = (eventId: number, page: number, enabled: boolean) =>
  useQuery({
    queryKey: ['events', 'voting-codes', eventId, page],
    queryFn: () => listCodes(eventId, page),
    enabled: enabled && Number.isFinite(eventId),
    placeholderData: keepPreviousData,
  })

export const useTally = (eventId: number, enabled: boolean) =>
  useQuery({ queryKey: ['events', 'voting-tally', eventId], queryFn: () => getTally(eventId), enabled, refetchInterval: 15_000 })

export const useReview = (eventId: number, enabled: boolean) =>
  useQuery({ queryKey: ['events', 'voting-review', eventId], queryFn: () => getReview(eventId), enabled, refetchInterval: 30_000 })

export const useRemoved = (eventId: number, enabled: boolean) =>
  useQuery({ queryKey: ['events', 'voting-removed', eventId], queryFn: () => listRemoved(eventId), enabled })