import { useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { ArrowDownRight, ArrowUpRight, ChevronRight, FlaskConical, Mail, Pause, Play, Radio, TriangleAlert, X } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Section } from '../../components/AppShell'
import { HealthPanel } from '../../components/HealthPanel'
import { InstallCard } from '../../components/Install'
import { BetaPill, CrownMark, PlanCard, ThemeButton } from '../../components/Plan'
import { Insights } from './Insights'
import { openFeedback } from '../../components/Feedback'
import { Avatar, Badge, Card, Logo, Spinner } from '../../components/ui'
import { api, post } from '../../lib/api'
import { ago, money, price, toDate } from '../../lib/format'
import { useSession } from '../../lib/session'
import type { Home as HomeT, Position } from '../../lib/types'

/** When it filled, where, the broker's ticket and how fast the terminal answered. */
function TradeMeta({ p }: { p: Position }) {
  const at = p.filled_at ?? p.opened_at
  return (
    <span className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-3 tabular">
      {p.account?.practice ? <Badge>Practice</Badge> : <Badge tone="brand">{p.account?.label ?? 'Broker'}</Badge>}
      <span>{stamp(at)}</span>
      {!p.account?.practice && <span>#{p.ticket}</span>}
      {p.latency_ms != null && <span>{p.latency_ms < 1000 ? `${p.latency_ms} ms` : `${(p.latency_ms / 1000).toFixed(1)} s`} from post</span>}
      {p.status === 'closed' && p.closed_at && <span>closed {stamp(p.closed_at)}{p.close_price != null && ` @ ${price(p.close_price)}`}</span>}
    </span>
  )
}

export function stamp(iso: string): string {
  const d = toDate(iso)
  const today = new Date().toDateString() === d.toDateString()
  const time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })
  return today ? time : `${d.toLocaleDateString([], { day: 'numeric', month: 'short' })} ${time}`
}

