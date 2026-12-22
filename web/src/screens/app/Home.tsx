import { useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { ArrowDownRight, ArrowUpRight, ChevronRight, Mail, Pause, Play, Radio, TriangleAlert, X } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Section } from '../../components/AppShell'
import { Problems } from '../../components/Problems'
import { BetaPill, CrownMark, ThemeButton } from '../../components/Plan'
import { Avatar, Badge, Card, Logo, Spinner } from '../../components/ui'
import { api, post } from '../../lib/api'
import { ago, money, price, toDate } from '../../lib/format'
import { useSession } from '../../lib/session'
import type { Home as HomeT, Position } from '../../lib/types'

export function stamp(iso: string): string {
  const d = toDate(iso)
  const today = new Date().toDateString() === d.toDateString()
  const time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
  return today ? time : `${d.toLocaleDateString([], { day: 'numeric', month: 'short' })} ${time}`
}

const hm = (iso: string) => toDate(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })

/** One trade in a list: what, how much, how it is doing. Prices, ticket and timing are on its own page. */
export function PositionRow({ p, action, showAccount, hideChannel }: { p: Position; action?: ReactNode; showAccount?: boolean; hideChannel?: boolean }) {
  const buy = p.side === 'buy'
  const closed = p.status === 'closed'
  const from = p.channel && !hideChannel ? ` · ${p.channel}` : ''
  return (
    <li className="flex items-center gap-2">
      <Link to={`/app/trades/${p.id}`} className="-mx-2 flex min-w-0 flex-1 items-center gap-3 rounded-2xl px-2 py-3 hover:bg-surface-2 active:bg-surface-2">
      <span className={clsx('grid size-10 shrink-0 place-items-center rounded-2xl', buy ? 'bg-up-soft text-up' : 'bg-down-soft text-down')}>
        {buy ? <ArrowUpRight className="size-5" /> : <ArrowDownRight className="size-5" />}
      </span>
      <span className="min-w-0 flex-1">
        <span className="flex flex-wrap items-center gap-x-2 font-semibold">
          {buy ? 'Buy' : 'Sell'} {p.symbol}
          <span className="text-sm font-medium text-ink-3 tabular">{p.volume} lots</span>
          {showAccount && p.account?.practice && <Badge>Practice</Badge>}
        </span>
        <span className="block text-sm text-ink-3 tabular">
          {closed && p.closed_at
            ? `Closed ${hm(p.closed_at)}${from}`
            : p.sl == null && p.tp == null ? `Opened ${hm(p.opened_at)}${from}`
            : [p.sl != null ? `Stop ${price(p.sl)}` : 'No stop loss', p.tp != null && `Target ${price(p.tp)}`].filter(Boolean).join(' · ')}
        </span>
      </span>
      <span className={clsx('shrink-0 text-right font-semibold tabular', p.profit == null ? 'text-ink-3' : p.profit >= 0 ? 'text-up' : 'text-down')}>{p.profit == null ? '—' : money(p.profit, '')}</span>
      </Link>
      {action}
    </li>
  )
}

