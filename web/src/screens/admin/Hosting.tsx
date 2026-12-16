import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router'
import { Badge, Button, Card, Spinner } from '../../components/ui'
import { api, put } from '../../lib/api'
import { H } from './Admin'
import { A } from '../../lib/admin'

type Req = {
  id: string; user_id: string; email: string; name: string | null; platform: string | null; broker: string | null; note: string | null
  status: string; admin_note: string | null; terms_version: string; terms_accepted_at: string; terms_ip: string | null; created_at: string; updated_at: string
}

const STATUSES = ['pending', 'waitlist', 'contacted', 'invited', 'declined', 'withdrawn']
const LABEL: Record<string, string> = { pending: 'Pending', waitlist: 'Waiting list', contacted: 'Contacted', invited: 'Invited', declined: 'Declined', withdrawn: 'Withdrawn (by customer)' }

/** Hosted MetaTrader waiting list (superadmin). Nothing is hosted yet: this only sorts the requests. */
export default function AdminHosting() {
  const [status, setStatus] = useState('open')
  const q = useQuery({ queryKey: ['admin', 'hosting', status], queryFn: () => api<{ requests: Req[]; counts: Record<string, number>; terms_version: string }>(`admin/hosting?status=${status}`) })
  return (
    <>
      <H>Hosting requests</H>
      <p className="mb-3 text-sm text-ink-2">
        Customers asking for hosted MetaTrader. It isn't built yet, so this is a waiting list: each request is the customer accepting the waiting list terms
        {q.data ? ` (current version ${q.data.terms_version})` : ''}, plus an optional note. No MetaTrader logins are collected. Status changes go to the audit log; the customer sees the status but never your note.
      </p>
      <div className="mb-3 flex flex-wrap gap-2">
        {['open', ...STATUSES, 'all'].map((s) => (
          <button key={s} onClick={() => setStatus(s)} className={`rounded-full border px-3 py-1 text-sm font-semibold ${status === s ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2'}`}>
            {s === 'open' ? 'Open' : s === 'all' ? 'All' : LABEL[s].replace(' (by customer)', '')}{q.data?.counts[s] ? ` · ${q.data.counts[s]}` : ''}
          </button>
        ))}
      </div>
      {!q.data ? <Spinner /> : !q.data.requests.length ? <p className="text-ink-3">No requests here.</p> : (
        <div className="space-y-3">{q.data.requests.map((r) => <Item key={r.id} r={r} current={q.data.terms_version} />)}</div>
      )}
    </>
  )
}

function Item({ r, current }: { r: Req; current: string }) {
  const qc = useQueryClient()
  const [d, setD] = useState({ status: r.status, admin_note: r.admin_note ?? '' })
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  async function save() {
    setBusy(true)
    setMsg('')
    try {
      await put(`admin/hosting/${r.id}`, d)
      setMsg('Saved.')
      qc.invalidateQueries({ queryKey: ['admin', 'hosting'] })
    } catch (e) {
      setMsg((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Card className="space-y-2 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <Link className="font-semibold text-brand" to={`${A}/users/${r.user_id}`}>{r.name || r.email}</Link>
        {r.name && <span className="text-ink-3 break-all">{r.email}</span>}
        <Badge tone={r.status === 'pending' ? 'warn' : r.status === 'invited' ? 'up' : r.status === 'declined' || r.status === 'withdrawn' ? 'neutral' : 'brand'}>{LABEL[r.status] ?? r.status}</Badge>
        <span className="ml-auto text-ink-3">Requested {new Date(r.created_at).toLocaleString()}</span>
      </div>
      <p className="text-ink-2">
        {r.platform ? (r.platform === 'either' ? 'MT4 or MT5' : r.platform.toUpperCase()) : 'Platform not given'}{r.broker ? ` · ${r.broker}` : ''}
        {' · '}terms <b className={r.terms_version === current ? '' : 'text-down'}>{r.terms_version}</b> accepted {new Date(r.terms_accepted_at).toLocaleString()}{r.terms_ip ? ` from ${r.terms_ip}` : ''}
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
