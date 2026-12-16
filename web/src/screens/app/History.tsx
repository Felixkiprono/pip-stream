import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { ChevronLeft, ChevronRight, Download, Info, MessageSquarePlus, Play, SkipForward } from 'lucide-react'
import { Fragment, useState } from 'react'
import { Link, useParams } from 'react-router'
import { Page, Section } from '../../components/AppShell'
import { openFeedback } from '../../components/Feedback'
import { Badge, Card, Spinner } from '../../components/ui'
import { api } from '../../lib/api'
import { money, price, toDate } from '../../lib/format'
import { stamp } from './Home'
import { Chips } from './Logs'

export type Row = {
  id: string; at: string; channel: string | null; channel_id: string; message_id: number; edit: number; kind: string | null; symbol: string | null; side: string | null
  entry: unknown; sl: number | null; tps: number[]; parser: string; parser_reason: string | null; outcome: string; reason: string | null
  ignored?: { title: string; why: string; tip: string | null; not_a_trade: boolean; from_photo: boolean } | null
  text?: string | null; ocr_confidence?: number | null
  legs: number; filled: number; failed: number; latency_ms: number | null; tickets: string[]; accounts: { label: string; kind: string }[]; trace_id: string | null
  closed_profit: number | null; positions?: { open: number; closed: number; open_profit: number | null }
}
export type List = { rows: Row[]; page: number; more: boolean; counts?: Record<string, number>; channels: { id: string; title: string }[]; accounts: { id: string; label: string; kind: string }[]; definitions: Record<string, string>; hide_noise?: boolean }

export const OUTCOMES: Record<string, [string, 'up' | 'down' | 'warn' | 'neutral' | 'brand']> = {
  executed: ['Filled', 'up'],
  partial: ['Partly filled', 'warn'],
  failed: ['Refused', 'down'],
  no_response: ['No answer', 'down'],
  submitted: ['Sent, waiting', 'brand'],
  skipped: ['Skipped by a rule', 'warn'],
  no_action: ['No action', 'neutral'],
  ignored: ['Not copied', 'neutral'],
}

const tz = Intl.DateTimeFormat().resolvedOptions().timeZone

/** Outcome tabs: the outcomes a customer acts on, each with its count under the other filters. */
export const OUTCOME_TABS: [string, string][] = [['', 'All'], ['executed', 'Filled'], ['failed', 'Refused'], ['skipped', 'Skipped'], ['submitted', 'Waiting'], ['no_action', 'No action'], ['ignored', 'Not copied']]

/** "Today", "Yesterday" or "Fri 11 Dec", in the browser's time zone. */
export function dayLabel(iso: string): string {
  const d = toDate(iso)
  const t = new Date()
  const y = new Date(t)
  y.setDate(t.getDate() - 1)
  if (d.toDateString() === t.toDateString()) return 'Today'
  if (d.toDateString() === y.toDateString()) return 'Yesterday'
  return d.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short', year: d.getFullYear() === t.getFullYear() ? undefined : 'numeric' })
}

/** The trades a signal opened, linking to them on the Trades page. */
function TradesLink({ r }: { r: Row }) {
  const p = r.positions
  if (!p || p.open + p.closed === 0) return null
  const pnl = p.closed ? r.closed_profit : p.open_profit
  return (
    <Link to={`/app/trades?signal=${r.id}&tab=${p.open ? 'open' : 'closed'}`} className="mt-0.5 block text-xs font-semibold text-brand tabular">
      {[p.open && `${p.open} open`, p.closed && `${p.closed} closed`].filter(Boolean).join(' · ')}
      {pnl != null && <span className={pnl >= 0 ? 'text-up' : 'text-down'}> {money(pnl, '')}</span>}
    </Link>
  )
}

/** Why a post wasn't copied: a short title, and the calm reason on hover / for screen readers. */
export function IgnoredWhy({ i }: { i: NonNullable<Row['ignored']> }) {
  return (
    <span className="mt-0.5 block max-w-[260px] text-xs" title={[i.why, i.tip].filter(Boolean).join(' ')}>
      <span className="font-semibold text-ink-2">{i.title}</span>
      <span className="block text-ink-3">{i.why}</span>
    </span>
  )
}

