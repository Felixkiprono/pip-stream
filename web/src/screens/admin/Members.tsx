import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { ArrowLeft, Check, ChevronRight, CircleAlert, Clock, Download, Send, Wallet } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link, useParams, useSearchParams } from 'react-router'
import { Badge, Button, Card, ErrorNote, Spinner } from '../../components/ui'
import { api } from '../../lib/api'
import { ago, toDate } from '../../lib/format'
import { H } from './Admin'
import { Forbidden, Panel, SearchBox, Stat, Tabs, useSearch } from './Insights'
import { A } from '../../lib/admin'

type Step = { key: string; label: string; at: string | null }
type Member = {
  id: string; name: string | null; email: string; founding: number | null; suspended: boolean; paused: boolean; joined: string; last_seen: string | null
  seen: boolean; days: number; visits: number; minutes: number; estimated: boolean
  steps: Step[]; next_step: string | null; telegram_lost: boolean; channels: number; live: boolean
  signals: number; trades: number; open: number; practice: number | null; metatrader: number | null
  failed: number; skipped: number; feedback: number; reported: number; has_problem: boolean
}
type Report = {
  member: Member
  accounts: { id: string; label: string | null; kind: string; connected: boolean; detail: string | null }[]
  days: { day: string; visits: number; minutes: number; trades: number; failed: number }[]
  failures: { reason: string; n: number }[]
  skips: { reason: string; n: number }[]
  channel_list: { id: string; title: string; copying: string }[]
}
type Entry = { at: string; group: string; tone: 'neutral' | 'up' | 'down' | 'warn'; title: string; note: string | null }

const tz = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC'
const PERIODS: [string, string][] = [['1', 'Today'], ['7', '7 days'], ['30', '30 days'], ['90', '90 days']]
const inPeriod = (d: string) => (d === '1' ? 'today' : `in the last ${d} days`)
const FILTERS: [string, string, (m: Member) => boolean][] = [
  ['', 'Everyone', () => true],
  ['active', 'Seen', (m) => m.seen],
  ['quiet', 'Not seen', (m) => !m.seen],
  ['setup', 'Setup not finished', (m) => m.next_step !== null],
  ['problems', 'With problems', (m) => m.has_problem],
]

const duration = (m: number) => (m < 60 ? `${m} min` : `${Math.floor(m / 60)} h${m % 60 ? ` ${m % 60} min` : ''}`)
const result = (v: number) => `${v > 0 ? '+' : v < 0 ? '−' : ''}${Math.abs(v).toFixed(2)}`
const tone = (v: number) => (v > 0 ? 'text-up' : v < 0 ? 'text-down' : '')
const usePeriod = (params: URLSearchParams) => (PERIODS.some(([d]) => d === params.get('days')) ? params.get('days')! : '7')
const csv = (path: string, days: string) => `/api/v1/${A.slice(1)}/${path}?${new URLSearchParams({ days, tz })}`

function Csv({ href }: { href: string }) {
  return <a className="inline-flex h-11 items-center gap-1.5 rounded-2xl bg-brand-soft px-4 text-sm font-semibold text-brand" href={href} download><Download className="size-4" /> CSV</a>
}

