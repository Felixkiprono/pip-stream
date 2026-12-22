import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { ChevronDown } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router'
import { Page, Section } from '../../components/AppShell'
import { ActivityChart, BarList, Legend, PnlCurve } from '../../components/Charts'
import { Avatar, Badge, Card, Spinner } from '../../components/ui'
import { api } from '../../lib/api'
import { money } from '../../lib/format'
import { useTrading } from '../../lib/trading'
import type { Stats } from '../../lib/types'

const RANGES = [[7, '7 days'], [14, '14 days'], [30, '30 days']] as const
const tone = (v: number) => (v > 0 ? 'text-up' : v < 0 ? 'text-down' : 'text-ink-3')

/** Am I up or down, and which channel is doing it? The finer numbers are one tap down, under More numbers. */
export default function Results() {
  const t0 = useTrading().data
  // MetaTrader results and practice money are never added together
  const both = !!t0?.accounts.some((a) => a.kind !== 'practice')
  const [picked, setMoney] = useState<'live' | 'practice' | null>(null)
  const side = picked ?? (both && t0?.mode !== 'practice' ? 'live' : 'practice')
  const [days, setDays] = useState<number>(30)
  const q = useQuery({ queryKey: ['stats', days, side], enabled: !!t0, queryFn: () => api<Stats>(`stats?days=${days}&money=${side}`), refetchInterval: 30_000, placeholderData: (p) => p })
  if (!q.data) return <Page title="Results" back="/app"><Spinner /></Page>
  const { totals: t, curve, channels, series, symbols } = q.data
  const even = t.closed - t.wins - t.losses
  return (
    <Page title="Results" back="/app">
      {both && (
        <div className="grid grid-cols-2 gap-1 rounded-2xl bg-surface-2 p-1 text-sm font-semibold" role="radiogroup" aria-label="Which results">
          {([['live', 'MetaTrader'], ['practice', 'Practice']] as const).map(([k, l]) => (
            <button key={k} role="radio" aria-checked={side === k} onClick={() => setMoney(k)} className={clsx('min-h-11 rounded-xl', side === k ? 'bg-surface text-ink shadow-card' : 'text-ink-3')}>{l}</button>
          ))}
        </div>
      )}
      <Card>
        <span className="flex items-center gap-2 text-sm text-ink-3">Total profit or loss {side === 'practice' && <Badge tone="brand">Practice money</Badge>}</span>
        <span className={clsx('mt-0.5 block text-3xl font-bold tabular', tone(t.pnl))}>{t.closed ? money(t.pnl, '') : '—'}</span>
        {t.closed ? (
          <>
            <p className="mt-1 text-[15px] text-ink-2"><b className="text-up">{t.wins} won</b> · <b className="text-down">{t.losses} lost</b>{even > 0 && ` · ${even} even`}</p>
            {curve.length > 1 && <div className="mt-4"><PnlCurve points={curve} /></div>}
          </>
        ) : (
          <p className="mt-1 text-[15px] text-ink-2">Your result shows here once your first copied trade closes.</p>
        )}
      </Card>

      <Section title="By channel" action={
        <div className="flex rounded-xl bg-surface-2 p-0.5 text-xs font-semibold" role="radiogroup" aria-label="Period">
          {RANGES.map(([d, l]) => (
            <button key={d} role="radio" aria-checked={days === d} onClick={() => setDays(d)} className={clsx('rounded-lg px-2.5 py-1.5', days === d ? 'bg-surface text-ink shadow-sm' : 'text-ink-3')}>{l}</button>
          ))}
        </div>
      }>
        <Card className="py-1">
          {channels.length ? (
            <ul className="divide-y divide-line">
              {[...channels].sort((a, b) => b.pnl - a.pnl).map((c) => (
                <li key={c.id} className="flex items-center gap-3 py-3">
                  <Avatar title={c.title} size={36} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-semibold">{c.title}</span>
                    <span className="block text-sm text-ink-3">{c.trades} trade{c.trades === 1 ? '' : 's'}</span>
                  </span>
                  <span className={clsx('font-semibold tabular', tone(c.pnl))}>{money(c.pnl, '')}</span>
                </li>
              ))}
            </ul>
          ) : (
            <p className="py-6 text-center text-ink-3">You're not copying a channel yet. <Link to="/start/channels?from=app" className="font-semibold text-brand">Pick one</Link></p>
          )}
        </Card>
      </Section>

      <details className="group rounded-3xl border border-line bg-surface p-4">
        <summary className="flex cursor-pointer list-none items-center gap-2 font-semibold [&::-webkit-details-marker]:hidden">
          <span className="flex-1">More numbers</span>
          <ChevronDown className="size-5 text-ink-3 transition group-open:rotate-180" />
        </summary>
        <div className="mt-4 space-y-6">
          <dl className="grid grid-cols-2 gap-2 text-sm">
            {([
              ['Trades won', t.win_rate != null ? `${t.win_rate}%` : '—'],
              ['Copy speed', t.latency_ms != null ? `${(t.latency_ms / 1000).toFixed(1)} seconds` : '—'],
              ['Best trade', t.best != null ? money(t.best, '') : '—'],
              ['Worst trade', t.worst != null ? money(t.worst, '') : '—'],
            ] as const).map(([k, v]) => <div key={k} className="rounded-xl bg-surface-2 px-3 py-2"><dt className="text-ink-3">{k}</dt><dd className="font-bold tabular">{v}</dd></div>)}
          </dl>
          <div className="space-y-2">
            <p className="font-semibold">Each day, last {days} days</p>
            <ActivityChart series={series} />
            <Legend items={[['Signals', 'var(--brand)'], ['Other posts', 'var(--brand-soft)'], ['Trades', 'var(--up)']]} />
          </div>
          {symbols.length > 0 && (
            <div className="space-y-3">
              <p className="font-semibold">Most traded</p>
              <BarList rows={symbols.map((x) => ({ label: x.symbol, value: x.trades, tone: x.pnl < 0 ? 'down' : 'up', sub: `${x.trades} trade${x.trades === 1 ? '' : 's'}${x.pnl ? ` · ${money(x.pnl, '')}` : ''}` }))} />
            </div>
          )}
        </div>
      </details>
    </Page>
  )
}
