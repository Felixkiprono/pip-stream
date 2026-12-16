import { useMutation, useQuery } from '@tanstack/react-query'
import { Download, ShieldCheck, X } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router'
import { Badge, Button, Card, Spinner } from '../../components/ui'
import { api, post } from '../../lib/api'
import { H } from './Admin'
import { A } from '../../lib/admin'

type Entry = {
  uid: string; seq: number; at: string; actor: string; actor_email: string | null; actor_type: string; actor_role: string | null
  action: string; outcome: string; entity: string | null; entity_id: string | null; subject_user_id: string | null; subject_email: string | null
  reason: string | null; ip: string | null; user_agent: string | null; request_id: string | null; detail: Record<string, unknown>
}
type List = { entries: Entry[]; total: number; page: number; per_page: number; categories: string[] }

const tz = Intl.DateTimeFormat().resolvedOptions().timeZone
const local = (iso: string) => new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'medium' })
const OUT: Record<string, 'up' | 'down' | 'warn' | 'neutral'> = { success: 'up', failure: 'down', denied: 'down', partial: 'warn' }

/**
 * Admin → Audit log (superadmin only). Append-only and hash-chained in the database; this page
 * can't change anything. Opening an event and exporting are themselves recorded.
 */
export default function AdminAuditLog() {
  const [f, setF] = useState({ q: '', category: '', actor_type: '', outcome: '', from: '', to: '' })
  const [page, setPage] = useState(1)
  const [open, setOpen] = useState<string | null>(null)
  const qs = new URLSearchParams(Object.entries({ ...f, page: String(page) }).filter(([, v]) => v)).toString()
  const q = useQuery({ queryKey: ['admin', 'audit', qs], queryFn: () => api<List>(`admin/audit?${qs}`), placeholderData: (p) => p })
  const verify = useMutation({ mutationFn: () => post<{ ok: boolean; rows: number; broken_at: number | null; problem: string | null }>('admin/audit/verify') })
  const set = (k: keyof typeof f, v: string) => { setF({ ...f, [k]: v }); setPage(1) }
  const exp = (format: string) => `/api/v1/${A.slice(1)}/audit/export?${new URLSearchParams(Object.entries({ ...f, format }).filter(([, v]) => v)).toString()}`
  const d = q.data

  return (
    <>
      <H right={
        <span className="flex flex-wrap gap-2">
          <Button variant="ghost" busy={verify.isPending} onClick={() => verify.mutate()}><ShieldCheck className="size-4" /> Verify chain</Button>
          <a className="inline-flex h-11 items-center gap-1.5 rounded-2xl bg-brand-soft px-4 text-sm font-semibold text-brand" href={exp('csv')}><Download className="size-4" /> CSV</a>
          <a className="inline-flex h-11 items-center rounded-2xl bg-surface-2 px-4 text-sm font-semibold" href={exp('json')}>JSON</a>
        </span>
      }>Audit log</H>
      <p className="mb-3 text-sm text-ink-2">Append-only: the database refuses edits and deletes, and each row's hash covers the one before it. Times in {tz}; stored in UTC. Secrets are redacted before they are written.</p>
      {verify.data && (
        <p className={`mb-3 rounded-2xl p-3 text-sm font-semibold ${verify.data.ok ? 'bg-up-soft text-up' : 'bg-down-soft text-down'}`}>
          {verify.data.ok ? `Chain intact: ${verify.data.rows} rows verified.` : `Chain broken at #${verify.data.broken_at}: ${verify.data.problem}.`}
        </p>
      )}
      <Card className="mb-3 grid grid-cols-2 gap-2 p-3 md:grid-cols-6">
        <label className="col-span-2 text-xs text-ink-3">Search: customer email or id, event id, resource id, request id, action
          <input className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={f.q} onChange={(e) => set('q', e.target.value)} />
        </label>
        <Sel label="Category" v={f.category} on={(v) => set('category', v)} opts={['', ...(d?.categories ?? [])]} />
        <Sel label="Actor" v={f.actor_type} on={(v) => set('actor_type', v)} opts={['', 'admin', 'customer', 'system', 'service']} />
        <Sel label="Outcome" v={f.outcome} on={(v) => set('outcome', v)} opts={['', 'success', 'failure', 'denied', 'partial']} />
        <span className="grid grid-cols-2 gap-1">
          <label className="text-xs text-ink-3">From<input type="date" className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-1 text-xs text-ink" value={f.from} onChange={(e) => set('from', e.target.value)} /></label>
          <label className="text-xs text-ink-3">To<input type="date" className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-1 text-xs text-ink" value={f.to} onChange={(e) => set('to', e.target.value)} /></label>
        </span>
      </Card>
      {!d ? <Spinner /> : (
        <Card className="overflow-x-auto p-0">
          <table className="w-full min-w-[760px] text-sm">
            <thead className="border-b border-line text-left text-xs text-ink-3"><tr><th className="p-2.5">#</th><th className="p-2.5">When</th><th className="p-2.5">Actor</th><th className="p-2.5">Action</th><th className="p-2.5">Customer / resource</th><th className="p-2.5">Outcome</th></tr></thead>
            <tbody className="divide-y divide-line">
              {d.entries.map((e) => (
                <tr key={e.uid} className="cursor-pointer hover:bg-surface-2" onClick={() => setOpen(e.uid)}>
                  <td className="p-2.5 text-ink-3 tabular">{e.seq}</td>
                  <td className="p-2.5 whitespace-nowrap tabular">{local(e.at)}</td>
                  <td className="p-2.5"><span className="block max-w-[180px] truncate">{e.actor_email ?? e.actor}</span><span className="text-xs text-ink-3">{e.actor_type}{e.actor_role ? ` · ${e.actor_role}` : ''}</span></td>
                  <td className="p-2.5 font-semibold">{e.action}{e.reason && <span className="block max-w-[220px] truncate text-xs font-normal text-ink-3">“{e.reason}”</span>}</td>
                  <td className="p-2.5"><span className="block max-w-[200px] truncate">{e.subject_email ?? e.subject_user_id ?? ''}</span><span className="text-xs text-ink-3">{e.entity} {e.entity_id}</span></td>
                  <td className="p-2.5"><Badge tone={OUT[e.outcome] ?? 'neutral'}>{e.outcome}</Badge></td>
                </tr>
              ))}
            </tbody>
          </table>
          {!d.entries.length && <p className="p-6 text-center text-ink-3">No events match.</p>}
        </Card>
      )}
      {d && d.total > d.per_page && (
        <div className="mt-3 flex items-center justify-center gap-3 text-sm">
          <Button variant="ghost" disabled={page <= 1} onClick={() => setPage(page - 1)}>Newer</Button>
          <span className="text-ink-3">Page {page} of {Math.ceil(d.total / d.per_page)} · {d.total} events</span>
          <Button variant="ghost" disabled={page * d.per_page >= d.total} onClick={() => setPage(page + 1)}>Older</Button>
        </div>
      )}
      {open && <EventSheet uid={open} onClose={() => setOpen(null)} />}
    </>
  )
}