export function PositionRow({ p, action }: { p: Position; action?: ReactNode }) {
  const buy = p.side === 'buy'
  return (
    <li className="flex items-center gap-2">
      <Link to={`/app/trades/${p.id}`} className="-mx-2 flex min-w-0 flex-1 items-center gap-3 rounded-2xl px-2 py-3 hover:bg-surface-2 active:bg-surface-2">
      <span className={clsx('grid size-10 shrink-0 place-items-center rounded-2xl', buy ? 'bg-up-soft text-up' : 'bg-down-soft text-down')}>
        {buy ? <ArrowUpRight className="size-5" /> : <ArrowDownRight className="size-5" />}
      </span>
      <span className="min-w-0 flex-1">
        <span className="flex items-center gap-2 font-semibold">
          {p.symbol}
          <span className={clsx('text-xs font-bold uppercase', buy ? 'text-up' : 'text-down')}>{p.side}</span>
          <span className="text-sm font-medium text-ink-3 tabular">{p.volume}</span>
        </span>
        <span className="block truncate text-sm text-ink-3 tabular">
          @ {price(p.open_price)}
          {p.sl != null && ` · SL ${price(p.sl)}`}
          {p.tp != null && ` · TP ${price(p.tp)}`}
        </span>
        {p.account && <TradeMeta p={p} />}
      </span>
      <span className="text-right">
        <span className={clsx('block font-semibold tabular', (p.profit ?? 0) >= 0 ? 'text-up' : 'text-down')}>{p.profit == null ? '—' : money(p.profit, '')}</span>
        <span className="block text-xs text-ink-3">{p.channel}</span>
      </span>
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
          <span className="flex items-center gap-1 text-sm text-ink-3">Hi{first ? `, ${first}` : ''} <CrownMark plan={user?.plan} /></span>
          <span className="md:hidden"><ThemeButton /></span>
        </span>
      </header>

      {user?.beta && <BetaNote />}
      {user && user.email_verified === false && <ConfirmEmailNote email={user.email} />}

      <div className={clsx('rounded-3xl p-4 text-white shadow-card', copying ? 'bg-stream' : 'bg-ink-2')}>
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
      </div>

      {!h.onboarding.complete && (
        <Link to={!h.onboarding.steps.telegram ? '/start/telegram' : !h.onboarding.steps.channels ? '/start/channels' : '/start/style'} className="flex items-center gap-3 rounded-3xl bg-warn-soft p-4 text-warn">
          <TriangleAlert className="size-5 shrink-0" />
          <span className="flex-1 font-semibold">Finish setting up to start copying</span>
          <ChevronRight className="size-5" />
        </Link>
      )}

      {!h.onboarding.real_broker && <SandboxWelcome />}

      <GuideCard fresh={!h.onboarding.complete || !h.onboarding.real_broker} />

      <HealthPanel />

      <h2 className="px-1 pt-1 text-sm font-semibold tracking-wide text-ink-3 uppercase">Trading results</h2>
      <div className="grid grid-cols-3 gap-2.5">
        {[
          ['Opened today', String(h.today.opened)],
          ['Closed P/L', money(h.today.closed_profit, '')],
          ['Failed', String(h.today.failed)],
        ].map(([l, v]) => (
          <Card key={l} className="p-3">
            <span className="block text-xs text-ink-3">{l}</span>
            <span className="mt-1 block text-lg font-bold tabular">{v}</span>
          </Card>
        ))}
      </div>

      <Insights channels={h.onboarding.channels} />

      {/* Two balanced columns on wide screens: trades, then plan and next step, beside the signals feed.
          Phones get one column in reading order: trades, signals, next step, plan. */}
      <div className="space-y-4 lg:grid lg:grid-cols-2 lg:grid-rows-[auto_1fr] lg:gap-5 lg:space-y-0">
        <div className="min-w-0 lg:col-start-1 lg:row-start-1">
          <Section title="Open trades" action={<Link to="/app/trades" className="text-sm font-semibold text-brand">All trades</Link>}>
            <Card className="py-1">
              {h.positions.length ? (
                <ul className="divide-y divide-line">{h.positions.map((p) => <PositionRow key={p.id} p={p} />)}</ul>
              ) : (
                <p className="py-6 text-center text-ink-3">No open trades. They appear here the second a signal is copied.</p>
              )}
            </Card>
          </Section>
        </div>
        <div className="min-w-0 lg:col-start-2 lg:row-span-2 lg:row-start-1">
          <Section title="Latest signals">
            <Card className="py-1">
              {h.signals.length ? (
                <ul className="divide-y divide-line">
                  {h.signals.map((s) => (
                    <li key={s.id}>
                      <Link to={`/app/signals/${s.id}`} className="-mx-2 flex items-center gap-3 rounded-2xl px-2 py-3 hover:bg-surface-2 active:bg-surface-2">
                      <Avatar title={s.channel ?? '?'} size={36} />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-[15px] font-semibold">{s.summary || s.kind}</span>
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
        <div className="min-w-0 space-y-4 lg:col-start-1 lg:row-start-2">
          {!h.onboarding.real_broker && (
            <Link to="/app/brokers" className="flex items-center gap-3 rounded-3xl border border-line bg-surface p-4">
              <Badge tone="brand">Practice</Badge>
              <span className="flex-1 text-[15px]">Trades go to practice money. Next, try a MetaTrader <b>demo</b> account. Going live is up to you, whenever you're comfortable.</span>
              <ChevronRight className="size-5 text-ink-3" />
            </Link>
          )}
          <PlanCard plan={user?.plan} />
        </div>
      </div>
      <InstallCard />
    </div>
  )
}

/** First-time users: the Sandbox, so they can see how PipStream reads signals before anything is at stake.
 *  Shown until they connect a real-money account or hide it; slimmer once they've decoded a signal there. */
function SandboxWelcome() {
  const read = (k: string) => { try { return localStorage.getItem(k) === '1' } catch { return false } }
  const [hidden, setHidden] = useState(() => read('ps.sandbox.hidden'))
  const tried = read('ps.sandbox.tried')
  if (hidden) return null
  const hide = (
    <button aria-label="Hide sandbox card" className="-m-1 grid size-8 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-surface"
      onClick={() => { setHidden(true); try { localStorage.setItem('ps.sandbox.hidden', '1') } catch {} }}>
      <X className="size-4" />
    </button>
  )
  if (tried) {
    return (
      <div className="flex items-center gap-3 rounded-3xl border border-line bg-surface p-3 text-[15px]">
        <span className="grid size-9 place-items-center rounded-full bg-brand-soft text-brand"><FlaskConical className="size-4" /></span>
        <Link to="/app/sandbox" className="flex-1 font-semibold">Keep practising in the Sandbox</Link>
        {hide}
      </div>
    )
  }
  return (
    <div className="rounded-3xl border border-brand/30 bg-brand-soft p-4">
      <div className="flex items-start gap-3">
        <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-brand text-brand-ink"><FlaskConical className="size-5" /></span>
        <div className="min-w-0 flex-1">
          <div className="text-lg font-bold">New here? Start in the Sandbox</div>
          <p className="mt-0.5 text-[15px] text-ink-2">Paste any signal and see exactly how PipStream reads it, or post signals in a Telegram channel of your own and copy them to a practice or demo account. <b className="text-ink">No real money, nothing is traded.</b></p>
        </div>
        {hide}
      </div>
      <Link to="/app/sandbox" className="mt-3 flex h-11 w-full items-center justify-center gap-2 rounded-2xl bg-brand font-semibold text-brand-ink">
        Try a signal <ChevronRight className="size-4" />
      </Link>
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

/** Beta notice; can be hidden on this device. */
function BetaNote() {
  const [hidden, setHidden] = useState(() => {
    try {
      return localStorage.getItem('ps.beta.hidden') === '1'
    } catch {
      return false
    }
  })
  if (hidden) return null
  return (
    <div className="flex items-start gap-3 rounded-3xl border border-warn/30 bg-warn-soft p-4 text-sm">
      <FlaskConical className="mt-0.5 size-5 shrink-0 text-warn" />
      <span className="flex-1 text-ink-2">
        <b className="text-warn">PipStream is in beta.</b> Signals are copied to your Practice account by default, and things may change as we improve. <button className="font-semibold text-brand underline" onClick={() => openFeedback()}>Tell us what you think.</button>
      </span>
      <button
        aria-label="Hide beta notice"
        className="-m-1 grid size-8 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-surface"
        onClick={() => {
          setHidden(true)
          try {
            localStorage.setItem('ps.beta.hidden', '1')
          } catch {}
        }}
      >
        <X className="size-4" />
      </button>
    </div>
  )
}

/** The setup guide: a big card while someone is still setting up or testing, then a slim link. */
function GuideCard({ fresh }: { fresh: boolean }) {
  if (!fresh) {
    return (
      <Link to="/app/guide" className="flex items-center gap-3 rounded-3xl border border-line bg-surface p-3 text-[15px]">
        <span className="grid size-9 place-items-center rounded-full bg-brand-soft text-brand"><Play className="ml-0.5 size-4" fill="currentColor" /></span>
        <span className="flex-1 font-semibold">Setup guide and test signals</span>
        <ChevronRight className="size-5 text-ink-3" />
      </Link>
    )
  }
  return (
    <Link to="/app/guide" className="flex items-center gap-4 overflow-hidden rounded-3xl border border-brand/30 bg-brand-soft p-4">
      <span className="anim-pulse grid size-14 shrink-0 place-items-center rounded-full bg-brand text-white shadow-card">
        <Play className="ml-1 size-6" fill="currentColor" />
      </span>
      <span className="min-w-0 flex-1">
        <span className="block font-bold text-ink">Watch the 1-minute setup guide</span>
        <span className="block text-sm text-ink-2">Connect Telegram and MetaTrader 5, set your copy settings, then test signals in your own private channel.</span>
      </span>
      <ChevronRight className="size-5 shrink-0 text-brand" />
    </Link>
  )
}
