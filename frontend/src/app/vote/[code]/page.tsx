'use client'

import { useParams } from 'next/navigation'
import { PublicVote } from '@/features/voting/public-vote'

export default function VotePage() {
  const params = useParams<{ code: string }>()
  return <PublicVote eventCode={decodeURIComponent(params.code)} />
}