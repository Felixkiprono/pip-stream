import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { ChevronDown, ChevronRight, FlaskConical, Flag, Image, Triangle } from 'lucide-react'
import { Fragment, useState, type ReactNode } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { Page } from '../../components/AppShell'
import { openFeedback } from '../../components/Feedback'
import { Badge, Button, Card, Spinner } from '../../components/ui'
import { api, put } from '../../lib/api'
import { money, price, toDate } from '../../lib/format'
import type { Position, TradeAccount, TradeList } from '../../lib/types'
import { dayLabel, IgnoredNote, IgnoredWhy, OUTCOME_TABS, OUTCOMES, type List as HistoryList, type Row as SignalRow } from './History'

/**
 * Three compact logs over the data PipStream already records:
 *   Signal log   every signal and its outcome     (GET history, the Activity query)
 *   Trade log    one row per trade, day totals    (GET trades, the Trades query)
 *   Position log trades grouped by their signal   (GET positions)
 *   Parsing log  posts that were NOT copied, why, and "try it"  (GET history?status=ignored)
 * Each row opens the existing detail: a signal's step-by-step trace or a trade's story.
 */

const tz = Intl.DateTimeFormat().resolvedOptions().timeZone
const time = (iso: string) => toDate(iso).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
const dayKey = (iso: string) => toDate(iso).toLocaleDateString('en-CA')

/** Tab chips with counts. Shared by the logs, Activity and Trades. */
export function Chips({ items, value, onChange, label }: { items: [string, ReactNode, number?][]; value: string; onChange: (v: string) => void; label: string }) {
  return (
    <div role="tablist" aria-label={label} className="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1">
      {items.map(([k, l, n]) => (
        <button key={k} role="tab" aria-selected={value === k} onClick={() => onChange(k)}
          className={clsx('inline-flex h-9 shrink-0 items-center gap-1.5 rounded-xl px-3 text-sm font-semibold', value === k ? 'bg-ink text-bg' : 'bg-surface-2 text-ink-2')}>
          {l}{n != null && <span className={clsx('tabular', value === k ? 'opacity-70' : 'text-ink-3')}>{n}</span>}
        </button>
      ))}
    </div>
  )
}

/** "All accounts" plus one chip per account, shown only when there is a choice. */
export function AccountChips({ accounts, value, onChange }: { accounts?: (TradeAccount & { id: string })[]; value: string; onChange: (v: string) => void }) {
  if (!accounts || accounts.length < 2) return null
  return (
    <Chips label="Account" value={value} onChange={onChange} items={[['', 'All accounts'], ...accounts.map((a) => [a.id, (
      <>{a.label ?? 'Broker'}<span className={clsx('text-[11px] font-bold uppercase', value === a.id ? 'opacity-70' : a.practice ? 'text-ink-3' : 'text-brand')}>{a.practice ? 'Practice' : 'Broker'}</span></>
    )] as [string, ReactNode])]} />
  )
}

/** Query-string state, so a filtered log can be linked to and survives a reload. */
function useParam(key: string): [string, (v: string) => void] {
  const [params, setParams] = useSearchParams()
  return [params.get(key) ?? '', (v) => {
    const n = new URLSearchParams(params)
    if (v) n.set(key, v)
    else n.delete(key)
    setParams(n, { replace: true })
  }]
}

function Side({ side, symbol }: { side: string | null; symbol: string | null }) {
  const buy = side === 'buy'
  return (
    <span className="inline-flex items-center gap-1.5 font-semibold">
      {side && <Triangle className={clsx('size-2.5', buy ? 'fill-up text-up' : 'rotate-180 fill-down text-down')} aria-label={buy ? 'Buy' : 'Sell'} />}
      {symbol ?? '—'}
    </span>
  )
}

function Pnl({ v, className }: { v: number | null | undefined; className?: string }) {
  if (v == null) return <span className="text-ink-3">—</span>
  return <span className={clsx('font-semibold tabular', v >= 0 ? 'text-up' : 'text-down', className)}>{money(v, '')}</span>
}