function Tags({ m }: { m: Member }) {
  return (
    <>
      {m.founding && <Badge tone="warn">founding #{m.founding}</Badge>}
      {m.suspended && <Badge tone="down">suspended</Badge>}
      {m.paused && <Badge tone="warn">paused</Badge>}
      {m.live && <Badge tone="up">MetaTrader</Badge>}
    </>
  )
}

/** "Next: Follow a channel", or that the setup is done. */
function Setup({ m }: { m: Member }) {
  const done = m.steps.filter((s) => s.at).length
  if (m.next_step === null) return <span className="text-up">Done</span>
  return <><span className={m.telegram_lost ? 'text-down' : ''}>{m.next_step}</span><span className="block text-xs text-ink-3">{done} of {m.steps.length} done</span></>
}

function Problems({ m }: { m: Member }) {
  const parts = [m.failed && `${m.failed} failed`, m.reported && `${m.reported} reported`, m.telegram_lost && 'Telegram lost'].filter(Boolean)
  return parts.length ? <span className="text-down">{parts.join(' · ')}</span> : <span className="text-ink-3">—</span>
}

/** Superadmin: what every customer has been doing, one row each. */
export default function AdminMembers() {
  const { params, text, setText, set } = useSearch()
  const days = usePeriod(params)
  const show = params.get('show') ?? ''
  const search = params.get('q') ?? ''
  const qs = new URLSearchParams({ days, tz, ...(search ? { q: search } : {}) }).toString()
  const q = useQuery({ queryKey: ['admin', 'members', qs], queryFn: () => api<{ members: Member[] }>(`admin/members?${qs}`), refetchInterval: 60000, placeholderData: (p) => p })
  if (q.error) return <><H>Member activity</H><Forbidden e={q.error} /></>
  const all = q.data?.members ?? []
  const rows = all.filter((FILTERS.find(([k]) => k === show) ?? FILTERS[0])[2])
  return (
    <>
      <H right={<Csv href={csv('members/export', days)} />}>Member activity</H>
      <p className="mb-4 text-sm text-ink-2">What each customer did {inPeriod(days)}. Open one for their full timeline.</p>
      <div className="mb-3 flex flex-col gap-2 lg:flex-row">
        <SearchBox value={text} onChange={setText} placeholder="Search name, email or ID" />
        <Tabs value={days} options={PERIODS} onChange={(v) => set('days', v)} />
      </div>
      <div className="mb-4 flex flex-wrap gap-2" role="radiogroup" aria-label="Show">
        {FILTERS.map(([k, label, test]) => (
          <button key={k} role="radio" aria-checked={show === k} onClick={() => set('show', k)}
            className={clsx('rounded-full border px-3 py-1.5 text-sm font-semibold', show === k ? 'border-brand bg-brand-soft text-brand' : 'border-line bg-surface text-ink-2')}>
            {label} <span className="tabular opacity-70">{all.filter(test).length}</span>
          </button>
        ))}
      </div>
      {!q.data ? <Spinner /> : !rows.length ? <p className="text-ink-3">No members here.</p> : (
        <>
          <ul className="space-y-2 md:hidden">
            {rows.map((m) => (
              <li key={m.id}>
                <Link to={`${A}/members/${m.id}?days=${days}`} className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-3 active:bg-surface-2">
                  <span className="min-w-0 flex-1 text-sm">
                    <span className="flex flex-wrap items-center gap-1.5 text-base font-semibold">{m.name || m.email} <Tags m={m} /></span>
                    <span className="block text-ink-2">{m.last_seen ? `Last seen ${ago(m.last_seen)}` : 'Never opened the app'} · {m.days} active {m.days === 1 ? 'day' : 'days'} · {m.trades} {m.trades === 1 ? 'trade' : 'trades'}</span>
                    {m.next_step && <span className={clsx('block', m.telegram_lost ? 'text-down' : 'text-ink-3')}>Next step: {m.next_step}</span>}
                    {m.has_problem && <span className="block"><Problems m={m} /></span>}
                  </span>
                  <ChevronRight className="size-5 shrink-0 text-ink-3" />
                </Link>
              </li>
            ))}
          </ul>
          <Card className="hidden overflow-x-auto p-0 md:block">
            <table className="w-full min-w-[820px] text-left text-sm">
              <thead className="text-ink-3">
                <tr className="border-b border-line">{['Member', 'Last seen', 'Active days', 'Next setup step', 'Trades', 'Result', 'Problems'].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr>
              </thead>
              <tbody className="divide-y divide-line">
                {rows.map((m) => (
                  <tr key={m.id} className="align-top hover:bg-surface-2">
                    <td className="px-4 py-3">
                      <Link to={`${A}/members/${m.id}?days=${days}`} className="flex flex-wrap items-center gap-1.5 font-semibold hover:text-brand">{m.name || '—'} <Tags m={m} /></Link>
                      <span className="block text-ink-2">{m.email}</span>
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap">{m.last_seen ? ago(m.last_seen) : 'never'}<span className="block text-xs text-ink-3">joined {ago(m.joined)}</span></td>
                    <td className="px-4 py-3 tabular">{m.days}<span className="block text-xs text-ink-3">{m.visits} {m.visits === 1 ? 'visit' : 'visits'}{m.minutes > 0 && ` · ${duration(m.minutes)}`}</span></td>
                    <td className="px-4 py-3"><Setup m={m} /></td>
                    <td className="px-4 py-3 tabular">{m.trades}<span className="block text-xs text-ink-3">of {m.signals} {m.signals === 1 ? 'signal' : 'signals'}</span></td>
                    <td className="px-4 py-3 tabular">
                      {m.metatrader === null && m.practice === null && <span className="text-ink-3">—</span>}
                      {m.metatrader !== null && <span className={clsx('block font-semibold', tone(m.metatrader))}>{result(m.metatrader)}</span>}
                      {m.practice !== null && <span className="block text-xs text-ink-3">{result(m.practice)} practice</span>}
                    </td>
                    <td className="px-4 py-3"><Problems m={m} /></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </Card>
        </>
      )}
    </>
  )
}

/** One member: how they use PipStream, how far they got, what failed, and everything they did. */
export function AdminMember() {
  const { id } = useParams()
  const [params, setParams] = useSearchParams()
  const days = usePeriod(params)
  const q = useQuery({ queryKey: ['admin', 'member', id, days], queryFn: () => api<Report>(`admin/members/${id}?${new URLSearchParams({ days, tz })}`), placeholderData: (p) => p })
  const back = <Link to={`${A}/members?days=${days}`} className="mb-3 inline-flex items-center gap-1 text-sm font-semibold text-ink-3 hover:text-ink"><ArrowLeft className="size-4" /> Member activity</Link>
  if (q.error) return <>{back}<Forbidden e={q.error} /></>
  if (!q.data) return <Spinner />
  const { member: m, ...d } = q.data
  return (
    <>
      {back}
      <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
        <div className="min-w-0">
          <h1 className="flex flex-wrap items-center gap-2 text-2xl font-bold tracking-tight">{m.name || m.email} <Tags m={m} /></h1>
          <p className="break-words text-ink-2">{m.email} · joined {ago(m.joined)} · {m.last_seen ? `last seen ${ago(m.last_seen)}` : 'never opened the app'} · <Link to={`${A}/users/${m.id}`} className="font-semibold text-brand">customer page</Link></p>
        </div>
        <Csv href={csv(`members/${m.id}/export`, days)} />
      </div>
      <div className="mb-4 sm:max-w-md"><Tabs value={days} options={PERIODS} onChange={(v) => setParams({ days: v }, { replace: true })} /></div>

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat icon={Clock} label="Active days" value={m.days} color="var(--brand)" foot={`${m.visits} ${m.visits === 1 ? 'visit' : 'visits'}${m.minutes > 0 ? ` · ${duration(m.minutes)}` : ''}`} />
        <Stat icon={Send} label="Trades copied" value={m.trades} color="var(--up)" foot={`of ${m.signals} new ${m.signals === 1 ? 'signal' : 'signals'} · ${m.open} open now`} />
        <Stat icon={Wallet} label="MetaTrader result" value={m.metatrader === null ? '—' : <span className={tone(m.metatrader)}>{result(m.metatrader)}</span>} color="var(--warn)"
          foot={m.practice === null ? 'no closed practice trades' : `${result(m.practice)} on practice`} />
        <Stat icon={CircleAlert} label="Problems" value={m.failed + m.reported} color="var(--down)" foot={`${m.failed} failed orders · ${m.reported} reported`} />
      </div>

      {days !== '1' && <Panel title="Day by day" className="mb-4"><Days days={d.days} /></Panel>}

      <div className="mb-4 grid gap-4 lg:grid-cols-2">
        <Panel title="Setup">
          <ul className="space-y-2.5 text-sm">
            {m.steps.map((s) => (
              <li key={s.key} className="flex items-center gap-2.5">
                <span className={clsx('grid size-5 shrink-0 place-items-center rounded-full', s.at ? 'bg-up-soft text-up' : 'bg-surface-2')}>{s.at && <Check className="size-3.5" />}</span>
                <span className={clsx('flex-1', !s.at && 'text-ink-3')}>{s.label}</span>
                <span className="text-ink-3">{s.key === 'telegram' && m.telegram_lost ? <span className="text-down">disconnected</span> : s.at ? toDate(s.at).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : 'not yet'}</span>
              </li>
            ))}
          </ul>
          <div className="mt-4 space-y-1.5 border-t border-line pt-3 text-sm">
            {d.accounts.map((a) => (
              <Line key={a.id} left={a.label || 'Account'}>
                {a.kind === 'practice' ? <span className="text-ink-3">practice</span> : <Badge tone={a.connected ? 'up' : 'down'}>{a.connected ? `${a.kind === 'real' ? 'real money' : a.kind} · connected` : 'offline'}</Badge>}
              </Line>
            ))}
            {d.channel_list.map((c) => <Line key={c.id} left={c.title}><span className="text-ink-3">{COPYING[c.copying] ?? c.copying}</span></Line>)}
          </div>
        </Panel>
        <Panel title="What went wrong">
          {!d.failures.length && !d.skips.length ? <p className="text-sm text-ink-3">No failed orders and no missed signals {inPeriod(days)}.</p> : (
            <div className="space-y-4 text-sm">
              <Reasons title="Failed orders" rows={d.failures} />
              <Reasons title="Signals not copied" rows={d.skips} />
            </div>
          )}
        </Panel>
      </div>

      <Timeline id={m.id} days={days} />
      {m.estimated && <p className="mt-3 text-xs text-ink-3">Visits from before this report existed are worked out from sign-ins and actions, so real use was probably higher.</p>}
    </>
  )
}

const COPYING: Record<string, string> = { off: 'not copying', shadow: 'watch only', paper: 'copying to practice', live: 'copying to MetaTrader' }

function Line({ left, children }: { left: ReactNode; children: ReactNode }) {
  return <div className="flex items-center justify-between gap-3"><span className="min-w-0 truncate">{left}</span><span className="shrink-0">{children}</span></div>
}

function Reasons({ title, rows }: { title: string; rows: { reason: string; n: number }[] }) {
  if (!rows.length) return null
  return (
    <div>
      <p className="mb-1.5 font-semibold">{title}</p>
      <ul className="space-y-1.5">{rows.map((r) => <li key={r.reason} className="flex justify-between gap-3"><span className="min-w-0 break-words text-ink-2">{r.reason}</span><b className="tabular">{r.n}×</b></li>)}</ul>
    </div>
  )
}

/** Two rows of squares: when they were in the app, and when trades were copied for them. */
function Days({ days }: { days: Report['days'] }) {
  const label = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
  const top = Math.max(1, ...days.map((d) => d.trades))
  const row = (name: string, cell: (d: Report['days'][number]) => { fill: number; color: string; text: string }) => (
    <div className="flex items-center gap-3">
      <span className="w-14 shrink-0 text-xs text-ink-3">{name}</span>
      <div className="grid flex-1 gap-[2px] sm:gap-1" style={{ gridTemplateColumns: `repeat(${days.length}, minmax(0, 1fr))` }}>
        {days.map((d) => {
          const c = cell(d)
          return <span key={d.day} role="img" aria-label={`${label(d.day)}: ${c.text}`} title={`${label(d.day)}: ${c.text}`} className="h-7 rounded-[4px] bg-surface-2"
            style={c.fill ? { background: `color-mix(in oklab, ${c.color} ${Math.round(35 + 65 * c.fill)}%, var(--surface-2))` } : undefined} />
        })}
      </div>
    </div>
  )
  return (
    <div className="space-y-2">
      {row('In the app', (d) => ({ fill: d.visits ? Math.min(1, d.minutes / 60) || 0.01 : 0, color: 'var(--brand)', text: d.visits ? `${d.visits} ${d.visits === 1 ? 'visit' : 'visits'}${d.minutes ? `, ${duration(d.minutes)}` : ''}` : 'not in the app' }))}
      {row('Trades', (d) => ({ fill: d.trades / top, color: 'var(--up)', text: `${d.trades} copied${d.failed ? `, ${d.failed} failed orders` : ''}` }))}
      <div className="flex justify-between pl-17 text-xs text-ink-3"><span>{label(days[0].day)}</span><span>darker means more</span><span>today</span></div>
    </div>
  )
}

const DOT: Record<Entry['tone'], string> = { neutral: 'bg-ink-3', up: 'bg-up', down: 'bg-down', warn: 'bg-warn' }

function Timeline({ id, days }: { id: string; days: string }) {
  const [show, setShow] = useState('all')
  const q = useInfiniteQuery({
    queryKey: ['admin', 'member', id, days, 'timeline', show],
    initialPageParam: '',
    queryFn: ({ pageParam }) => api<{ entries: Entry[]; more: boolean }>(`admin/members/${id}/timeline?${new URLSearchParams({ days, tz, show, ...(pageParam ? { before: pageParam } : {}) })}`),
    getNextPageParam: (last) => (last.more ? last.entries.at(-1)?.at : undefined),
  })
  const byDay: [string, Entry[]][] = []
  for (const e of q.data?.pages.flatMap((p) => p.entries) ?? []) {
    const day = new Date(e.at).toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' })
    if (byDay.at(-1)?.[0] === day) byDay.at(-1)![1].push(e)
    else byDay.push([day, [e]])
  }
  return (
    <Panel title="Timeline">
      <div className="mb-4 sm:max-w-md"><Tabs value={show} options={[['all', 'All'], ['app', 'In the app'], ['trades', 'Trades'], ['problems', 'Problems']]} onChange={setShow} /></div>
      {q.error ? <ErrorNote>Could not load the timeline.</ErrorNote> : !q.data ? <Spinner /> : !byDay.length ? <p className="text-sm text-ink-3">Nothing {inPeriod(days)}.</p> : (
        <div className="space-y-5">
          {byDay.map(([day, entries]) => (
            <section key={day}>
              <h3 className="mb-1 text-sm font-semibold">{day}</h3>
              <ul className="divide-y divide-line text-sm">
                {entries.map((e, i) => (
                  <li key={i} className="flex gap-3 py-2.5">
                    <span className="w-18 shrink-0 whitespace-nowrap text-ink-3 tabular">{new Date(e.at).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })}</span>
                    <span className={clsx('mt-1.5 size-2 shrink-0 rounded-full', DOT[e.tone])} />
                    <span className="min-w-0 flex-1"><span className="font-semibold">{e.title}</span>{e.note && <span className="block break-words text-ink-2">{e.note}</span>}</span>
                  </li>
                ))}
              </ul>
            </section>
          ))}
          {q.hasNextPage && <Button variant="soft" block busy={q.isFetchingNextPage} onClick={() => q.fetchNextPage()}>Show older</Button>}
        </div>
      )}
    </Panel>
  )
}
