import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { ChevronRight, TriangleAlert, X } from 'lucide-react'
import { Fragment, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Page } from '../../components/AppShell'
import { Badge, Button, Card, ErrorNote, Spinner } from '../../components/ui'
import { api, post } from '../../lib/api'
import { money, toDate } from '../../lib/format'
import type { FailedOrder, Position, TradeList } from '../../lib/types'
import { dayLabel } from './History'
import { AccountChips } from './Logs'
import { PositionRow, stamp } from './Home'

const TABS = { open: 'Open', closed: 'Closed', failed: 'Failed' } as const

function FailedRow({ o }: { o: FailedOrder }) {
  return (
    <li className="flex items-start gap-3 py-3">
      <span className="grid size-10 shrink-0 place-items-center rounded-2xl bg-down-soft text-down">
        <TriangleAlert className="size-5" />
      </span>
      <span className="min-w-0 flex-1">
        <span className="flex items-center gap-2 font-semibold">
          {o.symbol ?? '—'}
          {o.side && <span className="text-xs font-bold text-ink-3 uppercase">{o.side}</span>}
          {o.action !== 'open' && <span className="text-xs font-medium text-ink-3">{o.action === 'close' ? 'Closing' : 'Changing stop or target'}</span>}
        </span>
        <span className="block text-sm text-down">{o.error ?? o.status}</span>
        <span className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-3 tabular">
          {o.account.practice ? <Badge>Practice</Badge> : <Badge tone="brand">{o.account.label ?? 'Broker'}</Badge>}
          <span>{stamp(o.created_at)}</span>
        </span>
      </span>
    </li>
  )
}

function CloseButton({ p, onDone }: { p: Position; onDone: (err?: string) => void }) {
  const [busy, setBusy] = useState(false)
  return (
    <Button
      variant="danger"
      busy={busy}
      className="min-h-10 shrink-0 px-3 text-sm"
      onClick={async () => {
        setBusy(true)
        try {
          await post(`trades/${p.id}/close`)
          onDone()
        } catch (e) {
          onDone((e as Error).message)
        } finally {
          setBusy(false)
        }
      }}
    >
      Close
    </Button>
  )
}

/** The algorithm's half by hand. Only on trades it manages, and only for accounts that have it. */
function TakeHalf({ p, onDone }: { p: Position; onDone: (err?: string) => void }) {
  const [state, setState] = useState<'idle' | 'busy' | 'sent'>('idle')
  return (
    <Button
      variant="soft"
      block
      busy={state === 'busy'}
      disabled={state === 'sent'}
      className="my-1 min-h-10 text-sm"
      onClick={async () => {
        if (!window.confirm('Close half of what is left, and move the stop loss on the rest to your entry price?')) return
        setState('busy')
        try {
          await post(`trades/${p.id}/take-half`)
          setState('sent')
          setTimeout(() => { setState('idle'); onDone() }, 5000)
        } catch (e) {
          setState('idle')
          onDone((e as Error).message)
        }
      }}
    >
      {state === 'sent' ? 'Closing half…' : 'Take half now'}
    </Button>
  )
}

const tz = Intl.DateTimeFormat().resolvedOptions().timeZone
/** The trade's day in the browser's time zone (YYYY-MM-DD), matching the server's day totals. */
const dayKey = (iso: string) => toDate(iso).toLocaleDateString('en-CA')

/** Consecutive legs of one signal, kept together under the signal they came from. */
function groups(rows: Position[]): Position[][] {
  const out: Position[][] = []
  for (const p of rows) {
    const last = out[out.length - 1]
    if (last && p.signal_id && last[0].signal_id === p.signal_id) last.push(p)
    else out.push([p])
  }
  return out
}