function DayRow({ cols, iso, extra }: { cols: number; iso: string; extra?: ReactNode }) {
  return (
    <tr className="bg-surface-2/60">
      <th colSpan={cols} scope="rowgroup" className="px-3 py-1.5 text-left text-xs font-semibold text-ink-3">
        <span className="flex items-baseline gap-2"><span className="tracking-wide uppercase">{dayLabel(iso)}</span>{extra}</span>
      </th>
    </tr>
  )
}

function Older({ q }: { q: { hasNextPage: boolean; isFetchingNextPage: boolean; fetchNextPage: () => unknown } }) {
  if (!q.hasNextPage) return null
  return <Button variant="soft" block busy={q.isFetchingNextPage} onClick={() => q.fetchNextPage()}>Show older</Button>
}

const th = 'p-3 font-semibold whitespace-nowrap'

/* ------------------------------------------------------------------ Signal log */

export function SignalLog() {
  const nav = useNavigate()
  const [status, setStatus] = useParam('status')
  const [account, setAccount] = useParam('account')
  const qs = new URLSearchParams(Object.entries({ status, account }).filter(([, v]) => v)).toString()
  const q = useInfiniteQuery({
    queryKey: ['history', 'log', qs],
    queryFn: ({ pageParam }) => api<HistoryList>(`history?${qs}&page=${pageParam}`),
    initialPageParam: 1,
    getNextPageParam: (l) => (l.more ? l.page + 1 : undefined),
    placeholderData: (p) => p,
  })
  const first = q.data?.pages[0]
  const rows: SignalRow[] = q.data?.pages.flatMap((p) => p.rows) ?? []
  return (
    <Page title="Signal log">
      <p className="text-[15px] text-ink-2">Every signal PipStream read from your channels and what happened to it. Open one for its step-by-step trace.</p>
      <AccountChips accounts={first?.accounts.map((a) => ({ id: a.id, label: a.label, practice: a.kind === 'practice' }))} value={account} onChange={setAccount} />
      <Chips label="Outcome" value={status} onChange={setStatus} items={OUTCOME_TABS.map(([k, l]) => [k, l, first?.counts?.[k || 'all']])} />
      {status === 'ignored' && <IgnoredNote />}
      {!first ? <Spinner /> : !rows.length ? (
        <Card><p className="py-6 text-center text-ink-3">{status || account ? 'No signals here.' : 'No signals yet. Follow a channel, or send a test signal from Channels → Test.'}</p></Card>
      ) : (
        <Card className="overflow-x-auto p-0">
          <table className="w-full min-w-[600px] text-sm">
            <caption className="sr-only">Signals, newest first</caption>
            <thead className="border-b border-line text-left text-xs text-ink-3">
              <tr><th className={th}>Time</th><th className={th}>Channel</th><th className={th}>Signal</th><th className={clsx(th, 'text-right')}>Targets</th><th className={th}>Status</th></tr>
            </thead>
            <tbody className="divide-y divide-line">
              {rows.map((r, i) => {
                const [label, tone] = OUTCOMES[r.outcome] ?? [r.outcome, 'neutral']
                return (
                  <Fragment key={r.id}>
                    {(i === 0 || dayKey(rows[i - 1].at) !== dayKey(r.at)) && <DayRow cols={5} iso={r.at} />}
                    <tr className="cursor-pointer hover:bg-surface-2" onClick={() => nav(`/app/activity/${r.id}`)}>
                      <td className="p-3 text-ink-3 tabular">{time(r.at)}</td>
                      <td className="max-w-[160px] truncate p-3 text-ink-2">{r.channel}</td>
                      <td className="p-3"><Link to={`/app/activity/${r.id}`} onClick={(e) => e.stopPropagation()}><Side side={r.side} symbol={r.symbol} /></Link></td>
                      <td className="p-3 text-right whitespace-nowrap tabular">
                        {r.tps?.length ? <b>{r.tps.length} TP</b> : <span className="text-ink-3">no TP</span>}
                        <span className="text-ink-3"> · {r.sl != null ? `SL ${price(r.sl)}` : 'no SL'}</span>
                      </td>
                      <td className="p-3"><Badge tone={tone}>{label}</Badge>{r.ignored && <IgnoredWhy i={r.ignored} />}</td>
                    </tr>
                  </Fragment>
                )
              })}
            </tbody>
          </table>
        </Card>
      )}
      <Older q={q} />
    </Page>
  )
}

