import { useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { Award, Banknote, CalendarClock, ChevronLeft, ChevronRight, CircleX, Clock, Eye, EyeOff, Globe, Layers, LogOut, Repeat, Search, Send, Server, TrendingDown, UserMinus, UserPlus, Users, Wallet } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router'
import { BarList, DualArea, Donut } from '../../components/Charts'
import { Badge, Card, ErrorNote, Spinner } from '../../components/ui'
import { ApiError, api, put } from '../../lib/api'
import { ago, price, toDate } from '../../lib/format'
import { H } from './Admin'
import { A } from '../../lib/admin'

export const CONNECTOR: Record<string, string> = {
  paper: 'Practice', metaapi: 'MetaTrader (hosted)', ea_bridge: 'MetaTrader EA', mt5_bridge: 'MT5 bridge', deriv_options: 'Deriv',
}
const conn = (c: string) => CONNECTOR[c] ?? c

type Money = { currency: string; n: number; cents: number; payers?: number }
type Insights = {
  days: number
  funnel: { key: string; label: string; n: number }[]
  people: Record<'customers' | 'new' | 'seen_1d' | 'seen_7d' | 'seen_30d' | 'traders_1d' | 'traders_7d' | 'traders_window' | 'suspended' | 'paused' | 'admins', number>
  series: { t: string; signups: number; traders: number; fills: number; failed: number; signals: number }[]
  window: { fills: number; failed: number; users: number; p50: number | null; parsed: number; rejected: number }
  plans: { plan: string; name: string; status: string; n: number }[]
  revenue: { window: Money[]; all_time: Money[]; paying_now: Money[] }
  founding: { slots: number; taken: number; members: { id: string; name: string | null; email: string; number: number; joined: string; last_seen: string | null; fills: number }[] }
  brokers: { connector: string; accounts: number; enabled: number; owners: number }[]
  modes: { mode: string; rules: number; users: number }[]
  failures: { reason: string; n: number; users: number; last: string }[]
  by_connector: { connector: string; fills: number; failed: number }[]
  top_customers: { id: string; email: string; name: string | null; fills: number; failed: number; profit: number | null; last: string }[]
  top_channels: { id: string; title: string; active: boolean; followers: number }[]
}

export function Panel({ title, action, children, className }: { title: ReactNode; action?: ReactNode; children: ReactNode; className?: string }) {
  return (
    <section className={clsx('min-w-0 rounded-[22px] border border-line bg-surface p-4 shadow-[var(--shadow)] md:p-5', className)}>
      <header className="mb-3 flex items-center justify-between gap-3">
        <h2 className="text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{title}</h2>
        {action}
      </header>
      {children}
    </section>
  )
}

export function Stat({ icon: Icon, label, value, foot, color }: { icon: typeof Users; label: ReactNode; value: ReactNode; foot?: ReactNode; color: string }) {
  return (
    <div className="min-w-0 rounded-[22px] border border-line bg-surface p-3.5 shadow-[var(--shadow)] sm:p-4">
      <span className="flex items-center gap-2 text-[12px] font-medium text-ink-2 sm:text-[13px]">
        <span className="grid size-7 place-items-center rounded-lg" style={{ background: `color-mix(in oklab, ${color} 16%, transparent)`, color }}><Icon className="size-4" /></span>
        {label}
      </span>
      <div className="mt-3 text-[26px] leading-none font-bold tracking-tight tabular sm:text-[30px]">{value}</div>
      {foot && <p className="mt-2 text-xs text-ink-3">{foot}</p>}
    </div>
  )
}

const amount = (m: Money[]) => (m.length ? m.map((r) => `${(r.cents / 100).toLocaleString()} ${r.currency}`).join(' · ') : '0')
const RANGES: [number, string][] = [[7, '7d'], [30, '30d'], [90, '90d']]
const PLAN_COLOR: Record<string, string> = { trial: 'var(--ink-3)', pro: 'var(--brand)', lifetime: 'var(--warn)', none: 'var(--line)' }

export function Forbidden({ e }: { e: unknown }) {
  return <ErrorNote>{e instanceof ApiError && e.status === 403 ? 'Only the superadmin can see this page.' : 'Could not load this page.'}</ErrorNote>
}

/** Superadmin: the whole business at a glance. */
export default function AdminInsights() {
  const [days, setDays] = useState(30)
  const q = useQuery({ queryKey: ['admin', 'insights', days], queryFn: () => api<Insights>(`admin/insights?days=${days}`), refetchInterval: 30000 })
  if (q.error) return <><H>Insights</H><Forbidden e={q.error} /></>
  if (!q.data) return <Spinner />
  const d = q.data
  const p = d.people
  const top = Math.max(1, d.funnel[0]?.n ?? 0)
  const plans = Object.values(d.plans.reduce<Record<string, { label: string; value: number; color: string }>>((a, r) => {
    a[r.plan] ??= { label: r.name, value: 0, color: PLAN_COLOR[r.plan] ?? 'var(--violet)' }
    a[r.plan].value += r.n
    return a
  }, {}))
  const fillRate = d.window.fills + d.window.failed ? Math.round((100 * d.window.fills) / (d.window.fills + d.window.failed)) : null
  const label = (t: string) => toDate(t).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })

  return (
    <div className="space-y-4 md:space-y-5">
      <div className="flex flex-wrap items-center gap-3">
        <div className="min-w-0 flex-1">
          <h1 className="text-2xl font-bold tracking-tight md:text-[28px]">Insights</h1>
          <p className="mt-1 text-sm text-ink-2">Every customer, what they connected and what they copy. Superadmin only.</p>
        </div>
        <div className="flex rounded-xl border border-line bg-surface p-1 text-sm font-semibold" role="radiogroup" aria-label="Period">
          {RANGES.map(([n, l]) => (
            <button key={n} role="radio" aria-checked={days === n} onClick={() => setDays(n)} className={clsx('rounded-lg px-3 py-1.5', days === n ? 'bg-ink text-bg' : 'text-ink-3 hover:text-ink')}>{l}</button>
          ))}
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
        <Stat icon={Users} label="Customers" value={p.customers} color="var(--brand)" foot={`+${p.new} in ${days}d · ${p.suspended} suspended · ${p.paused} paused`} />
        <Stat icon={Eye} label="Active (seen 7d)" value={p.seen_7d} color="var(--violet)" foot={`${p.seen_1d} today · ${p.seen_30d} in 30 days`} />
        <Stat icon={Send} label={`Fills (${days}d)`} value={d.window.fills} color="var(--up)" foot={`${d.window.failed} failed${fillRate != null ? ` · ${fillRate}% filled` : ''} · ${p.traders_window} customers traded`} />
        <Stat icon={Banknote} label={<Link to={`${A}/revenue`} className="hover:text-brand">{`Revenue (${days}d)`}</Link>} value={<span className="text-xl sm:text-2xl">{amount(d.revenue.window)}</span>} color="var(--warn)" foot={`All time ${amount(d.revenue.all_time)}`} />
      </div>

      <div className="grid gap-4 xl:grid-cols-[1.4fr_1fr]">
        <Panel title="How far customers got">
          <ul className="space-y-3">
            {d.funnel.map((f, i) => (
              <li key={f.key}>
                <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
                  <span className="font-semibold">{f.label}</span>
                  <span className="text-xs text-ink-3 tabular"><b className="text-sm text-ink">{f.n}</b>{i > 0 && ` · ${Math.round((100 * f.n) / top)}%`}</span>
                </div>
                <div className="h-2.5 overflow-hidden rounded-full bg-surface-2">
                  <div className="h-full rounded-full bg-brand" style={{ width: `${Math.max(f.n ? 2 : 0, (100 * f.n) / top)}%`, opacity: 1 - i * 0.1 }} />
                </div>
              </li>
            ))}
          </ul>
          <p className="mt-3 text-xs text-ink-3">Customers only (admins left out). Broker means a real account, not Practice.</p>
        </Panel>
        <Panel title="Plans">
          <Donut parts={plans} center={String(p.customers)} sub="customers" />
          <div className="mt-4 space-y-1 text-sm">
            {d.plans.map((r) => (
              <div key={`${r.plan}-${r.status}`} className="flex justify-between gap-3"><span className="text-ink-2">{r.name} <span className="text-ink-3">· {r.status}</span></span><b className="tabular">{r.n}</b></div>
            ))}
            <div className="flex justify-between gap-3 border-t border-line pt-2"><span className="text-ink-2">Paying now</span><b className="tabular">{d.revenue.paying_now.reduce((a, r) => a + r.n, 0)} · {amount(d.revenue.paying_now)}/mo</b></div>
          </div>
        </Panel>
      </div>

      <Panel title="Every day" action={<span className="flex gap-3 text-xs text-ink-3"><span className="flex items-center gap-1.5"><span className="size-2 rounded-full bg-up" />Fills</span><span className="flex items-center gap-1.5"><span className="size-2 rounded-full bg-warn" />Customers who traded</span></span>}>
        <DualArea data={d.series.map((s) => ({ t: s.t, a: s.fills, b: s.traders }))} a="var(--up)" b="var(--warn)" labelOf={label} />
        <p className="mt-2 text-xs text-ink-3">{d.series.reduce((a, s) => a + s.signups, 0)} sign-ups · {d.window.parsed} signals parsed, {d.window.rejected} posts ignored · copy speed p50 {d.window.p50 ?? '—'} ms</p>
      </Panel>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel title={`Top customers (${days}d)`} action={<Link to={`${A}/activity`} className="text-xs font-semibold text-brand">All activity</Link>}>
          {!d.top_customers.length ? <p className="text-sm text-ink-3">No copying in this period.</p> : (
            <ul className="divide-y divide-line">
              {d.top_customers.map((u) => (
                <li key={u.id}>
                  <Link to={`${A}/users/${u.id}`} className="flex items-center gap-3 py-2 text-sm hover:text-brand">
                    <span className="min-w-0 flex-1 truncate font-semibold">{u.email}</span>
                    <span className="text-xs text-ink-3 tabular">{u.fills} fills{u.failed ? ` · ${u.failed} failed` : ''}</span>
                    {u.profit != null && <span className={clsx('w-20 text-right text-xs font-semibold tabular', u.profit >= 0 ? 'text-up' : 'text-down')}>{u.profit >= 0 ? '+' : ''}{u.profit}</span>}
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </Panel>
        <Panel title={`Why copies failed (${days}d)`}>
          {!d.failures.length ? <p className="text-sm text-ink-3">Nothing failed in this period.</p> : (
            <ul className="space-y-2">
              {d.failures.map((f) => (
                <li key={f.reason} className="flex items-start gap-2 text-sm">
                  <CircleX className="mt-0.5 size-4 shrink-0 text-down" />
                  <span className="min-w-0 flex-1 break-words">{f.reason}<span className="block text-xs text-ink-3">{f.users} customer{f.users === 1 ? '' : 's'} · last {ago(f.last)}</span></span>
                  <b className="tabular">{f.n}</b>
                </li>
              ))}
            </ul>
          )}
          {d.by_connector.length > 0 && (
            <div className="mt-4 border-t border-line pt-3 text-sm">
              {d.by_connector.map((c) => (
                <div key={c.connector} className="flex justify-between gap-3"><span className="text-ink-2">{conn(c.connector)}</span><span className="tabular">{c.fills} filled · <span className={c.failed ? 'text-down' : ''}>{c.failed} failed</span></span></div>
              ))}
            </div>
          )}
        </Panel>
      </div>

      <div className="grid gap-4 lg:grid-cols-3">
        <Panel title="Broker accounts" action={<Link to={`${A}/brokers`} className="text-xs font-semibold text-brand">All accounts</Link>}>
          <BarList rows={d.brokers.map((b) => ({ label: conn(b.connector), value: b.accounts, sub: `${b.accounts} account${b.accounts === 1 ? '' : 's'} · ${b.owners} customer${b.owners === 1 ? '' : 's'}${b.enabled < b.accounts ? ` · ${b.accounts - b.enabled} off` : ''}` }))} />
        </Panel>
        <Panel title="Copy rules switched on">
          <BarList rows={['live', 'paper', 'shadow'].map((m) => {
            const r = d.modes.find((x) => x.mode === m)
            return { label: m === 'live' ? 'Live (real money)' : m === 'paper' ? 'Practice' : 'Watch only', value: r?.rules ?? 0, sub: `${r?.rules ?? 0} rules · ${r?.users ?? 0} customers`, tone: m === 'live' ? 'up' as const : 'brand' as const }
          })} />
        </Panel>
        <Panel title="Most followed channels" action={<Link to={`${A}/channels`} className="text-xs font-semibold text-brand">Channels</Link>}>
          <BarList rows={d.top_channels.map((c) => ({ label: c.title + (c.active ? '' : ' (off)'), value: c.followers, sub: `${c.followers} following` }))} />
        </Panel>
      </div>

      <Panel title={<span className="flex items-center gap-1.5"><Award className="size-4" /> Founding members · {d.founding.taken} of {d.founding.slots}</span>}>
        {!d.founding.members.length ? <p className="text-sm text-ink-3">No founding members yet.</p> : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[520px] text-left text-sm">
              <thead className="text-ink-3"><tr className="border-b border-line">{['#', 'Customer', 'Joined', 'Last seen', 'Fills'].map((h) => <th key={h} className="py-2 pr-3 font-semibold">{h}</th>)}</tr></thead>
              <tbody className="divide-y divide-line">
                {d.founding.members.map((m) => (
                  <tr key={m.id}>
                    <td className="py-2 pr-3 tabular">{m.number}</td>
                    <td className="py-2 pr-3"><Link to={`${A}/users/${m.id}`} className="font-semibold hover:text-brand">{m.name || m.email}</Link><span className="block text-xs text-ink-3">{m.email}</span></td>
                    <td className="py-2 pr-3 text-ink-3">{ago(m.joined)}</td>
                    <td className="py-2 pr-3 text-ink-3">{m.last_seen ? ago(m.last_seen) : 'not yet'}</td>
                    <td className="py-2 pr-3 tabular">{m.fills}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Panel>
      <p className="text-xs text-ink-3">{p.admins} staff accounts · “Active” counts customers who opened the app; it started being recorded with this release.</p>
    </div>
  )
}

/* ------------------------------------------------------------------ revenue */

type Person = { id: string; email: string | null; name: string | null }
type Revenue = {
  days: number
  currency: string
  series: { t: string; cents: number; mrr: number; payers: number }[]
  now: { mrr: number; paying: number; arpu: number; by_currency: { currency: string; n: number; cents: number }[] }
  window: { cents: number; new_payers: number; renewals: number; paying_at_start: number; churned: number; churn_rate: number | null; lapsed: number; failed_payments: number; failed_payers: number }
  lifetime: number
  trialing: number
  upcoming: (Person & { plan: string; cents: number; currency: string; ends: string })[]
  lapsed: (Person & { plan: string; ended: string })[]
  failed: (Person & { at: string })[]
}

function PeopleList<T extends Person>({ rows, empty, right }: { rows: T[]; empty: string; right: (r: T) => ReactNode }) {
  if (!rows.length) return <p className="text-sm text-ink-3">{empty}</p>
  return (
    <ul className="divide-y divide-line">
      {rows.map((r, i) => (
        <li key={`${r.id}-${i}`}>
          <Link to={`${A}/users/${r.id}`} className="flex items-center gap-3 py-2 text-sm hover:text-brand">
            <span className="min-w-0 flex-1 truncate font-semibold">{r.email ?? r.name ?? r.id}</span>
            <span className="shrink-0 text-xs text-ink-3 tabular">{right(r)}</span>
          </Link>
        </li>
      ))}
    </ul>
  )
}

export function AdminRevenue() {
  const [days, setDays] = useState(30)
  const q = useQuery({ queryKey: ['admin', 'revenue', days], queryFn: () => api<Revenue>(`admin/revenue?days=${days}`), refetchInterval: 60000 })
  if (q.error) return <><H>Revenue</H><Forbidden e={q.error} /></>
  if (!q.data) return <Spinner />
  const d = q.data
  const w = d.window
  const money = (cents: number, cur = d.currency) => `${(cents / 100).toLocaleString()} ${cur}`
  const label = (t: string) => toDate(t).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
  const others = d.now.by_currency.filter((c) => c.currency !== d.currency)

  return (
    <div className="space-y-4 md:space-y-5">
      <div className="flex flex-wrap items-center gap-3">
        <div className="min-w-0 flex-1">
          <h1 className="text-2xl font-bold tracking-tight md:text-[28px]">Revenue</h1>
          <p className="mt-1 text-sm text-ink-2">Monthly revenue, who renewed, who left and who pays next. Superadmin only.</p>
        </div>
        <div className="flex rounded-xl border border-line bg-surface p-1 text-sm font-semibold" role="radiogroup" aria-label="Period">
          {RANGES.map(([n, l]) => (
            <button key={n} role="radio" aria-checked={days === n} onClick={() => setDays(n)} className={clsx('rounded-lg px-3 py-1.5', days === n ? 'bg-ink text-bg' : 'text-ink-3 hover:text-ink')}>{l}</button>
          ))}
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
        <Stat icon={Wallet} label="MRR now" value={<span className="text-xl sm:text-2xl">{money(d.now.mrr)}</span>} color="var(--warn)"
          foot={`${d.now.paying} paying · ${money(d.now.arpu)} each${others.length ? ` · +${others.map((c) => money(c.cents, c.currency)).join(', ')}` : ''}`} />
        <Stat icon={Banknote} label={`Collected (${days}d)`} value={<span className="text-xl sm:text-2xl">{money(w.cents)}</span>} color="var(--up)"
          foot={`${w.new_payers} new payer${w.new_payers === 1 ? '' : 's'} · ${w.renewals} renewal${w.renewals === 1 ? '' : 's'}`} />
        <Stat icon={TrendingDown} label={`Churn (${days}d)`} value={w.churn_rate == null ? '—' : `${w.churn_rate}%`} color="var(--down)"
          foot={`${w.churned} of ${w.paying_at_start} paying at the start didn't renew`} />
        <Stat icon={CircleX} label={`Failed payments (${days}d)`} value={w.failed_payments} color="var(--violet)"
          foot={`${w.failed_payers} customer${w.failed_payers === 1 ? '' : 's'} · ${d.lifetime} lifetime · ${d.trialing} on the free plan`} />
      </div>

      <Panel title="Every day" action={<span className="flex gap-3 text-xs text-ink-3"><span className="flex items-center gap-1.5"><span className="size-2 rounded-full bg-warn" />MRR (last 30 days paid)</span><span className="flex items-center gap-1.5"><span className="size-2 rounded-full bg-up" />Paid that day</span></span>}>
        <DualArea data={d.series.map((s) => ({ t: s.t, a: s.mrr / 100, b: s.cents / 100 }))} a="var(--warn)" b="var(--up)" labelOf={label} />
        <p className="mt-2 text-xs text-ink-3">In {d.currency}. A payment buys 30 days, so MRR on a day is everything paid in the 30 days up to it. {d.series.at(-1)?.payers ?? 0} customers paid in the last 30 days.</p>
      </Panel>

      <div className="grid gap-4 lg:grid-cols-3">
        <Panel title={<span className="flex items-center gap-1.5"><CalendarClock className="size-4" /> Renewing in 7 days</span>}>
          <PeopleList rows={d.upcoming} empty="Nobody's paid time ends this week." right={(r) => `${money(r.cents, r.currency)} · ${toDate(r.ends).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}`} />
        </Panel>
        <Panel title={<span className="flex items-center gap-1.5"><UserMinus className="size-4" /> Didn't renew ({w.lapsed})</span>}>
          <PeopleList rows={d.lapsed} empty="Everyone renewed." right={(r) => `${r.plan} · ended ${ago(r.ended)}`} />
        </Panel>
        <Panel title={<span className="flex items-center gap-1.5"><Repeat className="size-4" /> Failed payments</span>}>
          <PeopleList rows={d.failed} empty="No failed payments." right={(r) => ago(r.at)} />
        </Panel>
      </div>
      <p className="text-xs text-ink-3">Lifetime and founding members never count as paying or churned. Failed payments are recorded from this release on.</p>
    </div>
  )
}

/* ------------------------------------------------------------------ brokers */

type BrokerRow = {
  id: string; connector: string; label: string | null; enabled: boolean; connected: boolean; platform: string | null; login_hint: string | null
  status: { state: string; detail?: string } | null
  owner: { id: string; email: string; name: string | null }; since: string
  rules: number; live_rules: number; fills_30d: number; failed_30d: number; last_order: string | null; open: number
}

export function useSearch(key = 'q') {
  const [params, setParams] = useSearchParams()
  const [text, setText] = useState(params.get(key) ?? '')
  useEffect(() => {
    const t = setTimeout(() => {
      const next = new URLSearchParams(params)
      text.trim() ? next.set(key, text.trim()) : next.delete(key)
      if (next.toString() !== params.toString()) setParams(next, { replace: true })
    }, 300)
    return () => clearTimeout(t)
  }, [text]) // eslint-disable-line react-hooks/exhaustive-deps
  const set = (k: string, v: string, also: Record<string, string> = {}) => {
    const next = new URLSearchParams(params)
    for (const [key, val] of Object.entries({ [k]: v, ...also })) val ? next.set(key, val) : next.delete(key)
    setParams(next, { replace: true })
  }
  return { params, text, setText, set }
}

export function SearchBox({ value, onChange, placeholder }: { value: string; onChange: (v: string) => void; placeholder: string }) {
  return (
    <label className="relative flex-1">
      <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-3" />
      <input className="h-11 w-full rounded-xl border border-line bg-surface pr-3 pl-9 text-[16px] outline-none focus:border-brand sm:text-sm" placeholder={placeholder} value={value} onChange={(e) => onChange(e.target.value)} aria-label={placeholder} />
    </label>
  )
}

export function Tabs({ value, options, onChange }: { value: string; options: [string, string][]; onChange: (v: string) => void }) {
  return (
    <div className="flex overflow-x-auto rounded-xl bg-surface-2 p-1 text-sm font-semibold">
      {options.map(([v, l]) => (
        <button key={v} onClick={() => onChange(v)} className={clsx('rounded-lg px-3 py-1.5 whitespace-nowrap', value === v ? 'bg-surface text-ink shadow-sm' : 'text-ink-3')}>{l}</button>
      ))}
    </div>
  )
}

function state(b: BrokerRow) {
  if (!b.enabled) return <Badge>off</Badge>
  if (b.connector === 'paper') return <Badge tone="brand">practice</Badge>
  return b.connected ? <Badge tone="up">connected</Badge> : <Badge tone="warn">{b.status?.state ?? 'not connected'}</Badge>
}

/** Superadmin: every broker account across every customer. Never shows credentials. */
export function AdminBrokers() {
  const { params, text, setText, set } = useSearch()
  const connector = params.get('connector') ?? ''
  const qs = new URLSearchParams({ ...(params.get('q') ? { q: params.get('q')! } : {}), ...(connector ? { connector } : {}) }).toString()
  const q = useQuery({ queryKey: ['admin', 'brokers', qs], queryFn: () => api<{ connectors: string[]; accounts: BrokerRow[] }>(`admin/brokers${qs ? `?${qs}` : ''}`), refetchInterval: 15000 })
  if (q.error) return <><H>Brokers</H><Forbidden e={q.error} /></>
  const rows = q.data?.accounts
  return (
    <>
      <H>Broker accounts</H>
      <div className="mb-4 flex flex-col gap-2 sm:flex-row">
        <SearchBox value={text} onChange={setText} placeholder="Search customer email or account name" />
        <Tabs value={connector} options={[['', 'All'], ...(q.data?.connectors ?? []).map((c) => [c, conn(c)] as [string, string])]} onChange={(v) => set('connector', v)} />
      </div>
      {!rows ? <Spinner /> : !rows.length ? <p className="text-ink-3">No broker accounts match.</p> : (
        <>
          <ul className="space-y-2 md:hidden">
            {rows.map((b) => (
              <li key={b.id}>
                <Link to={`${A}/users/${b.owner.id}`} className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-3 active:bg-surface-2">
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-1.5 font-semibold">{b.label || conn(b.connector)} {state(b)}</span>
                    <span className="block truncate text-sm text-ink-2">{b.owner.email}</span>
                    <span className="mt-1 block text-xs text-ink-3">{conn(b.connector)}{b.login_hint ? ` · ${b.login_hint}` : ''} · {b.rules} rules{b.live_rules ? ` (${b.live_rules} live)` : ''} · {b.fills_30d} fills, {b.failed_30d} failed (30d) · {b.open} open</span>
                  </span>
                  <ChevronRight className="size-5 shrink-0 text-ink-3" />
                </Link>
              </li>
            ))}
          </ul>
          <Card className="hidden overflow-x-auto p-0 md:block">
            <table className="w-full text-left text-sm">
              <thead className="text-ink-3"><tr className="border-b border-line">{['Account', 'Customer', 'State', 'Rules', 'Fills 30d', 'Failed 30d', 'Open', 'Last order'].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr></thead>
              <tbody className="divide-y divide-line">
                {rows.map((b) => (
                  <tr key={b.id} className="hover:bg-surface-2">
                    <td className="px-4 py-3"><span className="font-semibold">{b.label || conn(b.connector)}</span><span className="block text-xs text-ink-3">{conn(b.connector)}{b.platform ? ` · ${b.platform.toUpperCase()}` : ''}{b.login_hint ? ` · ${b.login_hint}` : ''}</span></td>
                    <td className="px-4 py-3"><Link to={`${A}/users/${b.owner.id}`} className="font-semibold hover:text-brand">{b.owner.email}</Link><span className="block text-xs text-ink-3">since {ago(b.since)}</span></td>
                    <td className="px-4 py-3">{state(b)}{b.status?.detail && !b.connected && <span className="mt-1 block max-w-48 text-xs text-ink-3">{b.status.detail}</span>}</td>
                    <td className="px-4 py-3 tabular">{b.rules}{b.live_rules ? <span className="text-up"> · {b.live_rules} live</span> : ''}</td>
                    <td className="px-4 py-3 tabular">{b.fills_30d}</td>
                    <td className={clsx('px-4 py-3 tabular', b.failed_30d && 'text-down')}>{b.failed_30d}</td>
                    <td className="px-4 py-3 tabular">{b.open}</td>
                    <td className="px-4 py-3 text-ink-3">{b.last_order ? ago(b.last_order) : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </Card>
          <p className="mt-3 text-xs text-ink-3">Newest 300. Passwords stay sealed to the trading engine and are never shown here.</p>
        </>
      )}
    </>
  )
}

/* ------------------------------------------------------------------ activity */

type OrderRow = {
  id: string; user_id: string; email: string; action: string; status: string; symbol: string | null; side: string | null; volume: number | null
  price: number | null; ticket: string | null; error: string | null; latency_ms: number | null; created_at: string; connector: string; label: string | null; channel: string | null
}
type PositionRow = {
  id: string; user_id: string; email: string; symbol: string; side: string | null; volume: number | null; open_price: number | null; close_price: number | null
  status: string; profit: number | null; ticket: string; opened_at: string; closed_at: string | null; connector: string; label: string | null; channel: string | null
}
type Activity = { view: 'orders' | 'positions'; rows: (OrderRow | PositionRow)[]; summary: { fills_24h: number; failed_24h: number; open: number; profit_24h: number } }

/** Superadmin: copying across every customer, newest first. */
export function AdminActivity() {
  const { params, text, setText, set } = useSearch()
  const view = params.get('view') === 'positions' ? 'positions' : 'orders'
  const status = params.get('status') ?? ''
  const user = params.get('user') ?? ''
  const qs = new URLSearchParams({ view, ...(status ? { status } : {}), ...(params.get('q') ? { q: params.get('q')! } : {}), ...(user ? { user } : {}) }).toString()
  const q = useQuery({ queryKey: ['admin', 'activity', qs], queryFn: () => api<Activity>(`admin/activity?${qs}`), refetchInterval: 10000 })
  if (q.error) return <><H>Copy activity</H><Forbidden e={q.error} /></>
  const s = q.data?.summary
  return (
    <>
      <H>Copy activity</H>
      {s && (
        <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4">
          <Stat icon={Send} label="Fills (24h)" value={s.fills_24h} color="var(--up)" />
          <Stat icon={CircleX} label="Failed (24h)" value={s.failed_24h} color="var(--down)" />
          <Stat icon={Wallet} label="Open positions" value={s.open} color="var(--brand)" />
          <Stat icon={UserPlus} label="Closed P/L (24h)" value={<span className={s.profit_24h >= 0 ? 'text-up' : 'text-down'}>{s.profit_24h >= 0 ? '+' : ''}{s.profit_24h}</span>} color="var(--warn)" foot="sum across accounts, mixed currencies" />
        </div>
      )}
      <div className="mb-4 flex flex-col gap-2 lg:flex-row">
        <Tabs value={view} options={[['orders', 'Orders'], ['positions', 'Positions']]} onChange={(v) => set('view', v, { status: '' })} />
        <SearchBox value={text} onChange={setText} placeholder="Search customer email or symbol" />
        <Tabs value={status} options={view === 'orders' ? [['', 'All'], ['executed', 'Filled'], ['failed', 'Failed']] : [['', 'All'], ['open', 'Open'], ['closed', 'Closed']]} onChange={(v) => set('status', v)} />
      </div>
      {user && <p className="mb-3 text-sm text-ink-2">One customer only · <button className="font-semibold text-brand" onClick={() => set('user', '')}>show everyone</button></p>}
      {!q.data ? <Spinner /> : !q.data.rows.length ? <p className="text-ink-3">Nothing here yet.</p> : (
        <Card className="overflow-x-auto p-0">
          {q.data.view === 'orders' ? (
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="text-ink-3"><tr className="border-b border-line">{['When', 'Customer', 'Trade', 'Account', 'Result', 'Speed'].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr></thead>
              <tbody className="divide-y divide-line">
                {(q.data.rows as OrderRow[]).map((o) => (
                  <tr key={o.id}>
                    <td className="px-4 py-3 whitespace-nowrap text-ink-3">{ago(o.created_at)}</td>
                    <td className="px-4 py-3"><Link to={`${A}/users/${o.user_id}`} className="font-semibold hover:text-brand">{o.email}</Link>{o.channel && <span className="block text-xs text-ink-3">{o.channel}</span>}</td>
                    <td className="px-4 py-3">{o.action} {o.side?.toUpperCase()} {o.symbol}<span className="block text-xs text-ink-3 tabular">{o.volume ?? ''}{o.price ? ` @ ${price(o.price)}` : ''}{o.ticket ? ` · #${o.ticket}` : ''}</span></td>
                    <td className="px-4 py-3">{o.label || conn(o.connector)}<span className="block text-xs text-ink-3">{conn(o.connector)}</span></td>
                    <td className="px-4 py-3">{o.status === 'executed' ? <Badge tone="up">filled</Badge> : <><Badge tone="down">{o.status}</Badge>{o.error && <span className="mt-1 block max-w-64 text-xs text-ink-3">{o.error}</span>}</>}</td>
                    <td className="px-4 py-3 text-ink-3 tabular">{o.latency_ms != null ? `${o.latency_ms} ms` : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          ) : (
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="text-ink-3"><tr className="border-b border-line">{['Opened', 'Customer', 'Trade', 'Account', 'Status', 'P/L'].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr></thead>
              <tbody className="divide-y divide-line">
                {(q.data.rows as PositionRow[]).map((t) => (
                  <tr key={t.id}>
                    <td className="px-4 py-3 whitespace-nowrap text-ink-3">{ago(t.opened_at)}</td>
                    <td className="px-4 py-3"><Link to={`${A}/users/${t.user_id}`} className="font-semibold hover:text-brand">{t.email}</Link>{t.channel && <span className="block text-xs text-ink-3">{t.channel}</span>}</td>
                    <td className="px-4 py-3">{t.side?.toUpperCase()} {t.symbol}<span className="block text-xs text-ink-3 tabular">{t.volume ?? ''} @ {price(t.open_price)}{t.close_price ? ` → ${price(t.close_price)}` : ''}</span></td>
                    <td className="px-4 py-3">{t.label || conn(t.connector)}<span className="block text-xs text-ink-3">#{t.ticket}</span></td>
                    <td className="px-4 py-3">{t.status === 'open' ? <Badge tone="brand">open</Badge> : <Badge>closed {t.closed_at ? ago(t.closed_at) : ''}</Badge>}</td>
                    <td className={clsx('px-4 py-3 font-semibold tabular', (t.profit ?? 0) > 0 ? 'text-up' : (t.profit ?? 0) < 0 ? 'text-down' : 'text-ink-3')}>{t.profit != null ? `${t.profit > 0 ? '+' : ''}${t.profit}` : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </Card>
      )}
      <p className="mt-3 text-xs text-ink-3">Newest 200. Refreshes every 10 seconds.</p>
    </>
  )
}

/* ------------------------------------------------------------------ landing page visitors */

type VisitorRow = {
  visitor_id: string; ip: string; country: string | null; region: string | null; city: string | null; org: string | null
  device: string | null; browser: string | null; os: string | null; landing: string | null; referrer: string | null
  utm_source: string | null; utm_campaign: string | null; user_id: string | null; email: string | null
  views: number; pages: number; ips: number; first_seen: string; last_seen: string; hosting: boolean
}
type VisitorTotals = { views: number; visitors: number; ips: number; signed_up: number; bounces: number; avg_secs: number | null; per_visitor: number | null; hosting: number; returning: number }
type Top = { key: string; n: number; signed: number }
type VisitorsResp = {
  days: number
  traffic: 'all' | 'people' | 'hosting'
  summary: VisitorTotals & { all_time: number }
  previous: VisitorTotals
  series: { t: string; visitors: number; views: number; signups: number }[]
  unit: 'hour' | 'day'
  hours: number[]
  countries: Top[]; cities: Top[]; referrers: Top[]; campaigns: Top[]; landing: Top[]
  pages: { key: string; n: number; visitors: number }[]
  devices: Top[]; browsers: Top[]; os: Top[]
  networks: (Top & { hosting: boolean })[]
  geo: { provider: string | null; token: boolean }
  page: number; per_page: number; total: number
  rows: VisitorRow[]
  exclusions: Exclusions
}
type Exclusions = { ips: string[]; your_ip: string; your_ip_excluded: boolean; browser: boolean; staff: number }

/** What is left out of the visitor stats: the team's accounts, browsers marked "don't count", and listed IPs. */
function ExcludedVisits({ x }: { x: Exclusions }) {
  const qc = useQueryClient()
  const [ips, setIps] = useState(x.ips.join('\n'))
  const [open, setOpen] = useState(false)
  const [err, setErr] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  useEffect(() => { if (!open) setIps(x.ips.join('\n')) }, [x.ips, open])
  const run = async (f: () => Promise<unknown>) => {
    setBusy(true); setErr(null)
    try { await f(); await qc.invalidateQueries({ queryKey: ['admin', 'visitors'] }); return true } catch (e) { setErr(e instanceof ApiError ? e.message : 'Could not save.'); return false } finally { setBusy(false) }
  }
  const save = (list: string[]) => run(() => put('admin/visitors/exclusions', { ips: list }))
  const lines = ips.split(/[\s,]+/).map((v) => v.trim()).filter(Boolean)
  return (
    <div className="rounded-2xl border border-line bg-surface-2 px-4 py-3 text-sm">
      <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
        <EyeOff className="size-4 shrink-0 text-ink-3" />
        <span className="min-w-0 flex-1 text-ink-2">
          Your own visits are left out: staff accounts ({x.staff}), browsers marked below{x.ips.length ? <>, and {x.ips.length} IP{x.ips.length === 1 ? '' : 's'}</> : null}.
          {' '}This browser is <b className={x.browser ? 'text-up' : 'text-warn'}>{x.browser ? 'not counted' : 'counted'}</b>.
        </span>
        <button disabled={busy} onClick={() => run(() => put('admin/visitors/exclusions/browser', { excluded: !x.browser }))} className="rounded-lg bg-brand-soft px-3 py-1.5 font-semibold text-brand disabled:opacity-60">
          {x.browser ? 'Count this browser again' : "Don't count this browser"}
        </button>
        <button onClick={() => setOpen(!open)} className="rounded-lg px-3 py-1.5 font-semibold text-ink-2 hover:bg-surface">{open ? 'Close' : 'Excluded IPs'}</button>
      </div>
      {open && (
        <div className="mt-3 space-y-2">
          <p className="text-xs text-ink-3">One IP or range per line (e.g. 41.90.1.2 or 102.68.0.0/16). Visits from these are not recorded, and past ones are hidden. Your IP now is <span className="font-mono">{x.your_ip}</span>{x.your_ip_excluded ? ' (excluded)' : ''}. Home IPs change, so marking your browsers is the surer way. Sign-in history and the audit log are not affected.</p>
          <textarea value={ips} onChange={(e) => setIps(e.target.value)} rows={4} className="w-full rounded-xl border border-line bg-surface p-3 font-mono text-xs" placeholder="41.90.1.2" />
          <div className="flex flex-wrap gap-2">
            <button disabled={busy} onClick={async () => { if (await save(lines)) setOpen(false) }} className="rounded-lg bg-brand px-3 py-1.5 font-semibold text-brand-ink disabled:opacity-60">Save</button>
            {!x.your_ip_excluded && <button disabled={busy} onClick={() => { const l = [...lines, x.your_ip]; setIps(l.join('\n')); save(l) }} className="rounded-lg bg-brand-soft px-3 py-1.5 font-semibold text-brand disabled:opacity-60">Add my IP ({x.your_ip})</button>}
          </div>
        </div>
      )}
      {err && <p className="mt-2 text-xs text-down">{err}</p>}
    </div>
  )
}

const regionNames = (() => { try { return new Intl.DisplayNames(undefined, { type: 'region' }) } catch { return null } })()
export function countryName(code: string | null) {
  if (!code) return 'Unknown'
  try { return regionNames?.of(code) ?? code } catch { return code }
}
export function flag(code: string | null) {
  return code && /^[A-Z]{2}$/.test(code) ? String.fromCodePoint(...[...code].map((c) => 0x1f1a5 + c.charCodeAt(0))) : '🌐'
}

const pct = (a: number, b: number) => (b ? Math.round((100 * a) / b) : 0)
const secs = (n: number | null) => (n == null ? '—' : n < 60 ? `${n}s` : n < 3600 ? `${Math.floor(n / 60)}m ${n % 60}s` : `${Math.floor(n / 3600)}h ${Math.floor((n % 3600) / 60)}m`)
const network = (org: string | null) => org?.replace(/^AS\d+\s*/, '') ?? null

/** "+25% vs previous 7d" (or nothing when there is nothing to compare with). */
function Delta({ now, before, days, invert }: { now: number; before: number; days: number; invert?: boolean }) {
  if (!before && !now) return null
  const span = days === 1 ? 'previous 24h' : `previous ${days}d`
  if (!before) return <span className="text-up">new vs {span}</span>
  const d = Math.round((100 * (now - before)) / before)
  const good = invert ? d < 0 : d > 0
  return <span className={clsx(d === 0 ? 'text-ink-3' : good ? 'text-up' : 'text-down')}>{d > 0 ? '+' : ''}{d}% vs {span}</span>
}

/** A short top list whose rows can be clicked to filter the page. */
function TopList({ rows, label, active, onPick, empty = 'Nothing yet.', badge }: {
  rows: Top[]; label: (k: string) => ReactNode; active?: string; onPick?: (k: string) => void; empty?: string; badge?: (r: Top) => ReactNode
}) {
  if (!rows.length) return <p className="text-sm text-ink-3">{empty}</p>
  const max = Math.max(1, ...rows.map((r) => r.n))
  return (
    <ul className="space-y-1">
      {rows.map((r) => {
        const on = active != null && active === r.key
        const body = (
          <>
            <span className="relative flex items-baseline justify-between gap-3 text-sm">
              <span className="min-w-0 truncate font-semibold">{label(r.key)}{badge && <span className="ml-1.5">{badge(r)}</span>}</span>
              <span className="shrink-0 text-xs text-ink-3 tabular"><b className="text-ink">{r.n}</b>{r.signed > 0 && <span className="text-up"> · {r.signed} signed up</span>}</span>
            </span>
            <span className="mt-1 block h-1.5 overflow-hidden rounded-full bg-surface-2"><span className="block h-full rounded-full bg-brand" style={{ width: `${(100 * r.n) / max}%` }} /></span>
          </>
        )
        return (
          <li key={r.key || 'none'}>
            {onPick ? (
              <button onClick={() => onPick(r.key)} className={clsx('block w-full rounded-lg px-2 py-1.5 text-left hover:bg-surface-2', on && 'bg-brand-soft text-brand')}>{body}</button>
            ) : <div className="px-2 py-1.5">{body}</div>}
          </li>
        )
      })}
    </ul>
  )
}

/** Visitors by hour of the day, in the viewer's own time zone. */
function Hours({ utc }: { utc: number[] }) {
  const off = -new Date().getTimezoneOffset() / 60
  const local = Array.from({ length: 24 }, (_, h) => utc[(((h - off) % 24) + 24) % 24 | 0] ?? 0)
  const max = Math.max(1, ...local)
  const peak = local.indexOf(Math.max(...local))
  return (
    <div>
      <div className="flex h-28 items-end gap-[3px]">
        {local.map((n, h) => (
          <div key={h} className="flex h-full flex-1 flex-col justify-end" title={`${String(h).padStart(2, '0')}:00 · ${n} visitors`}>
            <div className="rounded-t-[3px]" style={{ height: `${Math.max(n ? 4 : 1, (100 * n) / max)}%`, background: n ? 'var(--brand)' : 'var(--line)', opacity: h === peak && n ? 1 : 0.7 }} />
          </div>
        ))}
      </div>
      <div className="mt-1.5 flex justify-between text-[11px] text-ink-3 tabular"><span>00</span><span>06</span><span>12</span><span>18</span><span>23</span></div>
      {local[peak] > 0 && <p className="mt-2 text-xs text-ink-3">Busiest around {String(peak).padStart(2, '0')}:00 your time.</p>}
    </div>
  )
}

/** Superadmin: who visits the landing page, from where, and whether they signed up. */
export function AdminVisitors() {
  const { params, text, setText, set } = useSearch()
  const days = Number(params.get('days') ?? 7)
  const country = params.get('country') ?? ''
  const source = params.get('source') ?? ''
  const device = params.get('device') ?? ''
  const traffic = params.get('traffic') ?? 'all'
  const page = Number(params.get('page') ?? 1)
  const perPage = Number(params.get('per_page') ?? 50)
  const qs = new URLSearchParams(Object.entries({ days: String(days), q: params.get('q') ?? '', country, source, device, traffic: traffic === 'all' ? '' : traffic, page: page > 1 ? String(page) : '', per_page: perPage !== 50 ? String(perPage) : '' }).filter(([, v]) => v)).toString()
  const q = useQuery({ queryKey: ['admin', 'visitors', qs], queryFn: () => api<VisitorsResp>(`admin/visitors?${qs}`), refetchInterval: 30000, placeholderData: (prev) => prev })
  // any new filter starts again from the first page (the server also clamps a page past the end)
  const pick = (k: string, v: string) => set(k, v, { page: '' })
  if (q.error) return <><H>Visitors</H><Forbidden e={q.error} /></>
  const d = q.data
  const label = (t: string) => d?.unit === 'hour'
    ? toDate(t).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })
    : toDate(t).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
  const s = d?.summary
  const p = d?.previous
  const pages = d ? Math.max(1, Math.ceil(d.total / d.per_page)) : 1
  const chips: [string, ReactNode][] = [
    ...(country ? [['country', <>{flag(country)} {countryName(country)}</>] as [string, ReactNode]] : []),
    ...(source ? [['source', source === 'direct' ? 'Direct' : source] as [string, ReactNode]] : []),
    ...(device ? [['device', device] as [string, ReactNode]] : []),
  ]
  return (
    <div className="space-y-4 md:space-y-5">
      <div className="flex flex-wrap items-center gap-3">
        <div className="min-w-0 flex-1">
          <h1 className="text-2xl font-bold tracking-tight md:text-[28px]">Visitors</h1>
          <p className="mt-1 text-sm text-ink-2">People who opened the landing page, by IP and where it maps to. Known bots are left out.</p>
        </div>
        <Tabs value={traffic} options={[['all', 'All'], ['people', 'People'], ['hosting', 'Data centers']]} onChange={(v) => pick('traffic', v === 'all' ? '' : v)} />
        <Tabs value={String(days)} options={[['1', '24h'], ['7', '7d'], ['30', '30d'], ['90', '90d']]} onChange={(v) => pick('days', v)} />
      </div>
      {!d || !s || !p ? <Spinner /> : (
        <>
          {d.exclusions && <ExcludedVisits x={d.exclusions} />}
          {traffic === 'all' && s.hosting > 0 && (
            <div className="flex flex-wrap items-center gap-3 rounded-2xl border border-line bg-surface-2 px-4 py-3 text-sm">
              <Server className="size-4 shrink-0 text-warn" />
              <span className="min-w-0 flex-1"><b>{s.hosting} of {s.visitors}</b> visitors ({pct(s.hosting, s.visitors)}%) came from cloud and data-center networks such as Google, Amazon or hosting companies. These are usually link previews, scanners and uptime checks, not people.</span>
              <button onClick={() => pick('traffic', 'people')} className="rounded-lg bg-brand-soft px-3 py-1.5 font-semibold text-brand">Show people only</button>
            </div>
          )}
          <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
            <Stat icon={Users} label="Visitors" value={s.visitors} color="var(--brand)" foot={<><Delta now={s.visitors} before={p.visitors} days={days} /><span className="block">{s.all_time} all time</span></>} />
            <Stat icon={Eye} label="Page views" value={s.views} color="var(--violet)" foot={<><Delta now={s.views} before={p.views} days={days} /><span className="block">{s.per_visitor ?? 0} per visitor · {s.ips} IPs</span></>} />
            <Stat icon={UserPlus} label="Signed up" value={s.signed_up} color="var(--up)" foot={<><Delta now={s.signed_up} before={p.signed_up} days={days} /><span className="block">{pct(s.signed_up, s.visitors)}% of visitors (was {pct(p.signed_up, p.visitors)}%)</span></>} />
            <Stat icon={Repeat} label="Returning" value={s.returning} color="var(--warn)" foot={<>{pct(s.returning, s.visitors)}% had visited before<span className="block">{s.visitors - s.returning} new</span></>} />
            <Stat icon={LogOut} label="Bounce rate" value={`${pct(s.bounces, s.visitors)}%`} color="var(--down)" foot={<><Delta now={pct(s.bounces, s.visitors)} before={pct(p.bounces, p.visitors)} days={days} invert /><span className="block">{s.bounces} saw one page only</span></>} />
            <Stat icon={Clock} label="Time on site" value={secs(s.avg_secs)} color="var(--brand)" foot="Average, for visitors who opened 2+ pages" />
            <Stat icon={Globe} label="Countries" value={d.countries.filter((c) => c.key).length} color="var(--warn)" foot={d.countries[0]?.key ? `Most from ${countryName(d.countries[0].key)}` : undefined} />
            <Stat icon={Server} label="Data centers" value={s.hosting} color="var(--ink-3)" foot={`${pct(s.hosting, s.visitors)}% of visitors, likely bots`} />
          </div>
          {!d.geo.provider && <ErrorNote>Location lookups are off (PS_GEO_PROVIDER is empty), so only IPs are shown.</ErrorNote>}
          <div className="grid gap-4 lg:grid-cols-3">
            <Panel className="lg:col-span-2" title={d.unit === 'hour' ? 'Visitors per hour' : 'Visitors per day'} action={<span className="flex gap-3 text-xs text-ink-3"><span className="flex items-center gap-1.5"><span className="size-2 rounded-full bg-brand" />Visitors</span><span className="flex items-center gap-1.5"><span className="size-2 rounded-full" style={{ background: 'var(--violet)' }} />Page views</span></span>}>
              <DualArea data={d.series.map((x) => ({ t: x.t, a: x.visitors, b: x.views }))} a="var(--brand)" b="var(--violet)" labelOf={label} />
              {d.series.some((x) => x.signups) && <p className="mt-2 text-xs text-ink-3">Sign-ups: {d.series.filter((x) => x.signups).map((x) => `${label(x.t)} ${x.signups}`).join(' · ')}</p>}
            </Panel>
            <Panel title="Time of day"><Hours utc={d.hours} /></Panel>
          </div>
          <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <Panel title="Countries">
              <TopList rows={d.countries} active={country} onPick={(k) => k && pick('country', country === k ? '' : k)} empty="No visits yet." label={(k) => <>{flag(k || null)} {countryName(k || null)}</>} />
            </Panel>
            <Panel title="Cities">
              <TopList rows={d.cities} label={(k) => { const [c, cc] = k.split('|'); return k ? <>{flag(cc || null)} {c}</> : 'Unknown' }} />
            </Panel>
            <Panel title="Where they came from">
              <TopList rows={d.referrers} active={source === 'direct' ? '' : source || undefined} onPick={(k) => { const v = k || 'direct'; pick('source', source === v ? '' : v) }} label={(k) => k || 'Direct / unknown'} />
            </Panel>
            <Panel title="Landing pages">
              <TopList rows={d.landing} label={(k) => <span className="font-mono text-xs">{k || '/'}</span>} />
            </Panel>
            <Panel title="Most viewed pages">
              <BarList rows={d.pages.map((r) => ({ label: r.key, value: r.n, sub: `${r.n} views · ${r.visitors} visitors` }))} />
            </Panel>
            <Panel title="Campaigns (utm)">
              <TopList rows={d.campaigns} label={(k) => k || 'No campaign'} />
            </Panel>
            <Panel title="Devices">
              <TopList rows={d.devices} active={device} onPick={(k) => k && pick('device', device === k ? '' : k)} label={(k) => k || 'unknown'} />
            </Panel>
            <Panel title="Browsers and systems">
              <BarList rows={[...d.browsers.map((r) => ({ label: r.key || 'unknown', value: r.n, sub: `${r.n}` })), ...d.os.map((r) => ({ label: r.key || 'unknown', value: r.n, sub: `${r.n}`, tone: 'up' as const }))]} />
            </Panel>
            <Panel title="Networks">
              <TopList rows={d.networks} label={(k) => network(k || null) || 'Unknown'} badge={(r) => (r as Top & { hosting: boolean }).hosting ? <Badge tone="warn">cloud</Badge> : null} />
            </Panel>
          </div>
          <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
            <SearchBox value={text} onChange={setText} placeholder="Search IP, city, network, referrer, page or email" />
            {chips.map(([k, v]) => <button key={k} onClick={() => pick(k, '')} className="h-11 rounded-xl bg-brand-soft px-4 text-sm font-semibold text-brand">{v} ✕</button>)}
          </div>
          {!d.rows.length ? <p className="text-ink-3">No visitors match.</p> : (
            <Card className="overflow-x-auto p-0">
              <table className="w-full min-w-[980px] text-left text-sm">
                <thead className="text-ink-3"><tr className="border-b border-line">{['Last seen', 'IP', 'Location', 'Network', 'Device', 'Came from', 'Landed on', 'Views', 'Signed up'].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr></thead>
                <tbody className="divide-y divide-line">
                  {d.rows.map((v) => (
                    <tr key={v.visitor_id} className={clsx(v.hosting && 'opacity-60')}>
                      <td className="px-4 py-3 whitespace-nowrap text-ink-3">{ago(v.last_seen)}<span className="block text-xs">first {ago(v.first_seen)}</span></td>
                      <td className="px-4 py-3 font-mono text-xs">{v.ip}{v.ips > 1 && <span className="block text-ink-3">+{v.ips - 1} more</span>}</td>
                      <td className="px-4 py-3">{flag(v.country)} <span className="font-semibold">{[v.city, v.country ? countryName(v.country) : null].filter(Boolean).join(', ') || 'Unknown'}</span>{v.region && v.region !== v.city && <span className="block text-xs text-ink-3">{v.region}</span>}</td>
                      <td className="max-w-48 px-4 py-3 text-ink-3" title={v.org ?? undefined}><span className="block truncate">{network(v.org) ?? '—'}</span>{v.hosting && <Badge tone="warn">cloud</Badge>}</td>
                      <td className="px-4 py-3">{v.device ?? '—'}<span className="block text-xs text-ink-3">{[v.browser, v.os].filter(Boolean).join(' · ')}</span></td>
                      <td className="px-4 py-3">{v.referrer ?? 'Direct'}{v.utm_source && <span className="block text-xs text-ink-3">utm: {[v.utm_source, v.utm_campaign].filter(Boolean).join(' / ')}</span>}</td>
                      <td className="max-w-40 px-4 py-3"><span className="block truncate font-mono text-xs">{v.landing ?? '/'}</span>{v.pages > 1 && <span className="block text-xs text-ink-3">{v.pages} pages</span>}</td>
                      <td className="px-4 py-3 tabular">{v.views}</td>
                      <td className="px-4 py-3">{v.user_id ? <Link to={`${A}/users/${v.user_id}`} className="font-semibold text-up hover:underline">{v.email}</Link> : <span className="text-ink-3">—</span>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </Card>
          )}
          <div className="flex flex-wrap items-center gap-3 text-sm">
            <span className="text-ink-3 tabular">{d.total ? `${(d.page - 1) * d.per_page + 1}–${Math.min(d.total, d.page * d.per_page)} of ${d.total} visitors` : '0 visitors'}</span>
            <span className="flex-1" />
            <label className="flex items-center gap-2 text-ink-3"><Layers className="size-4" />
              <select value={d.per_page} onChange={(e) => set('per_page', e.target.value === '50' ? '' : e.target.value, { page: '' })} className="rounded-lg border border-line bg-surface px-2 py-1.5 text-ink">
                {[25, 50, 100].map((n) => <option key={n} value={n}>{n} per page</option>)}
              </select>
            </label>
            <div className="flex items-center gap-1">
              <button disabled={d.page <= 1} onClick={() => set('page', d.page - 1 > 1 ? String(d.page - 1) : '')} className="grid size-9 place-items-center rounded-lg border border-line disabled:opacity-40" aria-label="Previous page"><ChevronLeft className="size-4" /></button>
              <span className="px-2 tabular">Page {d.page} of {pages}</span>
              <button disabled={d.page >= pages} onClick={() => set('page', String(d.page + 1))} className="grid size-9 place-items-center rounded-lg border border-line disabled:opacity-40" aria-label="Next page"><ChevronRight className="size-4" /></button>
            </div>
          </div>
          <p className="text-xs text-ink-3">One row per visitor (browser session). "Returning" means the same IP visited before, at least 30 minutes earlier. "Data centers" are cloud and hosting networks, which are almost never real people. Locations come from the IP{d.geo.provider === 'ipinfo' ? ' via ipinfo.io' : ''} and are city-level guesses, not exact addresses. Times of day use your time zone.</p>
        </>
      )}
    </div>
  )
}
