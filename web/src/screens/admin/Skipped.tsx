import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { useNavigate, useSearchParams } from 'react-router'
import { Badge, Button, Card, Spinner } from '../../components/ui'
import { api } from '../../lib/api'
import { ago } from '../../lib/format'
import { H } from './Admin'
import { A } from '../../lib/admin'

type Reason = { code: string; title: string; not_a_trade: boolean; n: number; photo: number }
type Chan = { id: string; title: string; posts: number; parsed: number; missed: number; chatter: number; rate: number | null }
type Row = { id: string; channel_id: string; channel: string | null; reason: string; title: string; why: string; not_a_trade: boolean; confidence: number | null; text: string; at: string; photo: boolean; ocr_confidence: number | null }
type Data = {
  days: number
  totals: { posts: number; parsed: number; not_copied: number; missed: number; chatter: number; rule_skips: number }
  by_reason: Reason[]; by_channel: Chan[]; series: { day: string; missed: number; chatter: number }[]
  rule_skips: { code: string; title: string; n: number; users: number }[]
  channels: { id: string; title: string }[]; rows: Row[]
}

const pill = (on: boolean) => clsx('inline-flex h-9 shrink-0 items-center gap-1.5 rounded-xl px-3 text-sm font-semibold', on ? 'bg-ink text-bg' : 'bg-surface-2 text-ink-2')