/* ------------------------------------------------------------------ Parsing log */

const PARSE_TABS: [string, string][] = [['missed', 'Missed signals'], ['chatter', 'Chat & promos'], ['', 'All']]

/**
 * Posts from your channels that PipStream did not copy, each with the reason in plain words and
 * the text it read. "Try it" opens the post in the Sandbox parser (nothing is traded there).
 */
export function ParsingLog() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('show') ?? 'missed'
  const [channel, setChannel] = useParam('channel')
  const qs = new URLSearchParams(Object.entries({ status: 'ignored', ignored: tab, channel }).filter(([, v]) => v)).toString()
  const q = useInfiniteQuery({
    queryKey: ['history', 'parsing', qs],
    queryFn: ({ pageParam }) => api<HistoryList>(`history?${qs}&page=${pageParam}`),
    initialPageParam: 1,
    getNextPageParam: (l) => (l.more ? l.page + 1 : undefined),
    placeholderData: (p) => p,
  })
  const first = q.data?.pages[0]
  const rows: SignalRow[] = q.data?.pages.flatMap((p) => p.rows) ?? []
  const counts: Record<string, number | undefined> = { missed: first?.counts?.missed, chatter: first?.counts?.chatter, '': first?.counts?.ignored }
  const setTab = (v: string) => { const n = new URLSearchParams(params); n.set('show', v); setParams(n, { replace: true }) }
  // "turn off noise": chat, promo and result posts stay out of the logs (Settings → Logs too)
  const qc = useQueryClient()
  const hidden = !!first?.hide_noise
  const [busy, setBusy] = useState(false)
  const setNoise = async (hide: boolean) => {
    setBusy(true)
    try {
      await put('settings', { hide_noise: hide })
      await qc.invalidateQueries({ queryKey: ['history'] })
      qc.invalidateQueries({ queryKey: ['settings'] })
      if (hide && tab === 'chatter') setTab('missed')
    } finally { setBusy(false) }
  }
  return (
    <Page title="Parsing log">
      <p className="text-[15px] text-ink-2">
        Posts from your channels that PipStream read but didn't copy, and why. Channels post lots that isn't a trade, and PipStream only copies a post when it is clear and safe to.
        Think one was a real signal? <b className="text-ink">Try it</b> in the parser to see exactly how it reads, or <b className="text-ink">Report</b> it and we'll teach PipStream that format.
      </p>
      <Chips label="Show" value={tab} onChange={setTab} items={PARSE_TABS.filter(([k]) => !(hidden && k === 'chatter')).map(([k, l]) => [k, l, counts[k]])} />
      {first && (hidden ? (
        <p className="text-sm text-ink-3">Chat & promo posts are hidden. <button disabled={busy} className="font-semibold text-brand" onClick={() => setNoise(false)}>Show them again</button></p>
      ) : tab === 'chatter' && (
        <p className="text-sm text-ink-3">Don't need these? <button disabled={busy} className="font-semibold text-brand" onClick={() => setNoise(true)}>Hide chat & promo posts</button> from your logs. Missed signals are always shown.</p>
      ))}
      {!!first?.channels.length && first.channels.length > 1 && (
        <Chips label="Channel" value={channel} onChange={setChannel} items={[['', 'All channels'], ...first.channels.map((c) => [c.id, c.title] as [string, string])]} />
      )}
      {!first ? <Spinner /> : !rows.length ? (
        <Card><p className="py-6 text-center text-ink-3">{tab === 'missed' ? 'No missed signals. Every post that looked like a trade was copied or handled by your rules.' : 'Nothing here yet.'}</p></Card>
      ) : (
        <div className="space-y-3">
          {rows.map((r, i) => (
            <Fragment key={r.id}>
              {(i === 0 || dayKey(rows[i - 1].at) !== dayKey(r.at)) && <h3 className="px-1 pt-1 text-xs font-semibold tracking-wide text-ink-3 uppercase">{dayLabel(r.at)}</h3>}
              <MissedPost r={r} />
            </Fragment>
          ))}
        </div>
      )}
      <Older q={q} />
    </Page>
  )
}

