import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { useEffect } from 'react'
import { Link } from 'react-router'
import { ThemeButton } from '../components/Plan'
import { Logo, Spinner } from '../components/ui'
import { api } from '../lib/api'
import { SiteFooter } from './Legal'

type State = 'ok' | 'degraded' | 'down' | 'paused'
type StatusT = {
  overall: 'ok' | 'degraded' | 'down'
  components: { id: string; name: string; state: State }[]
  incidents: { component: string; severity: 'outage' | 'slow'; started_at: string; resolved_at: string | null }[]
  history_days: number
  checked_at: string
}

const LABEL: Record<State, [string, string]> = {
  ok: ['Working', 'bg-up'],
  degraded: ['Slower than usual', 'bg-warn'],
  down: ['Not working', 'bg-down'],
  paused: ['Paused for everyone', 'bg-warn'],
}

const HEADLINE = { ok: 'Everything is working', degraded: 'Some things are slower than usual', down: 'Something is not working' }

const when = (s: string) => new Date(s).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

function lasted(a: string, b: string | null) {
  const m = Math.max(1, Math.round(((b ? new Date(b).getTime() : Date.now()) - new Date(a).getTime()) / 60000))
  return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`
}

/** Public status page: is PipStream working right now, and what went wrong recently. */
export default function Status() {
  const q = useQuery({ queryKey: ['status'], queryFn: () => api<StatusT>('status'), refetchInterval: 60_000 })
  useEffect(() => {
    document.title = 'Status · PipStream'
    return () => { document.title = 'PipStream' }
  }, [])
  const s = q.data
  const names = Object.fromEntries((s?.components ?? []).map((c) => [c.id, c.name]))

  return (
    <div className="min-h-dvh bg-bg">
      <header className="sticky top-0 z-40 border-b border-line/60 bg-bg/80 backdrop-blur-xl safe-top">
        <div className="mx-auto flex h-16 max-w-3xl items-center justify-between gap-2 px-5">
          <Link to="/" state={{ site: true }} aria-label="PipStream home"><Logo size={26} /></Link>
          <ThemeButton />
        </div>
      </header>
      <main className="mx-auto max-w-3xl px-5 pt-10 pb-16">
        <h1 className="text-[32px] leading-tight font-bold tracking-tight md:text-[40px]">PipStream status</h1>
        {q.isLoading ? <Spinner /> : !s ? (
          <p className="mt-6 rounded-2xl bg-down/10 p-4 font-semibold text-down">We couldn't load the status. If this page doesn't load, PipStream may be down.</p>
        ) : (
          <>
            <div className={clsx('mt-6 rounded-3xl p-5 text-lg font-bold text-white', s.overall === 'ok' ? 'bg-up' : s.overall === 'down' ? 'bg-down' : 'bg-warn')}>
              {HEADLINE[s.overall]}
            </div>
            <ul className="mt-4 divide-y divide-line rounded-3xl border border-line bg-surface">
              {s.components.map((c) => (
                <li key={c.id} className="flex items-center justify-between gap-3 px-5 py-4">
                  <span className="font-semibold">{c.name}</span>
                  <span className="flex items-center gap-2 text-sm text-ink-2"><span className={clsx('size-2.5 rounded-full', LABEL[c.state][1])} />{LABEL[c.state][0]}</span>
                </li>
              ))}
            </ul>
            <p className="mt-2 text-sm text-ink-3">Checked {when(s.checked_at)}. Updates every minute.</p>

            <h2 className="mt-10 text-[19px] font-bold tracking-tight">Last {s.history_days} days</h2>
            {s.incidents.length === 0 ? (
              <p className="mt-2 text-ink-2">No problems.</p>
            ) : (
              <ul className="mt-3 space-y-2">
                {s.incidents.map((i, n) => (
                  <li key={n} className="rounded-2xl bg-surface-2 px-4 py-3 text-[15px]">
                    <span className="font-semibold">{names[i.component] ?? i.component}: {i.severity === 'outage' ? 'not working' : 'slower than usual'}</span>
                    <span className="block text-sm text-ink-3">
                      {when(i.started_at)} · {i.resolved_at ? `fixed after ${lasted(i.started_at, i.resolved_at)}` : `ongoing for ${lasted(i.started_at, null)}`}
                    </span>
                  </li>
                ))}
              </ul>
            )}
            <p className="mt-8 text-sm text-ink-3">This page covers PipStream itself. If only your own MetaTrader or Telegram is offline, the app shows it on your Home screen.</p>
          </>
        )}
      </main>
      <SiteFooter />
    </div>
  )
}