export default function Home() {
  const { user } = useSession()
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['home'], queryFn: () => api<HomeT>('home'), refetchInterval: 30_000 })
  const [busy, setBusy] = useState(false)
  if (!q.data) return <Spinner />
  const h = q.data
  const copying = !h.paused && !h.global_pause
  const first = user?.name?.split(' ')[0]

  async function toggle() {
    setBusy(true)
    try {
      await post('pause', { on: !h.paused })
      await qc.invalidateQueries({ queryKey: ['home'] })
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="anim-rise space-y-5 px-4 md:px-0">
      <header className="page-bar flex items-center justify-between gap-2">
        <span className="flex items-center gap-2 md:hidden"><Link to="/" state={{ site: true }} aria-label="PipStream website"><Logo size={26} /></Link>{user?.beta && <BetaPill />}</span>
        <h1 className="hidden text-3xl font-bold tracking-tight md:block">Home</h1>
        <span className="flex items-center gap-1">
          <span className="flex items-center gap-1 text-sm text-ink-3"><span className="hidden md:inline">Hi{first ? `, ${first}` : ''}</span> <CrownMark plan={user?.plan} /></span>
          <span className="md:hidden"><ThemeButton /></span>
        </span>
      </header>

      {/* nothing to copy yet: the next step below says what to do instead */}
      {(h.onboarding.channels > 0 || h.global_pause) && <div className={clsx('rounded-3xl p-4 text-white shadow-card', copying ? 'bg-stream' : 'bg-ink-2')}>
        <div className="flex items-center gap-3">
          <span className={clsx('relative grid size-12 place-items-center rounded-full bg-white/15')}>
            <Radio className="size-6" />
            {copying && <span className="absolute top-1 right-1 size-2.5 rounded-full bg-[#5dffb7] ring-2 ring-white/40" />}
          </span>
          <span className="flex-1">
            <span className="block text-lg font-bold">{h.global_pause ? 'Paused by PipStream' : h.paused ? 'Copying is paused' : 'Copying is on'}</span>
            <span className="block text-sm opacity-85">
              {h.global_pause ? 'We paused all copying for safety. Open trades are untouched.' : h.paused ? 'New signals are skipped until you resume.' : `Watching ${h.onboarding.channels} channel${h.onboarding.channels === 1 ? '' : 's'}`}
            </span>
          </span>
        </div>
        {!h.global_pause && (
          <button onClick={toggle} disabled={busy} className="mt-4 flex h-11 w-full items-center justify-center gap-2 rounded-2xl bg-white/15 font-semibold active:bg-white/25 disabled:opacity-60">
            {h.paused ? <Play className="size-4" /> : <Pause className="size-4" />}
            {h.paused ? 'Resume copying' : 'Pause copying'}
          </button>
        )}
      </div>}

      <Problems />

      {user && user.email_verified === false && <ConfirmEmailNote email={user.email} />}

      <NextStep h={h} />

      <Link to="/app/results" className="flex items-center gap-3 rounded-3xl border border-line bg-surface p-4 shadow-card">
        <span className="min-w-0 flex-1">
          <span className="flex items-center gap-2 text-sm text-ink-3">Closed today {!h.onboarding.real_broker && <Badge>Practice money</Badge>}</span>
          <span className={clsx('mt-0.5 block text-3xl font-bold tabular', h.today.closed_profit > 0 ? 'text-up' : h.today.closed_profit < 0 ? 'text-down' : 'text-ink')}>{money(h.today.closed_profit, '')}</span>
          <span className="block text-sm text-ink-3">{h.today.opened ? `${h.today.opened} trade${h.today.opened === 1 ? '' : 's'} opened today` : 'No trades opened yet today'}</span>
        </span>
        <span className="flex shrink-0 items-center text-sm font-semibold text-brand">Results <ChevronRight className="size-4" /></span>
      </Link>

      <div className="space-y-4 lg:grid lg:grid-cols-2 lg:gap-5 lg:space-y-0">
        <Section title="Open trades" action={<Link to="/app/trades" className="text-sm font-semibold text-brand">All trades</Link>}>
          <Card className="py-1">
            {h.positions.length ? (
              <ul className="divide-y divide-line">{h.positions.slice(0, 5).map((p) => <PositionRow key={p.id} p={p} />)}</ul>
            ) : (
              <p className="py-6 text-center text-ink-3">No open trades right now.</p>
            )}
            {h.positions.length > 5 && <Link to="/app/trades" className="block border-t border-line py-3 text-center text-sm font-semibold text-brand">See the other {h.positions.length - 5}</Link>}
          </Card>
        </Section>
        <Section title="Latest signals">
          <Card className="py-1">
            {h.signals.length ? (
              <ul className="divide-y divide-line">
                {h.signals.slice(0, 4).map((s) => (
                  <li key={s.id}>
                    <Link to={`/app/signals/${s.id}`} className="-mx-2 flex items-center gap-3 rounded-2xl px-2 py-3 hover:bg-surface-2 active:bg-surface-2">
                      <Avatar title={s.channel ?? '?'} size={36} />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-[15px] font-semibold">{signalTitle(s)}</span>
                        <span className="block truncate text-sm text-ink-3">{s.channel}</span>
                      </span>
                      <span className="shrink-0 text-xs text-ink-3">{ago(s.at)}</span>
                    </Link>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="py-6 text-center text-ink-3">Waiting for your channels to post.</p>
            )}
          </Card>
        </Section>
      </div>
    </div>
  )
}

/** "Buy XAUUSD" for a new trade; follow-ups keep their short summary ("Close 50%"). */
const signalTitle = (s: HomeT['signals'][number]) =>
  s.kind === 'open' && s.side ? `${s.side === 'buy' ? 'Buy' : 'Sell'} ${s.symbol}` : s.summary || s.kind

/** The one thing to do next, never a stack of cards: finish setup, then connect MetaTrader. */
function NextStep({ h }: { h: HomeT }) {
  const KEY = 'ps.next.hidden'
  const [hidden, setHidden] = useState(() => { try { return localStorage.getItem(KEY) === '1' } catch { return false } })
  const st = h.onboarding.steps
  if (!h.onboarding.complete) {
    return (
      <Link to={!st.telegram ? '/start/telegram' : !st.channels ? '/start/channels' : '/start/style'} className="flex items-center gap-3 rounded-3xl bg-warn-soft p-4 text-warn">
        <TriangleAlert className="size-5 shrink-0" />
        <span className="flex-1">
          <span className="block font-semibold">{!st.telegram ? 'Connect your Telegram' : !st.channels ? 'Pick a channel to copy' : 'Choose your trade size'}</span>
          <span className="block text-sm">Finish setting up to start copying.</span>
        </span>
        <ChevronRight className="size-5" />
      </Link>
    )
  }
  if (h.onboarding.real_broker || hidden) return null
  return (
    <div className="rounded-3xl border border-brand/30 bg-brand-soft p-4">
      <div className="flex items-start gap-3">
        <span className="min-w-0 flex-1">
          <span className="block font-bold">You're on practice money</span>
          <span className="mt-0.5 block text-[15px] text-ink-2">Watch how your channels do. When you're ready, connect MetaTrader. A free demo account is the best place to start.</span>
        </span>
        <button aria-label="Hide" className="-m-1 grid size-8 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-surface"
          onClick={() => { setHidden(true); try { localStorage.setItem(KEY, '1') } catch {} }}>
          <X className="size-4" />
        </button>
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-x-5 gap-y-2">
        <Link to="/app/brokers" className="inline-flex h-11 items-center rounded-2xl bg-brand px-5 font-semibold text-brand-ink">Connect MetaTrader</Link>
        <Link to="/app/guide" className="text-sm font-semibold text-brand">Watch the 1-minute guide</Link>
      </div>
    </div>
  )
}

/** Until the sign-up email is confirmed: one line and a Resend button. */
function ConfirmEmailNote({ email }: { email: string }) {
  const [state, setState] = useState<'idle' | 'busy' | 'sent' | string>('idle')
  return (
    <div className="flex items-start gap-3 rounded-3xl border border-line bg-surface p-4 text-sm">
      <Mail className="mt-0.5 size-5 shrink-0 text-brand" />
      <span className="flex-1 text-ink-2">
        <b className="text-ink">Confirm your email.</b> We sent a link to {email} so alerts and security notices reach you.{' '}
        {state === 'sent' ? <span className="font-semibold text-up">Sent again. Check spam too.</span> : (
          <button
            className="font-semibold text-brand underline"
            disabled={state === 'busy'}
            onClick={async () => {
              setState('busy')
              try {
                await post('security/email/verify')
                setState('sent')
              } catch (e) {
                setState((e as Error).message)
              }
            }}
          >
            Resend
          </button>
        )}
        {state !== 'idle' && state !== 'busy' && state !== 'sent' && <span className="block text-down">{state}</span>}
      </span>
    </div>
  )
}