function MissedPost({ r }: { r: SignalRow }) {
  const i = r.ignored
  const [open, setOpen] = useState(false)
  const text = (r.text ?? '').trim()
  const long = text.split('\n').length > 6 || text.length > 320
  // a post with only media carries a note like "(a sticker)" in place of text: nothing to try
  const note = /^\(.*\)$/.test(text)
  const tryIt = `/app/sandbox?${new URLSearchParams({ text: text.slice(0, 2000), channel: r.channel_id }).toString()}`
  return (
    <Card className="space-y-3">
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
        <span className="font-semibold">{r.channel ?? 'Channel'}</span>
        <span className="text-ink-3 tabular">{time(r.at)}</span>
        {i?.from_photo && <Badge tone="neutral"><Image className="-mt-0.5 mr-1 inline size-3.5" />From a picture</Badge>}
        <span className="ml-auto"><Badge tone={i?.not_a_trade ? 'neutral' : 'warn'}>{i?.title ?? 'Not copied'}</Badge></span>
      </div>
      {text ? (
        <div>
          <pre className={clsx('rounded-xl bg-surface-2 p-3 font-mono text-[13px] whitespace-pre-wrap break-words text-ink-2', !open && long && 'max-h-36 overflow-hidden')}>{text}</pre>
          {long && <button className="mt-1 text-xs font-semibold text-brand" onClick={() => setOpen(!open)}>{open ? 'Show less' : 'Show the whole post'}</button>}
        </div>
      ) : <p className="rounded-xl bg-surface-2 p-3 text-sm text-ink-3">No text in this post.</p>}
      {i && (
        <div className="text-sm">
          <p className="text-ink-2">{i.why}</p>
          {i.tip && <p className="mt-1 text-ink-3">{i.tip}</p>}
        </div>
      )}
      <div className="flex flex-wrap gap-2">
        {text && !note && <Link to={tryIt} className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-brand-soft px-3 text-sm font-semibold text-brand"><FlaskConical className="size-4" /> Try it in the parser</Link>}
        {!i?.not_a_trade && (
          <button className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-surface-2 px-3 text-sm font-semibold text-ink-2"
            onClick={() => openFeedback({ category: 'signals', kind: 'problem', signalId: r.id, prompt: 'This post was a real signal but wasn\'t copied. Tell us what it should have done.' })}>
            <Flag className="size-4" /> Report
          </button>
        )}
        <Link to={`/app/activity/${r.id}`} className="inline-flex h-9 items-center gap-0.5 px-1 text-sm font-semibold text-ink-3">Details <ChevronRight className="size-4" /></Link>
      </div>
    </Card>
  )
}

/* ------------------------------------------------------------------ Trade log */

function tradeOutcome(t: Position): [string, 'up' | 'down' | 'brand' | 'neutral'] {
  if (t.status === 'open') return ['Open', 'brand']
  if (t.profit == null) return ['Closed', 'neutral']
  return t.profit > 0 ? ['Won', 'up'] : t.profit < 0 ? ['Lost', 'down'] : ['Even', 'neutral']
}

export function TradeLog() {
  const nav = useNavigate()
  const [status, setStatus] = useParam('status')
  const [account, setAccount] = useParam('account')
  const qs = new URLSearchParams(Object.entries({ status, account, tz }).filter(([, v]) => v)).toString()
  const q = useInfiniteQuery({
    queryKey: ['trades', 'log', qs],
    queryFn: ({ pageParam }) => api<TradeList>(`trades?${qs}&page=${pageParam}`),
    initialPageParam: 1,
    getNextPageParam: (l) => l.next ?? undefined,
    refetchInterval: 15_000,
    placeholderData: (p) => p,
  })
  const pages = q.data?.pages ?? []
  const first = pages[0]
  const rows = pages.flatMap((p) => p.trades)
  const days = new Map(pages.flatMap((p) => p.days).map((d) => [d.day, d]))
  const at = (t: Position) => (status === 'closed' && t.closed_at ? t.closed_at : t.opened_at)
  const c = first?.counts
  return (
    <Page title="Trade log">
      <p className="text-[15px] text-ink-2">Every trade PipStream placed for you, by day. Open one for the signal and orders behind it.</p>
      <AccountChips accounts={first?.accounts} value={account} onChange={setAccount} />
      <Chips label="Status" value={status} onChange={setStatus} items={[['', 'All', c && c.open + c.closed], ['open', 'Open', c?.open], ['closed', 'Closed', c?.closed]]} />
      {!first ? <Spinner /> : !rows.length ? (
        <Card><p className="py-6 text-center text-ink-3">No trades here yet.</p></Card>
      ) : (
        <Card className="overflow-x-auto p-0">
          <table className="w-full min-w-[720px] text-sm">
            <caption className="sr-only">Trades, newest first</caption>
            <thead className="border-b border-line text-left text-xs text-ink-3">
              <tr><th className={th}>Time</th><th className={th}>Channel</th><th className={th}>Symbol</th><th className={clsx(th, 'text-right')}>Lots</th>
                <th className={clsx(th, 'text-right')}>Entry</th><th className={clsx(th, 'text-right')}>Exit</th><th className={clsx(th, 'text-right')}>P&amp;L</th>
                <th className={th}>Outcome</th><th className={th}>Ticket</th></tr>
            </thead>
            <tbody className="divide-y divide-line">
              {rows.map((t, i) => {
                const d = days.get(dayKey(at(t)))
                const [label, tone] = tradeOutcome(t)
                return (
                  <Fragment key={t.id}>
                    {(i === 0 || dayKey(at(rows[i - 1])) !== dayKey(at(t))) && (
                      <DayRow cols={9} iso={at(t)} extra={d && <>
                        <span className="tabular">{d.trades} {d.trades === 1 ? 'trade' : 'trades'}</span>
                        <Pnl v={d.profit} className="ml-auto text-xs" />
                      </>} />
                    )}
                    <tr className="cursor-pointer hover:bg-surface-2" onClick={() => nav(`/app/trades/${t.id}`)}>
                      <td className="p-3 text-ink-3 tabular">{time(at(t))}</td>
                      <td className="max-w-[140px] truncate p-3 text-ink-2">{t.channel}</td>
                      <td className="p-3 whitespace-nowrap"><Side side={t.side} symbol={t.symbol} />{t.tp_index ? <span className="ml-1.5 text-xs text-ink-3">TP{t.tp_index}</span> : null}</td>
                      <td className="p-3 text-right tabular">{t.volume}</td>
                      <td className="p-3 text-right tabular">{price(t.open_price)}</td>
                      <td className="p-3 text-right tabular">{t.status === 'closed' ? price(t.close_price) : <span className="text-ink-3">—</span>}</td>
                      <td className="p-3 text-right"><Pnl v={t.profit} /></td>
                      <td className="p-3"><Badge tone={tone}>{label}</Badge></td>
                      <td className="p-3 text-xs whitespace-nowrap text-ink-3 tabular">
                        {t.account?.practice ? 'Practice' : `#${t.ticket}`}
                      </td>
                    </tr>
                  </Fragment>
                )
              })}
            </tbody>
          </table>
        </Card>
      )}
      <Older q={q} />
    </Page>
  )
}

/* ------------------------------------------------------------------ Position log */

type Group = { signal_id: string; symbol: string | null; side: string | null; channel: string | null; at: string; positions: number; open: number; profit: number | null; legs: Position[] }
type GroupList = { groups: Group[]; counts: { all: number; open: number; closed: number }; accounts: (TradeAccount & { id: string })[]; next: number | null }

function GroupRow({ g }: { g: Group }) {
  const [open, setOpen] = useState(false)
  return (
    <li>
      <button className="flex w-full items-center gap-3 px-3 py-2.5 text-left text-sm hover:bg-surface-2" aria-expanded={open} onClick={() => setOpen(!open)}>
        {open ? <ChevronDown className="size-4 shrink-0 text-ink-3" /> : <ChevronRight className="size-4 shrink-0 text-ink-3" />}
        <Side side={g.side} symbol={g.symbol} />
        <span className="min-w-0 flex-1 truncate text-xs text-ink-3">
          {g.positions} {g.positions === 1 ? 'position' : 'positions'}
          {g.open ? <> · <span className="font-semibold text-brand">{g.open} open</span></> : ' · all closed'}
          {g.channel && ` · ${g.channel}`}
        </span>
        <span className="hidden text-xs text-ink-3 tabular sm:inline">{dayLabel(g.at)} {time(g.at)}</span>
        <Pnl v={g.profit} className="w-20 text-right" />
      </button>
      {open && (
        <div className="border-t border-line bg-surface-2/40 px-3 pt-1 pb-3 pl-10">
          <table className="w-full text-xs">
            <thead className="text-left text-ink-3"><tr><th className="py-1.5 font-semibold">Leg</th><th className="py-1.5 font-semibold">Lots</th><th className="py-1.5 text-right font-semibold">Entry</th><th className="py-1.5 text-right font-semibold">Exit</th><th className="py-1.5 text-right font-semibold">P&amp;L</th><th className="py-1.5 pl-3 font-semibold">Status</th></tr></thead>
            <tbody className="divide-y divide-line">
              {g.legs.map((p) => (
                <tr key={p.id}>
                  <td className="py-1.5"><Link to={`/app/trades/${p.id}`} className="font-semibold text-brand">{p.tp_index ? `TP${p.tp_index}` : 'Trade'}</Link> <span className="text-ink-3">{p.account?.practice ? 'Practice' : `#${p.ticket}`}</span></td>
                  <td className="py-1.5 tabular">{p.volume}</td>
                  <td className="py-1.5 text-right tabular">{price(p.open_price)}</td>
                  <td className="py-1.5 text-right tabular">{p.status === 'closed' ? price(p.close_price) : '—'}</td>
                  <td className="py-1.5 text-right"><Pnl v={p.profit} /></td>
                  <td className="py-1.5 pl-3"><Badge tone={p.status === 'open' ? 'brand' : 'neutral'}>{p.status === 'open' ? 'Open' : 'Closed'}</Badge></td>
                </tr>
              ))}
            </tbody>
          </table>
          <Link to={`/app/activity/${g.signal_id}`} className="mt-2 inline-flex items-center gap-0.5 text-xs font-semibold text-brand">Inspect the signal <ChevronRight className="size-3.5" /></Link>
        </div>
      )}
    </li>
  )
}

export function PositionLog() {
  const [status, setStatus] = useParam('status')
  const [account, setAccount] = useParam('account')
  const qs = new URLSearchParams(Object.entries({ status, account }).filter(([, v]) => v)).toString()
  const q = useInfiniteQuery({
    queryKey: ['trades', 'positions', qs],
    queryFn: ({ pageParam }) => api<GroupList>(`positions?${qs}&page=${pageParam}`),
    initialPageParam: 1,
    getNextPageParam: (l) => l.next ?? undefined,
    refetchInterval: 15_000,
    placeholderData: (p) => p,
  })
  const first = q.data?.pages[0]
  const groups = q.data?.pages.flatMap((p) => p.groups) ?? []
  const c = first?.counts
  return (
    <Page title="Position log">
      <p className="text-[15px] text-ink-2">Your positions grouped by the signal that opened them. A signal stays open while any of its legs is open.</p>
      <AccountChips accounts={first?.accounts} value={account} onChange={setAccount} />
      <Chips label="Status" value={status} onChange={setStatus} items={[['', 'All', c?.all], ['open', 'Open', c?.open], ['closed', 'Closed', c?.closed]]} />
      {!first ? <Spinner /> : !groups.length ? (
        <Card><p className="py-6 text-center text-ink-3">No positions here yet.</p></Card>
      ) : (
        <Card className="p-0"><ul className="divide-y divide-line">{groups.map((g) => <GroupRow key={g.signal_id} g={g} />)}</ul></Card>
      )}
      <Older q={q} />
    </Page>
  )
}
