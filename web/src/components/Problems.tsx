import { useQuery } from '@tanstack/react-query'
import { ChevronRight, CircleAlert } from 'lucide-react'
import { Link } from 'react-router'
import { api } from '../lib/api'

type Health = {
  incident: boolean
  telegram: boolean
  sources: unknown[]
  pipeline: { failed: number; no_answer: number }
  accounts: { id: string; label: string; kind: 'practice' | 'demo' | 'live' | 'unknown'; connected: boolean }[]
}

/**
 * Home says nothing about health while everything works. When something needs the customer, one
 * plain line each: what is wrong, and a tap to fix it.
 */
export function Problems() {
  const h = useQuery({ queryKey: ['health'], queryFn: () => api<Health>('health'), refetchInterval: 30_000 }).data
  if (!h) return null
  const { failed, no_answer: silent } = h.pipeline
  const items: [string, string, string?][] = []
  if (h.incident) items.push(['We are fixing a problem', 'Copying may be slower than usual.'])
  // before setup is done the "next step" card asks for Telegram instead
  if (!h.telegram && h.sources.length) items.push(['Telegram is disconnected', 'Tap to connect it again.', '/start/telegram'])
  for (const a of h.accounts) if (a.kind !== 'practice' && !a.connected) items.push([`${a.label} is not connected`, 'New trades can\'t be copied to it. Tap to fix it.', '/app/brokers'])
  if (failed) items.push([`${failed} trade${failed === 1 ? '' : 's'} failed in the last 24 hours`, 'Tap to see why.', '/app/trades?tab=failed'])
  if (silent) items.push([`${silent} trade${silent === 1 ? '' : 's'} got no answer from your broker account`, 'MetaTrader may have been closed. Tap to see which.', '/app/signal-log?status=no_response'])
  if (!items.length) return null
  return (
    <ul className="divide-y divide-down/15 rounded-3xl bg-down-soft px-4" aria-label="Needs your attention">
      {items.map(([title, sub, to]) => {
        const body = (
          <>
            <CircleAlert className="size-5 shrink-0 text-down" />
            <span className="min-w-0 flex-1">
              <span className="block font-semibold text-down">{title}</span>
              <span className="block text-sm text-ink-2">{sub}</span>
            </span>
            {to && <ChevronRight className="size-5 shrink-0 text-down" />}
          </>
        )
        return <li key={title}>{to ? <Link to={to} className="flex items-center gap-3 py-3">{body}</Link> : <div className="flex items-center gap-3 py-3">{body}</div>}</li>
      })}
    </ul>
  )
}
