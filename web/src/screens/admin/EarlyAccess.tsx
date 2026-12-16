import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router'
import { Badge, Button, Card, Spinner } from '../../components/ui'
import { api, put } from '../../lib/api'
import { H } from './Admin'
import { A } from '../../lib/admin'

type Req = {
  id: string; plan_id: string; user_id: string | null; email: string; name: string | null; founding_number: number | null; note: string | null
  country: string | null; currency: string | null; price_cents: number; status: string; admin_note: string | null; created_at: string; updated_at: string
}

const STATUSES = ['pending', 'contacted', 'invited', 'declined', 'withdrawn']
const LABEL: Record<string, string> = { pending: 'Pending', contacted: 'Contacted', invited: 'Invited', declined: 'Declined', withdrawn: 'Withdrawn (by customer)' }

/** Early access to paid plans (superadmin): who asked, from where, and where each request stands. */
export default function AdminEarlyAccess() {
  const [status, setStatus] = useState('open')
  const q = useQuery({ queryKey: ['admin', 'early-access', status], queryFn: () => api<{ requests: Req[]; counts: Record<string, number> }>(`admin/early-access?status=${status}`) })
  return (
    <>
      <H>Early access</H>
      <p className="mb-3 text-sm text-ink-2">
        People asking for a paid plan while it opens in stages, from the landing page (email only) or the app. Nobody has paid or been promised a price: each row is a plan and an email.
        Mark someone Invited when you open their place and email them yourself. Status changes go to the audit log; signed-in customers see their status but never your note.
      </p>
      <div className="mb-3 flex flex-wrap gap-2">
        {['open', ...STATUSES, 'all'].map((s) => (
          <button key={s} onClick={() => setStatus(s)} className={`rounded-full border px-3 py-1 text-sm font-semibold ${status === s ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2'}`}>
            {s === 'open' ? 'Open' : s === 'all' ? 'All' : LABEL[s].replace(' (by customer)', '')}{q.data?.counts[s] ? ` · ${q.data.counts[s]}` : ''}
          </button>
        ))}
      </div>
      {!q.data ? <Spinner /> : !q.data.requests.length ? <p className="text-ink-3">No requests here.</p> : (
        <div className="space-y-3">{q.data.requests.map((r) => <Item key={r.id} r={r} />)}</div>
      )}
    </>
  )
}

function Item({ r }: { r: Req }) {
  const qc = useQueryClient()
  const [d, setD] = useState({ status: r.status, admin_note: r.admin_note ?? '' })
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  async function save() {
    setBusy(true)
    setMsg('')
    try {
      await put(`admin/early-access/${r.id}`, d)
      setMsg('Saved.')
      qc.invalidateQueries({ queryKey: ['admin', 'early-access'] })
    } catch (e) {
      setMsg((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card className="space-y-2 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        {r.user_id ? <Link className="font-semibold text-brand" to={`${A}/users/${r.user_id}`}>{r.name || r.email}</Link> : <span className="font-semibold break-all">{r.email}</span>}
        {r.user_id && r.name && <span className="text-ink-3 break-all">{r.email}</span>}
        {!r.user_id && <Badge tone="neutral">No account yet</Badge>}
        <Badge tone={r.status === 'pending' ? 'warn' : r.status === 'invited' ? 'up' : r.status === 'declined' || r.status === 'withdrawn' ? 'neutral' : 'brand'}>{LABEL[r.status] ?? r.status}</Badge>
        <span className="ml-auto text-ink-3">Requested {new Date(r.created_at).toLocaleString()}</span>
      </div>
      <p className="text-ink-2">
        <b>{r.plan_id === 'pro' ? 'Pro' : r.plan_id}</b> at ${(r.price_cents / 100).toLocaleString()}/month when asked
        {r.country ? ` · from ${r.country}` : ''}{r.currency && r.currency !== 'USD' ? ` · was viewing prices in ${r.currency}` : ''}
      </p>
      {r.note ? <p className="whitespace-pre-wrap rounded-xl bg-surface-2 p-2 text-ink">{r.note}</p> : <p className="text-ink-3">No note.</p>}
      <div className="grid gap-2 md:grid-cols-[200px_1fr]">
        <label className="text-xs text-ink-3">Status<select className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={d.status} onChange={(e) => setD({ ...d, status: e.target.value })}>{STATUSES.map((s) => <option key={s} value={s}>{LABEL[s]}</option>)}</select></label>
        <label className="text-xs text-ink-3">Internal note (customer never sees it)<textarea rows={2} className="mt-1 w-full rounded-xl border border-line bg-surface p-2 text-sm text-ink" value={d.admin_note} onChange={(e) => setD({ ...d, admin_note: e.target.value })} /></label>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <Button busy={busy} onClick={save} disabled={d.status === r.status && d.admin_note === (r.admin_note ?? '')}>Save</Button>
        {msg && <span className="text-xs text-ink-2">{msg}</span>}
      </div>
    </Card>
  )
}