export default function Trades() {
  const qc = useQueryClient()
  const [params, setParams] = useSearchParams()
  const [err, setErr] = useState('')
  const [closingAll, setClosingAll] = useState(false)
  const done = (e?: string) => {
    setErr(e ?? '')
    qc.invalidateQueries({ queryKey: ['trades'] })
    qc.invalidateQueries({ queryKey: ['home'] })
  }
  const tab = (params.get('tab') as keyof typeof TABS) in TABS ? (params.get('tab') as keyof typeof TABS) : 'open'
  const account = params.get('account') ?? ''
  const signal = params.get('signal') ?? ''
  const setParam = (k: string, v: string) => {
    const n = new URLSearchParams(params)
    if (v) n.set(k, v)
    else n.delete(k)
    setParams(n, { replace: true })
  }
  const qs = new URLSearchParams(Object.entries({ status: tab === 'failed' ? '' : tab, account, signal, tz }).filter(([, v]) => v)).toString()
  const q = useInfiniteQuery({
    queryKey: ['trades', qs],
    queryFn: ({ pageParam }) => api<TradeList>(`trades?${qs}&page=${pageParam}`),
    initialPageParam: 1,
    getNextPageParam: (last) => last.next ?? undefined,
    refetchInterval: 15_000,
    placeholderData: (p) => p,
  })
  const pages = q.data?.pages ?? []
  const first = pages[0]
  const rows = tab === 'failed' ? [] : pages.flatMap((p) => p.trades).filter((t) => t.status === tab)
  const days = new Map(pages.flatMap((p) => p.days).map((d) => [d.day, d]))
  const failed = first?.failed ?? []
  const many = (first?.accounts.length ?? 0) > 1 // with one account, saying which on every row is noise
  const practiceOpen = rows.filter((t) => t.status === 'open' && t.account?.practice).length
  const at = (p: Position) => (tab === 'closed' && p.closed_at ? p.closed_at : p.opened_at)
  const close = (p: Position) => (p.status === 'open' && p.account?.practice ? <CloseButton p={p} onDone={done} /> : undefined)

  return (
    <Page title="Trades">
      <AccountChips accounts={first?.accounts} value={account} onChange={(v) => setParam('account', v)} />
      {signal && (
        <div className="flex items-center gap-2 rounded-2xl bg-brand-soft px-3 py-2 text-sm">
          <span className="min-w-0 flex-1 text-ink-2">Trades from one signal.</span>
          <Link to={`/app/signals/${signal}`} className="inline-flex items-center gap-0.5 font-semibold text-brand">See the signal <ChevronRight className="size-4" /></Link>
          <button aria-label="Show all trades" className="grid size-8 place-items-center rounded-lg text-ink-3 hover:bg-surface" onClick={() => setParam('signal', '')}><X className="size-4" /></button>
        </div>
      )}
      <div className="grid grid-cols-3 rounded-2xl bg-surface-2 p-1">
        {(Object.keys(TABS) as (keyof typeof TABS)[]).map((t) => (
          <button key={t} onClick={() => setParam('tab', t === 'open' ? '' : t)} className={clsx('h-10 rounded-xl text-[15px] font-semibold', tab === t ? 'bg-surface shadow-card' : 'text-ink-3')}>
            {TABS[t]}{first && <span className="ml-1.5 text-sm font-medium text-ink-3 tabular">{first.counts[t]}</span>}
          </button>
        ))}
      </div>
      <ErrorNote>{err}</ErrorNote>
      {tab === 'open' && practiceOpen > 1 && (
        <Button
          variant="soft"
          block
          busy={closingAll}
          onClick={async () => {
            setClosingAll(true)
            try {
              await post('trades/close-practice')
              done()
            } catch (e) {
              done((e as Error).message)
            } finally {
              setClosingAll(false)
            }
          }}
        >
          Close all {practiceOpen} practice trades
        </Button>
      )}
      {q.isLoading ? (
        <Spinner />
      ) : tab === 'failed' ? (
        <>
        <Card className="py-1">
          {failed.length ? (
            <ul className="divide-y divide-line">{failed.map((o) => <FailedRow key={o.id} o={o} />)}</ul>
          ) : (
            <p className="py-8 text-center text-ink-3">No failed trades. All good.</p>
          )}
        </Card>
        <Link to="/app/parsing-log" className="flex items-center gap-3 rounded-3xl border border-line bg-surface p-4">
          <span className="flex-1">
            <span className="block font-semibold">Missing a signal?</span>
            <span className="block text-sm text-ink-3">See the posts we didn't copy, and why</span>
          </span>
          <ChevronRight className="size-5 text-ink-3" />
        </Link>
        </>
      ) : rows.length ? (
        <Card className="py-1">
          <ul className="divide-y divide-line">
            {groups(rows).map((g, i, all) => {
              const day = dayKey(at(g[0]))
              const t = days.get(day)
              const pnl = g.reduce((n, p) => n + (p.profit ?? 0), 0)
              return (
                <Fragment key={g[0].id}>
                  {(i === 0 || dayKey(at(all[i - 1][0])) !== day) && (
                    <li className="-mx-4 flex items-baseline gap-2 bg-surface-2/60 px-4 py-1.5 text-xs font-semibold text-ink-3">
                      <span className="tracking-wide uppercase">{dayLabel(at(g[0]))}</span>
                      {t && <span className="tabular">{t.trades} {t.trades === 1 ? 'trade' : 'trades'}</span>}
                      {t && <span className={clsx('ml-auto tabular', t.profit >= 0 ? 'text-up' : 'text-down')}>{tab === 'open' ? 'so far ' : ''}{money(t.profit, '')}</span>}
                    </li>
                  )}
                  {g.length === 1 ? (
                    <PositionRow p={g[0]} action={close(g[0])} showAccount={many} />
                  ) : (
                    <li className="py-1">
                      <Link to={`/app/signals/${g[0].signal_id}`} className="flex items-center gap-2 pt-2 text-xs font-semibold text-ink-3 hover:text-ink">
                        <span className="min-w-0 flex-1 truncate">One signal · {g.length} trades{g[0].channel ? ` · ${g[0].channel}` : ''}</span>
                        <span className={clsx('tabular', pnl >= 0 ? 'text-up' : 'text-down')}>{money(pnl, '')}</span>
                        <ChevronRight className="size-4" />
                      </Link>
                      <ul className="ml-3 border-l border-line pl-2">{g.map((p) => <PositionRow key={p.id} p={p} action={close(p)} showAccount={many} hideChannel />)}</ul>
                      {tab === 'open' && g[0].halving && <TakeHalf p={g[0]} onDone={done} />}
                    </li>
                  )}
                </Fragment>
              )
            })}
          </ul>
          {q.hasNextPage && (
            <Button variant="soft" block busy={q.isFetchingNextPage} className="my-2" onClick={() => q.fetchNextPage()}>Show older trades</Button>
          )}
        </Card>
      ) : (
        <Card className="py-1"><p className="py-8 text-center text-ink-3">No {tab} trades{account || signal ? ' here' : ' yet'}.</p></Card>
      )}
    </Page>
  )
}
