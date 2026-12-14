import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { Activity, CircleAlert, CircleCheck, CirclePause, Plug } from 'lucide-react'
import { Link } from 'react-router'
import { api } from '../lib/api'
import { ago } from '../lib/format'
import { Badge, Card } from './ui'

type Health = {
  state: 'running' | 'paused' | 'paused_by_pipstream' | 'not_connected' | 'degraded'
  incident: boolean
  telegram: boolean
  sources: { id: string; title: string; copying: boolean; mode: string; received_24h: number; parsed_24h: number; last_post_at: string | null }[]
  pipeline: { received: number; parsed: number; skipped: number; requests: number; filled: number; failed: number; no_answer: number; median_ms: number | null; p95_ms: number | null }
  accounts: { id: string; label: string; platform: string; kind: 'practice' | 'demo' | 'live' | 'unknown'; connected: boolean; detail: string | null; filled_24h: number; failed_24h: number; no_answer_24h: number }[]
}

const KIND: Record<string, [string, 'neutral' | 'brand' | 'down' | 'warn']> = {
  practice: ['Practice', 'neutral'], demo: ['Demo', 'brand'], live: ['LIVE · real money', 'down'], unknown: ['Not checked in', 'warn'],
}

const ms = (v: number | null) => (v == null ? '—' : v < 1000 ? `${v} ms` : `${(v / 1000).toFixed(1)} s`)

/**
 * Operational health, last 24 hours: is copying running, are sources posting and being read,
 * are orders being sent and answered, which accounts are affected. Trading results are shown
 * separately: a healthy copier can still follow a losing strategy.
 */
export function HealthPanel() {
  const q = useQuery({ queryKey: ['health'], queryFn: () => api<Health>('health'), refetchInterval: 30_000 })
  const h = q.data
  if (!h) return null
  const p = h.pipeline
  const problems = p.failed + p.no_answer
  const steps: [string, number, string?][] = [
    ['Posts received', p.received],
    ['Read as signals', p.parsed],
    ['Skipped by your rules', p.skipped],
    ['Order requests sent', p.requests],
    ['Filled', p.filled, 'text-up'],
    ['Refused or no answer', problems, problems ? 'text-down' : undefined],
  ]
  return (
    <section aria-labelledby="health-title" className="space-y-2">
      <div className="flex items-center justify-between px-1">
        <h2 id="health-title" className="flex items-center gap-1.5 text-sm font-semibold tracking-wide text-ink-3 uppercase"><Activity className="size-4" /> System health · 24 h</h2>
        <Link to="/app/activity" className="text-sm font-semibold text-brand">Activity log</Link>
      </div>
      {h.incident && (
        <p className="flex items-center gap-2 rounded-2xl bg-warn-soft p-3 text-sm text-warn"><CircleAlert className="size-4 shrink-0" /> PipStream is looking into a service problem right now. Copying may be delayed.</p>
      )}
      <Card className="p-0">
        <ol className="grid grid-cols-3 divide-x divide-line border-b border-line md:grid-cols-6" aria-label="Signal pipeline">
          {steps.map(([l, n, c]) => (
            <li key={l} className="p-3">
              <span className={clsx('block text-xl font-bold tabular', c)}>{n}</span>
              <span className="block text-[11px] leading-tight text-ink-3">{l}</span>
            </li>
          ))}
        </ol>
        <div className="flex flex-wrap gap-x-4 gap-y-1 px-3 py-2 text-xs text-ink-3">
          <span>Post → fill, median {ms(p.median_ms)}{p.p95_ms != null ? ` · 95% within ${ms(p.p95_ms)}` : ''}</span>
          {problems > 0 && <Link to="/app/activity?status=failed" className="font-semibold text-down">See what failed</Link>}
        </div>
      </Card>
      <div className="grid gap-2 md:grid-cols-2">
        <Card className="py-1">
          <h3 className="pt-2 text-xs font-semibold text-ink-3 uppercase">Sources</h3>
          {!h.telegram ? (
            <Link to="/start/telegram" className="flex items-center gap-2 py-3 text-sm font-semibold text-brand"><Plug className="size-4" /> Connect Telegram to start receiving signals</Link>
          ) : !h.sources.length ? (
            <Link to="/start/channels" className="flex items-center gap-2 py-3 text-sm font-semibold text-brand"><Plug className="size-4" /> Pick a channel to follow</Link>
          ) : (
            <ul className="divide-y divide-line">
              {h.sources.map((s) => (
                <li key={s.id} className="flex items-center gap-2 py-2 text-sm">
                  {s.copying ? <CircleCheck className="size-4 shrink-0 text-up" /> : <CirclePause className="size-4 shrink-0 text-ink-3" />}
                  <span className="min-w-0 flex-1 truncate font-semibold">{s.title}</span>
                  <span className="shrink-0 text-xs text-ink-3 tabular">{s.received_24h} posts · {s.last_post_at ? `last ${ago(s.last_post_at)}` : 'none yet'}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
        <Card className="py-1">
          <h3 className="pt-2 text-xs font-semibold text-ink-3 uppercase">Trading accounts</h3>
          <ul className="divide-y divide-line">
            {h.accounts.map((a) => (
              <li key={a.id} className="flex items-center gap-2 py-2 text-sm">
                <span className={clsx('size-2.5 shrink-0 rounded-full', a.connected ? 'bg-up' : 'bg-down')} aria-label={a.connected ? 'connected' : 'not connected'} />
                <span className="min-w-0 flex-1">
                  <span className="flex items-center gap-1.5 truncate font-semibold">{a.label} <Badge tone={KIND[a.kind][1]}>{KIND[a.kind][0]}</Badge></span>
                  {!a.connected && a.detail && <span className="block truncate text-xs text-down">{a.detail}</span>}
                </span>
                <span className="shrink-0 text-xs text-ink-3 tabular">{a.filled_24h} filled{a.failed_24h + a.no_answer_24h ? ` · ${a.failed_24h + a.no_answer_24h} failed` : ''}</span>
              </li>
            ))}
          </ul>
        </Card>
      </div>
    </section>
  )
}