/** Every post that wasn't copied, counted by reason, channel and day, with the raw parser code. */
export default function AdminSkipped() {
  const nav = useNavigate()
  const [params, setParams] = useSearchParams()
  const f = { days: params.get('days') ?? '7', channel: params.get('channel') ?? '', group: params.get('group') ?? '', reason: params.get('reason') ?? '' }
  const set = (k: keyof typeof f, v: string) => { const n = new URLSearchParams(params); v ? n.set(k, v) : n.delete(k); setParams(n, { replace: true }) }
  const qs = new URLSearchParams(Object.entries(f).filter(([, v]) => v)).toString()
  const q = useQuery({ queryKey: ['admin', 'skipped', qs], queryFn: () => api<Data>(`admin/skipped?${qs}`), placeholderData: (p) => p })
  const d = q.data
  if (!d) return <Spinner />
  const t = d.totals
  const maxDay = Math.max(1, ...d.series.map((s) => s.missed + s.chatter))
  const maxReason = Math.max(1, ...d.by_reason.map((r) => r.n))

  return (
    <>
      <H>Skipped signals</H>
      <p className="mb-4 text-ink-2">Every post that wasn't copied, why, and how often. Customers see the plain-words title; the raw parser code is shown here. Rule skips are posts that were read fine but a customer's limit, plan or pause stopped them.</p>

      <div className="mb-3 flex flex-wrap gap-1">
        {[['1', '24 h'], ['7', '7 days'], ['30', '30 days'], ['90', '90 days']].map(([k, l]) => <button key={k} className={pill(f.days === k)} onClick={() => set('days', k)}>{l}</button>)}
        <select className="ml-auto h-9 rounded-xl border border-line bg-surface px-2 text-sm" value={f.channel} onChange={(e) => set('channel', e.target.value)} aria-label="Channel">
          <option value="">All channels</option>
          {d.channels.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
        </select>
      </div>

      <div className="mb-4 grid grid-cols-2 gap-2 md:grid-cols-5">
        <Stat label="Posts read" v={t.posts} />
        <Stat label="Copied as signals" v={t.parsed} sub={t.posts ? `${Math.round((100 * t.parsed) / t.posts)}%` : undefined} />
        <Stat label="Missed signals" v={t.missed} tone="warn" sub="looked like trades" />
        <Stat label="Chat & promos" v={t.chatter} sub="not trades" />
        <Stat label="Rule skips" v={t.rule_skips} sub="per customer" />
      </div>

      <div className="mb-4 grid gap-3 lg:grid-cols-2">
        <Card>
          <h3 className="mb-2 text-sm font-semibold text-ink-3">Not copied, per day</h3>
          {d.series.length ? (
            <div className="flex h-32 items-end gap-1">
              {d.series.map((s) => (
                <div key={s.day} className="flex h-full flex-1 flex-col justify-end" title={`${s.day}: ${s.missed} missed signals, ${s.chatter} chat & promos`}>
                  <div className="rounded-t bg-warn" style={{ height: `${(100 * s.missed) / maxDay}%` }} />
                  <div className="bg-line" style={{ height: `${(100 * s.chatter) / maxDay}%` }} />
                </div>
              ))}
            </div>
          ) : <p className="text-ink-3">Nothing skipped in this window.</p>}
          <p className="mt-2 text-xs text-ink-3"><span className="mr-1 inline-block size-2 rounded-sm bg-warn" />missed signals <span className="mr-1 ml-3 inline-block size-2 rounded-sm bg-line" />chat & promos</p>
        </Card>
        <Card>
          <h3 className="mb-2 text-sm font-semibold text-ink-3">By reason <span className="font-normal">(click to filter)</span></h3>
          <ul className="space-y-1.5 text-sm">
            {d.by_reason.map((r) => (
              <li key={r.code}>
                <button className={clsx('w-full text-left', f.reason === r.code && 'font-semibold')} onClick={() => set('reason', f.reason === r.code ? '' : r.code)}>
                  <span className="flex items-baseline gap-2"><span className="flex-1">{r.title} <code className="text-xs text-ink-3">{r.code}</code>{r.photo > 0 && <span className="text-xs text-ink-3"> · {r.photo} from pictures</span>}</span><b className="tabular">{r.n}</b></span>
                  <span className="mt-0.5 block h-1.5 rounded-full bg-surface-2"><span className={clsx('block h-1.5 rounded-full', r.not_a_trade ? 'bg-line' : 'bg-warn')} style={{ width: `${(100 * r.n) / maxReason}%` }} /></span>
                </button>
              </li>
            ))}
            {!d.by_reason.length && <li className="text-ink-3">None.</li>}
          </ul>
        </Card>
      </div>

      <div className="mb-4 grid gap-3 lg:grid-cols-2">
        <Card className="overflow-x-auto p-0">
          <table className="w-full text-sm">
            <caption className="p-3 text-left text-sm font-semibold text-ink-3">By channel</caption>
            <thead className="border-y border-line text-left text-xs text-ink-3"><tr><th className="p-2 pl-3">Channel</th><th className="p-2 text-right">Posts</th><th className="p-2 text-right">Read</th><th className="p-2 text-right">Missed</th><th className="p-2 pr-3 text-right">Chat</th></tr></thead>
            <tbody className="divide-y divide-line">
              {d.by_channel.map((c) => (
                <tr key={c.id} className="cursor-pointer hover:bg-surface-2" onClick={() => set('channel', c.id)}>
                  <td className="max-w-[180px] truncate p-2 pl-3">{c.title}</td><td className="p-2 text-right tabular">{c.posts}</td>
                  <td className="p-2 text-right tabular">{c.rate != null ? `${c.rate}%` : '—'}</td>
                  <td className={clsx('p-2 text-right tabular', c.missed > 0 && 'font-semibold text-warn')}>{c.missed}</td><td className="p-2 pr-3 text-right tabular text-ink-3">{c.chatter}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
        <Card className="overflow-x-auto p-0">
          <table className="w-full text-sm">
            <caption className="p-3 text-left text-sm font-semibold text-ink-3">Rule skips (read fine, stopped for a customer)</caption>
            <thead className="border-y border-line text-left text-xs text-ink-3"><tr><th className="p-2 pl-3">Why</th><th className="p-2 text-right">Times</th><th className="p-2 pr-3 text-right">Customers</th></tr></thead>
            <tbody className="divide-y divide-line">
              {d.rule_skips.map((r) => <tr key={r.code}><td className="p-2 pl-3">{r.title} <code className="text-xs text-ink-3">{r.code}</code></td><td className="p-2 text-right tabular">{r.n}</td><td className="p-2 pr-3 text-right tabular">{r.users}</td></tr>)}
              {!d.rule_skips.length && <tr><td className="p-3 text-ink-3" colSpan={3}>None in this window.</td></tr>}
            </tbody>
          </table>
        </Card>
      </div>

      <div className="mb-3 flex flex-wrap items-center gap-1">
        {[['', 'All'], ['missed', 'Missed signals'], ['chatter', 'Chat & promos']].map(([k, l]) => <button key={k} className={pill(f.group === k)} onClick={() => set('group', k)}>{l}</button>)}
        {f.reason && <button className="ml-2 text-sm font-semibold text-brand" onClick={() => set('reason', '')}>Reason: {f.reason} ✕</button>}
        <span className="ml-auto text-sm text-ink-3">latest {d.rows.length}</span>
      </div>
      <div className="space-y-2">
        {d.rows.map((s) => (
          <Card key={s.id}>
            <div className="mb-2 flex flex-wrap items-center gap-2 text-sm">
              <b>{s.channel}</b>
              <Badge tone={s.not_a_trade ? 'neutral' : 'warn'}>{s.title}</Badge>
              <code className="rounded bg-surface-2 px-1.5 py-0.5 text-xs text-ink-3">{s.reason}</code>
              {s.photo && <Badge tone="warn">photo{s.ocr_confidence != null ? ` · clarity ${Number(s.ocr_confidence).toFixed(2)}` : ''}</Badge>}
              {s.confidence != null && s.confidence > 0 && <span className="text-xs text-ink-3">conf {Number(s.confidence).toFixed(2)}</span>}
              <span className="text-ink-3">{ago(s.at)}</span>
            </div>
            <pre className="mb-2 rounded-2xl bg-surface-2 p-3 text-sm whitespace-pre-wrap">{s.text || '(no text)'}</pre>
            <p className="mb-3 text-sm text-ink-2">Customer sees: {s.why}</p>
            <Button variant="soft" className="min-h-10" onClick={() => nav(`${A}/parser?text=${encodeURIComponent(s.text)}&channel=${s.channel_id}`)}>Open in parser lab</Button>
          </Card>
        ))}
        {!d.rows.length && <p className="text-ink-3">Nothing here.</p>}
      </div>
    </>
  )
}

function Stat({ label, v, sub, tone }: { label: string; v: number; sub?: string; tone?: 'warn' }) {
  return (
    <Card className="p-3">
      <p className="text-xs text-ink-3">{label}</p>
      <p className={clsx('text-2xl font-bold tabular', tone === 'warn' && v > 0 && 'text-warn')}>{v}</p>
      {sub && <p className="text-xs text-ink-3">{sub}</p>}
    </Card>
  )
}
