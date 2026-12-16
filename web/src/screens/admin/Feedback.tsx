import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router'
import { Badge, Button, Card, Spinner } from '../../components/ui'
import { api, put } from '../../lib/api'
import { H } from './Admin'
import { A } from '../../lib/admin'

type Fb = {
  id: string; reference: string; user_id: string; email: string; name: string | null; category: string; kind: string; message: string; page: string | null
  diagnostics: Record<string, unknown> | null; status: string; priority: string | null; admin_note: string | null; reply: string | null; created_at: string; notified_at: string | null
}

const STATUSES = ['new', 'triaged', 'in_progress', 'resolved', 'closed']

/** Feedback inbox: classify, prioritise, reply, close, and tell the customer when it's fixed. */
export default function AdminFeedback() {
  const [status, setStatus] = useState('open')
  const q = useQuery({ queryKey: ['admin', 'feedback', status], queryFn: () => api<{ feedback: Fb[]; counts: Record<string, number> }>(`admin/feedback?status=${status}`) })
  return (
    <>
      <H>Feedback</H>
      <p className="mb-3 text-sm text-ink-2">Triage: set a priority (P0 money or security at risk, P1 blocks setup or copying, P2 confusing, P3 idea), work it, reply, and notify the customer when it's fixed.</p>
      <div className="mb-3 flex flex-wrap gap-2">
        {['open', ...STATUSES].map((s) => (
          <button key={s} onClick={() => setStatus(s)} className={`rounded-full border px-3 py-1 text-sm font-semibold ${status === s ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2'}`}>
            {s.replace('_', ' ')}{s !== 'open' && q.data?.counts[s] ? ` · ${q.data.counts[s]}` : ''}
          </button>
        ))}
      </div>
      {!q.data ? <Spinner /> : !q.data.feedback.length ? <p className="text-ink-3">Nothing here.</p> : (
        <div className="space-y-3">{q.data.feedback.map((f) => <Item key={f.id} f={f} />)}</div>
      )}
    </>
  )
}

function Item({ f }: { f: Fb }) {
  const qc = useQueryClient()
  const [d, setD] = useState({ status: f.status, priority: f.priority ?? '', admin_note: f.admin_note ?? '', reply: f.reply ?? '' })
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  async function save(notify = false) {
    setBusy(true)
    setMsg('')
    try {
      await put(`admin/feedback/${f.id}`, { ...d, priority: d.priority || null, notify })
      setMsg(notify ? 'Saved and emailed to the customer.' : 'Saved.')
      qc.invalidateQueries({ queryKey: ['admin', 'feedback'] })
    } catch (e) {
      setMsg((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card className="space-y-2 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <b>{f.reference}</b><Badge tone={f.kind === 'problem' ? 'down' : f.kind === 'praise' ? 'up' : 'brand'}>{f.kind}</Badge><Badge>{f.category}</Badge>
        <Link className="font-semibold text-brand" to={`${A}/users/${f.user_id}`}>{f.name || f.email}</Link>
        <span className="ml-auto text-ink-3">{new Date(f.created_at).toLocaleString()}{f.page ? ` · ${f.page}` : ''}</span>
      </div>
      <p className="whitespace-pre-wrap text-ink">{f.message}</p>
      {f.diagnostics && <details><summary className="cursor-pointer text-ink-3">Technical details the customer shared</summary><pre className="mt-1 overflow-auto rounded-xl bg-surface-2 p-2 text-xs">{JSON.stringify(f.diagnostics, null, 2)}</pre></details>}
      <div className="grid gap-2 md:grid-cols-2">
        <label className="text-xs text-ink-3">Status<select className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={d.status} onChange={(e) => setD({ ...d, status: e.target.value })}>{STATUSES.map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="text-xs text-ink-3">Priority<select className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={d.priority} onChange={(e) => setD({ ...d, priority: e.target.value })}><option value="">—</option>{['p0', 'p1', 'p2', 'p3'].map((p) => <option key={p}>{p}</option>)}</select></label>
        <label className="text-xs text-ink-3">Internal note (customer never sees it)<textarea rows={2} className="mt-1 w-full rounded-xl border border-line bg-surface p-2 text-sm text-ink" value={d.admin_note} onChange={(e) => setD({ ...d, admin_note: e.target.value })} /></label>
        <label className="text-xs text-ink-3">Reply to the customer<textarea rows={2} className="mt-1 w-full rounded-xl border border-line bg-surface p-2 text-sm text-ink" value={d.reply} onChange={(e) => setD({ ...d, reply: e.target.value })} /></label>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <Button busy={busy} onClick={() => save(false)}>Save</Button>
        <Button variant="ghost" busy={busy} disabled={!d.reply.trim()} onClick={() => save(true)}>Save and email reply</Button>
        {f.notified_at && <span className="text-xs text-ink-3">Last emailed {new Date(f.notified_at).toLocaleString()}</span>}
        {msg && <span className="text-xs text-ink-2">{msg}</span>}
      </div>
    </Card>
  )
}
