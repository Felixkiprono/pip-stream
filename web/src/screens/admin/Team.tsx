import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Mail, ShieldAlert, ShieldCheck, UserMinus, UserPlus } from 'lucide-react'
import { useState } from 'react'
import { Badge, Button, Card, ErrorNote, Field, Spinner } from '../../components/ui'
import { api, ApiError, del, post, put } from '../../lib/api'
import { ago } from '../../lib/format'
import { useSession } from '../../lib/session'
import { H } from './Admin'

type Member = { id: string; name: string | null; email: string; role: string; two_factor: boolean; last_sign_in: string | null; last_seen: string | null; invited_at: string | null; invited_by: string | null; pending: boolean; status: string }
type Team = { roles: string[]; staff: Member[] }

export const ROLES: Record<string, [string, string]> = {
  viewer: ['Viewer', 'Sees the console (customers, channels, signals, support, system) but changes nothing.'],
  support: ['Support', 'Viewer, plus answers feedback and the support inbox, pauses, pings or signs out a customer.'],
  admin: ['Admin', 'Support, plus the kill switch, channels, parser, tests, suspending customers and trials.'],
  superadmin: ['Superadmin', 'Everything, including the team, audit log, plans, insights, email and the bot.'],
}

/** Admin → Team (superadmin only): invite staff and choose what they can do. */
export default function AdminTeam() {
  const qc = useQueryClient()
  const { user } = useSession()
  const q = useQuery({ queryKey: ['admin', 'team'], queryFn: () => api<Team>('admin/team') })
  const [f, setF] = useState({ email: '', name: '', role: 'viewer' })
  const [err, setErr] = useState<ApiError | null>(null)
  const [note, setNote] = useState('')
  const done = (t: Team) => { qc.setQueryData(['admin', 'team'], t); setErr(null) }
  const invite = useMutation({
    mutationFn: () => post<Team>('admin/team', f),
    onSuccess: (t) => { done(t); setNote(`Invite sent to ${f.email}.`); setF({ email: '', name: '', role: 'viewer' }) },
    onError: (e) => setErr(e as ApiError),
  })
  const act = useMutation({
    mutationFn: ({ fn }: { fn: () => Promise<Team | unknown> }) => fn(),
    onSuccess: (t) => { if (t && typeof t === 'object' && 'staff' in t) done(t as Team); else q.refetch() },
    onError: (e) => setErr(e as ApiError),
  })
  if (!q.data) return <Spinner />

  return (
    <>
      <H>Team</H>
      <Card className="mb-4 space-y-4">
        <span className="flex items-center gap-2 font-semibold"><UserPlus className="size-5 text-brand" /> Invite someone</span>
        <form className="grid grid-cols-1 gap-3 md:grid-cols-[1.4fr_1fr_auto]" onSubmit={(e) => { e.preventDefault(); setNote(''); invite.mutate() }}>
          <Field label="Email" type="email" required value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} error={err?.field('email')} />
          <Field label="Name (optional)" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} />
          <Button className="md:mt-7" busy={invite.isPending} type="submit">Send invite</Button>
        </form>
        <div className="grid grid-cols-1 gap-2 md:grid-cols-3" role="radiogroup" aria-label="Role">
          {q.data.roles.map((r) => (
            <button key={r} type="button" role="radio" aria-checked={f.role === r} onClick={() => setF({ ...f, role: r })}
              className={`rounded-2xl border p-3 text-left ${f.role === r ? 'border-brand bg-brand-soft' : 'border-line hover:bg-surface-2'}`}>
              <span className="block font-semibold">{ROLES[r][0]}</span>
              <span className="block text-sm text-ink-3">{ROLES[r][1]}</span>
            </button>
          ))}
        </div>
        <p className="text-sm text-ink-3">They get an email to choose a password, sign in at this console's address, and must set up an authenticator app before anything opens. An existing customer account is promoted instead.</p>
        {err && !err.field('email') && <ErrorNote>{err.message}</ErrorNote>}
        {note && <p className="text-sm text-up">{note}</p>}
      </Card>

      <Card className="py-1">
        <ul className="divide-y divide-line">
          {q.data.staff.map((m) => {
            const me = m.id === user?.id
            return (
              <li key={m.id} className="flex flex-wrap items-center gap-3 py-3">
                <span className="min-w-0 flex-1">
                  <span className="flex flex-wrap items-center gap-1.5 font-semibold">
                    {m.name || m.email} {me && <Badge tone="brand">You</Badge>}
                    {m.two_factor ? <Badge tone="up"><ShieldCheck className="size-3.5" /> 2FA</Badge> : <Badge tone="warn"><ShieldAlert className="size-3.5" /> 2FA not set up</Badge>}
                    {m.pending && <Badge>Invite pending</Badge>}
                  </span>
                  <span className="block truncate text-sm text-ink-3">
                    {m.email} · {m.last_sign_in ? `signed in ${ago(m.last_sign_in)}` : 'never signed in'}{m.invited_by ? ` · invited by ${m.invited_by}` : ''}
                  </span>
                </span>
                {m.role === 'superadmin' ? <Badge tone="brand">Superadmin</Badge> : (
                  <span className="flex flex-wrap items-center gap-2">
                    <select aria-label={`Role for ${m.email}`} className="h-10 rounded-xl border border-line bg-surface px-3 text-sm font-semibold" value={m.role}
                      onChange={(e) => act.mutate({ fn: () => put<Team>(`admin/team/${m.id}`, { role: e.target.value }) })}>
                      {q.data.roles.map((r) => <option key={r} value={r}>{ROLES[r][0]}</option>)}
                    </select>
                    {m.pending && <Button variant="ghost" className="min-h-10 px-3" onClick={() => act.mutate({ fn: () => post(`admin/team/${m.id}/resend`) })}><Mail className="size-4" /> Resend</Button>}
                    {m.two_factor && <Button variant="ghost" className="min-h-10 px-3" onClick={() => {
                      const reason = window.prompt(`Remove ${m.email}'s authenticator? They will set up a new one at their next sign-in. Why?`)
                      if (reason) act.mutate({ fn: () => post<Team>(`admin/team/${m.id}/two-factor-reset`, { reason }) })
                    }}>Reset 2FA</Button>}
                    <Button variant="danger" className="min-h-10 px-3" onClick={() => window.confirm(`Remove ${m.email} from the team? They become a normal customer account and are signed out.`) && act.mutate({ fn: () => del<Team>(`admin/team/${m.id}`) })}>
                      <UserMinus className="size-4" /> Remove
                    </Button>
                  </span>
                )}
              </li>
            )
          })}
        </ul>
      </Card>
    </>
  )
}