function Sel({ label, v, on, opts }: { label: string; v: string; on: (v: string) => void; opts: string[] }) {
  return (
    <label className="text-xs text-ink-3">{label}
      <select className="mt-1 h-10 w-full rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={v} onChange={(e) => on(e.target.value)}>
        {opts.map((o) => <option key={o} value={o}>{o ? o.replace('_', ' ') : 'Any'}</option>)}
      </select>
    </label>
  )
}

function EventSheet({ uid, onClose }: { uid: string; onClose: () => void }) {
  const q = useQuery({ queryKey: ['admin', 'audit', 'event', uid], queryFn: () => api<{ entry: Entry & { hash: string }; related: { uid: string; at: string; action: string; outcome: string }[] }>(`admin/audit/${uid}`) })
  const e = q.data?.entry
  return (
    <div className="fixed inset-0 z-50 flex justify-end bg-black/40" onClick={onClose} role="dialog" aria-modal="true">
      <div className="h-full w-full max-w-lg overflow-y-auto bg-surface p-5" onClick={(ev) => ev.stopPropagation()}>
        <div className="mb-3 flex items-center justify-between"><h2 className="text-lg font-bold">Event</h2><button aria-label="Close" onClick={onClose}><X className="size-5" /></button></div>
        {!e ? <Spinner /> : (
          <dl className="space-y-2 text-sm">
            {([
              ['Event id', e.uid], ['Sequence', String(e.seq)], ['When (UTC)', e.at], ['When (local)', local(e.at)],
              ['Actor', `${e.actor_email ?? e.actor} (${e.actor_type}${e.actor_role ? `, ${e.actor_role}` : ''})`], ['Action', e.action], ['Outcome', e.outcome],
              ['Resource', `${e.entity ?? '—'} ${e.entity_id ?? ''}`], ['Reason', e.reason ?? '—'], ['IP', e.ip ?? '—'], ['Device', e.user_agent ?? '—'],
              ['Request id', e.request_id ?? '—'], ['Hash', e.hash],
            ] as [string, string][]).map(([k, v]) => <div key={k} className="grid grid-cols-[110px_1fr] gap-2"><dt className="text-ink-3">{k}</dt><dd className="font-mono text-xs break-all">{v}</dd></div>)}
            {e.subject_user_id && <div className="grid grid-cols-[110px_1fr] gap-2"><dt className="text-ink-3">Customer</dt><dd><Link className="font-semibold text-brand" to={`${A}/users/${e.subject_user_id}`}>{e.subject_email ?? e.subject_user_id}</Link></dd></div>}
            <div><dt className="mb-1 text-ink-3">Detail (secrets redacted)</dt><dd><pre className="overflow-auto rounded-xl bg-surface-2 p-3 text-xs">{JSON.stringify(e.detail, null, 2)}</pre></dd></div>
            {!!q.data?.related.length && (
              <div><dt className="mb-1 text-ink-3">Same request</dt><dd><ul className="text-xs">{q.data.related.map((r) => <li key={r.uid}>{local(r.at)} · {r.action} · {r.outcome}</li>)}</ul></dd></div>
            )}
          </dl>
        )}
      </div>
    </div>
  )
}
