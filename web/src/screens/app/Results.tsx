import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { useState } from 'react'
import { Link } from 'react-router'
import { Page, Section } from '../../components/AppShell'
import { PnlCurve } from '../../components/Charts'
import { Avatar, Badge, Card, Spinner } from '../../components/ui'
import { api } from '../../lib/api'
import { money } from '../../lib/format'
import { useSession } from '../../lib/session'
import type { Stats } from '../../lib/types'

const RANGES = [[7, '7 days'], [14, '14 days'], [30, '30 days']] as const
const tone = (v: number) => (v > 0 ? 'text-up' : v < 0 ? 'text-down' : 'text-ink-3')

/** Am I up or down, and which channel is doing it? Speeds and post counts belong in admin. */
export default function Results() {
  const { user } = useSession()
  const [days, setDays] = useState<number>(30)
  const q = useQuery({ queryKey: ['stats', days], queryFn: () => api<Stats>(`stats?days=${days}`), refetchInterval: 30_000, placeholderData: (p) => p })
  if (!q.data) return <Page title="Results" back="/app"><Spinner /></Page>
  const { totals: t, curve, channels } = q.data
  const even = t.closed - t.wins - t.losses
  return (
    <Page title="Results" back="/app">
      <Card>
        <span className="flex items-center gap-2 text-sm text-ink-3">Total profit or loss {!user?.onboarding.real_broker && <Badge>Practice money</Badge>}</span>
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
    </Page>
  )
}