/** Shown above the "Not copied" list: what it is, without alarm. */
export function IgnoredNote() {
  return (
    <p className="rounded-2xl bg-surface-2 p-3 text-sm text-ink-2">
      Channels post plenty that isn't a trade: greetings, promos, results. PipStream only copies a post when it is clear and safe to,
      so each one here says why it was left alone. If a real signal ended up here, open it and tap <b>Report</b>, and we'll teach PipStream to read it.
    </p>
  )
}

/** Automation history: every signal from the channels you follow and what PipStream did with it. */
export default function History() {
  const [f, setF] = useState({ status: '', channel: '', account: '', symbol: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const qs = new URLSearchParams(Object.entries({ ...f, page: String(page) }).filter(([, v]) => v !== '')).toString()
  const q = useQuery({ queryKey: ['history', qs], queryFn: () => api<List>(`history?${qs}`), placeholderData: (p) => p })
  const set = (k: keyof typeof f, v: string) => { setF({ ...f, [k]: v }); setPage(1) }
  const exportUrl = (format: 'csv' | 'json') => `/api/v1/history/export?${new URLSearchParams(Object.entries({ ...f, format, tz }).filter(([k, v]) => v !== '' && k !== 'page')).toString()}`
  const d = q.data

  return (
    <Page title="Activity" right={
      <span className="flex gap-2">
        <a href={exportUrl('csv')} className="inline-flex h-10 items-center gap-1.5 rounded-2xl bg-brand-soft px-3 text-sm font-semibold text-brand"><Download className="size-4" /> CSV</a>
        <a href={exportUrl('json')} className="inline-flex h-10 items-center gap-1.5 rounded-2xl bg-surface-2 px-3 text-sm font-semibold text-ink-2">JSON</a>
      </span>
    }>
      <p className="text-[15px] text-ink-2">Every signal from the channels you follow, and exactly what PipStream did with it. Open one to see each step with its time.</p>
      <Chips label="Outcome" value={f.status} onChange={(v) => set('status', v)} items={OUTCOME_TABS.map(([k, l]) => [k, l, d?.counts?.[k || 'all']] as [string, string, number?])} />
      {f.status === 'ignored' && <IgnoredNote />}
      <Card className="grid grid-cols-2 gap-2 p-3 md:grid-cols-5">
        <Select label="Channel" value={f.channel} onChange={(v) => set('channel', v)} options={[['', 'All channels'], ...(d?.channels ?? []).map((c) => [c.id, c.title] as [string, string])]} />
        <Select label="Account" value={f.account} onChange={(v) => set('account', v)} options={[['', 'All accounts'], ...(d?.accounts ?? []).map((a) => [a.id, `${a.label} (${a.kind})`] as [string, string])]} />
        <label className="text-xs text-ink-3">Symbol<input className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink uppercase" value={f.symbol} onChange={(e) => set('symbol', e.target.value)} placeholder="XAUUSD" /></label>
        <label className="text-xs text-ink-3">From<input type="date" className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={f.from} onChange={(e) => set('from', e.target.value)} /></label>
        <label className="text-xs text-ink-3">To<input type="date" className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={f.to} onChange={(e) => set('to', e.target.value)} /></label>
      </Card>

      {!d ? <Spinner /> : (
        <Card className="overflow-x-auto p-0">
          {!d.rows.length ? (
            <p className="p-6 text-center text-ink-3">{f.status || f.channel || f.symbol ? 'Nothing matches these filters.' : 'No signals yet. Follow a channel, or send a test signal from Channels → Test.'}</p>
          ) : (
            <table className="w-full min-w-[640px] text-sm">
              <caption className="sr-only">Signals and outcomes, newest first</caption>
              <thead className="border-b border-line text-left text-xs text-ink-3">
                <tr><th className="p-3 font-semibold">Received</th><th className="p-3 font-semibold">Channel</th><th className="p-3 font-semibold">Signal</th><th className="p-3 font-semibold">Account</th><th className="p-3 font-semibold">Outcome</th><th className="p-3" /></tr>
              </thead>
              <tbody className="divide-y divide-line">
                {d.rows.map((r, i) => {
                  const [label, tone] = OUTCOMES[r.outcome] ?? [r.outcome, 'neutral']
                  const day = dayLabel(r.at)
                  return (
                    <Fragment key={r.id}>
                    {(i === 0 || dayLabel(d.rows[i - 1].at) !== day) && (
                      <tr className="bg-surface-2/60"><th colSpan={6} scope="rowgroup" className="px-3 py-1.5 text-left text-xs font-semibold tracking-wide text-ink-3 uppercase">{day}</th></tr>
                    )}
                    <tr className="hover:bg-surface-2">
                      <td className="p-3 whitespace-nowrap text-ink-3 tabular">{toDate(r.at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })}</td>
                      <td className="max-w-[140px] truncate p-3">{r.channel}</td>
                      <td className="p-3">
                        <span className="font-semibold">{r.symbol ?? '—'} <span className={r.side === 'buy' ? 'text-up' : 'text-down'}>{r.side?.toUpperCase()}</span></span>
                        <span className="block text-xs text-ink-3 tabular">{r.kind}{r.sl != null ? ` · SL ${price(r.sl)}` : ''}{r.tps?.length ? ` · TP ${r.tps.map(price).join('/')}` : ''}{r.edit ? ' · edit' : ''}</span>
                      </td>
                      <td className="p-3 text-xs">{r.accounts.map((a) => <span key={a.label} className="mr-1 inline-block"><Badge tone={a.kind === 'practice' ? 'neutral' : 'brand'}>{a.label}</Badge></span>)}</td>
                      <td className="p-3"><Badge tone={tone}>{label}</Badge>{r.ignored ? <IgnoredWhy i={r.ignored} /> : r.reason && <span className="mt-0.5 block max-w-[220px] truncate text-xs text-ink-3" title={r.reason}>{r.reason}</span>}<TradesLink r={r} /></td>
                      <td className="p-3 text-right"><Link to={`/app/activity/${r.id}`} className="inline-flex items-center gap-1 font-semibold text-brand">Inspect <ChevronRight className="size-4" /></Link></td>
                    </tr>
                    </Fragment>
                  )
                })}
              </tbody>
            </table>
          )}
        </Card>
      )}
      {d && (d.page > 1 || d.more) && (
        <div className="flex justify-center gap-2">
          <button disabled={page <= 1} onClick={() => setPage(page - 1)} className="inline-flex h-10 items-center gap-1 rounded-2xl bg-surface-2 px-3 text-sm font-semibold disabled:opacity-40"><ChevronLeft className="size-4" /> Newer</button>
          <button disabled={!d.more} onClick={() => setPage(page + 1)} className="inline-flex h-10 items-center gap-1 rounded-2xl bg-surface-2 px-3 text-sm font-semibold disabled:opacity-40">Older <ChevronRight className="size-4" /></button>
        </div>
      )}
      {d && (
        <details className="rounded-2xl border border-line bg-surface p-4 text-sm text-ink-2">
          <summary className="cursor-pointer font-semibold"><Info className="-mt-0.5 mr-1 inline size-4" />What the words mean</summary>
          <dl className="mt-3 grid gap-2 md:grid-cols-2">{Object.entries(d.definitions).map(([k, v]) => <div key={k}><dt className="font-semibold text-ink">{OUTCOMES[k]?.[0] ?? k}</dt><dd>{v}</dd></div>)}</dl>
          <p className="mt-3 text-xs text-ink-3">Exports use your time zone ({tz}) next to UTC, cover at most a year and 5,000 signals, and are created when you click (nothing is stored for later download).</p>
        </details>
      )}
    </Page>
  )
}

function Select({ label, value, onChange, options }: { label: string; value: string; onChange: (v: string) => void; options: [string, string][] }) {
  return (
    <label className="text-xs text-ink-3">{label}
      <select className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={value} onChange={(e) => onChange(e.target.value)}>
        {options.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
      </select>
    </label>
  )
}

type Stage = { stage: string; record: 'recorded' | 'attempted' | 'response' | 'confirmed' | 'not_recorded'; status: string; at: string | null; ms?: number | null; label: string; detail?: string | null }
type Detail = {
  detail: { signal: { raw_text: string; symbol: string | null; side: string | null; kind: string | null; entry: unknown; sl: number | null; tps: number[]; confidence: number | null; issues: string[] }; channel: { title: string | null }; broker: { label: string; connector: string } | null } | null
  stages: Stage[]
  settings: null | { retained: boolean; note?: string; since?: string; enabled?: boolean; mode?: string; sizing_mode?: string; fixed_lots?: number | null; risk_pct?: number | null; multiplier?: number | null; max_lot?: number | null; tp_split?: string; limits?: Record<string, unknown>; filters?: Record<string, unknown>; account?: { label: string; kind: string } | null }
  trace_id: string | null
  replay?: { mode: string; external_actions_possible: boolean; limits: string[] }
}

const RECORD: Record<Stage['record'], [string, 'neutral' | 'brand' | 'up' | 'warn']> = {
  recorded: ['PipStream record', 'neutral'],
  attempted: ['Sent by PipStream', 'brand'],
  response: ['Answer received', 'warn'],
  confirmed: ['Seen on account', 'up'],
  not_recorded: ['Not recorded', 'neutral'],
}

/** One signal, stage by stage, with the settings that applied then. Replay steps through the same record. */
export function HistoryDetail() {
  const { id } = useParams()
  const [replay, setReplay] = useState<number | null>(null)
  const q = useQuery({ queryKey: ['history', id], queryFn: () => api<Detail>(`history/${id}`) })
  const r = useQuery({ queryKey: ['history', id, 'replay'], queryFn: () => api<Detail>(`history/${id}/replay`), enabled: replay !== null, staleTime: Infinity })
  if (!q.data) return <Spinner />
  const d = q.data
  const sig = d.detail?.signal
  const shown = replay === null ? d.stages.length : replay
  const st = d.settings

  return (
    <Page title={<span className="flex items-center gap-2"><Link to="/app/activity" aria-label="Back to activity"><ChevronLeft className="size-6" /></Link>Inspect signal</span>}>
      <Card className="space-y-2">
        <p className="text-sm text-ink-3">{d.detail?.channel.title} posted</p>
        <pre className="max-h-48 overflow-auto rounded-xl bg-surface-2 p-3 text-sm whitespace-pre-wrap">{sig?.raw_text || '(no text: a picture or an empty post)'}</pre>
        {sig && (
          <p className="text-sm text-ink-2">PipStream read: <b>{sig.kind} {sig.symbol} {sig.side?.toUpperCase()}</b>
            {sig.sl != null && ` · SL ${price(sig.sl)}`}{sig.tps?.length ? ` · TP ${sig.tps.map(price).join(' / ')}` : ''}
            {sig.confidence != null && ` · read confidence ${Math.round(sig.confidence * 100)}%`}</p>
        )}
      </Card>

      <Section title="What happened" action={
        replay === null
          ? <button className="inline-flex items-center gap-1 text-sm font-semibold text-brand" onClick={() => setReplay(1)}><Play className="size-4" /> Replay</button>
          : <span className="flex items-center gap-3">
              <button className="inline-flex items-center gap-1 text-sm font-semibold text-brand disabled:opacity-40" disabled={replay >= d.stages.length} onClick={() => setReplay(replay + 1)}><SkipForward className="size-4" /> Next step</button>
              <button className="text-sm font-semibold text-ink-3" onClick={() => setReplay(null)}>Show all</button>
            </span>
      }>
        {replay !== null && (
          <div className="mb-2 rounded-2xl border border-brand/30 bg-brand-soft p-3 text-sm text-ink-2">
            <b>Read-only replay.</b> This steps through what was recorded at the time. It cannot place, change or close any order.
            {r.data?.replay && <ul className="mt-1.5 list-disc pl-5 text-xs">{r.data.replay.limits.map((l) => <li key={l}>{l}</li>)}</ul>}
          </div>
        )}
        <Card className="py-2">
          <ol className="relative space-y-3 border-l border-line pl-5">
            {d.stages.slice(0, shown).map((s, i) => (
              <li key={i} className="relative">
                <span className={clsx('absolute top-1.5 -left-[26px] size-3 rounded-full ring-4 ring-surface',
                  s.status === 'done' ? 'bg-up' : s.status === 'failed' || s.status === 'stopped' ? 'bg-down' : s.status === 'unknown' ? 'bg-warn' : 'bg-line')} />
                <div className="flex flex-wrap items-center gap-2 text-sm">
                  <span className="font-semibold">{s.label}</span>
                  <Badge tone={RECORD[s.record][1]}>{RECORD[s.record][0]}</Badge>
                </div>
                <div className="text-xs text-ink-3 tabular">{s.at ? stamp(s.at) : 'no time recorded'}{s.ms != null ? ` · ${s.ms < 1000 ? `${s.ms} ms` : `${(s.ms / 1000).toFixed(1)} s`}` : ''}</div>
                {s.detail && <p className="mt-0.5 text-sm text-ink-2">{s.detail}</p>}
              </li>
            ))}
          </ol>
        </Card>
      </Section>

      <Section title="Settings that applied">
        <Card className="text-sm">
          {!st ? <p className="text-ink-3">No copy rule for this channel.</p> : !st.retained ? <p className="text-ink-3">{st.note}</p> : (
            <dl className="grid grid-cols-2 gap-x-4 gap-y-2 md:grid-cols-3">
              <Kv k="Copying" v={st.enabled ? 'On' : 'Off'} />
              <Kv k="Mode" v={st.mode === 'paper' ? 'Practice' : st.mode === 'shadow' ? 'Observe only' : 'Live'} />
              <Kv k="Account" v={st.account ? `${st.account.label} (${st.account.kind})` : '—'} />
              <Kv k="Sizing" v={st.sizing_mode === 'fixed' ? `${st.fixed_lots ?? '—'} lots` : st.sizing_mode === 'risk_pct' ? `${st.risk_pct}% risk` : st.sizing_mode === 'multiplier' ? `× ${st.multiplier}` : st.sizing_mode ?? '—'} />
              <Kv k="Max lot" v={String(st.max_lot ?? '—')} />
              <Kv k="Take-profit split" v={st.tp_split === 'equal' ? 'Equal legs' : 'First TP only'} />
              {Object.entries(st.limits ?? {}).map(([k, v]) => <Kv key={k} k={k.replace(/_/g, ' ')} v={String(v)} />)}
            </dl>
          )}
          {st?.retained && <p className="mt-2 text-xs text-ink-3">Snapshot from {st.since ? stamp(st.since) : '—'}, the version in force when this signal arrived. Your current settings may differ.</p>}
        </Card>
      </Section>

      <Card className="flex flex-wrap items-center gap-3 text-sm">
        <span className="min-w-0 flex-1 text-ink-3">Trace id for support: <code className="rounded bg-surface-2 px-1.5 py-0.5 text-ink">{d.trace_id ?? '—'}</code></span>
        <button className="inline-flex items-center gap-1.5 font-semibold text-brand" onClick={() => openFeedback({ kind: 'problem', category: 'execution', signalId: id, prompt: 'Something looks wrong with this signal? Tell us what you expected.' })}>
          <MessageSquarePlus className="size-4" /> Report a problem
        </button>
      </Card>
    </Page>
  )
}

function Kv({ k, v }: { k: string; v: string }) {
  return <div><dt className="text-xs text-ink-3 capitalize">{k}</dt><dd className="font-semibold">{v}</dd></div>
}
