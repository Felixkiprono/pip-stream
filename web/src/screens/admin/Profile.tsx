import { useQuery, useQueryClient } from '@tanstack/react-query'
import { KeyRound, Laptop, ShieldCheck, Smartphone, Tablet } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Badge, Button, Card, ErrorNote, Field, Spinner } from '../../components/ui'
import { api, ApiError, del, post, put } from '../../lib/api'
import { ago } from '../../lib/format'
import { useSession } from '../../lib/session'
import { stamp } from '../app/Home'
import { H } from './Admin'
import { RecoveryCodes } from './Security'

type Sess = { id: string; current: boolean; ip: string | null; device: string | null; browser: string | null; os: string | null; place: string | null; how: string | null; created_at: string; last_seen_at: string | null }
type Attempt = { outcome: string; at: string; ip: string | null; browser: string | null; os: string | null; place: string | null }
type Profile = { id: string; name: string | null; email: string; role: string; two_factor: { enabled: boolean; since: string | null; recovery_left: number }; sessions: Sess[]; history: Attempt[] }

const OUTCOME: Record<string, [string, 'up' | 'down' | 'warn' | 'neutral']> = {
  success: ['Signed in', 'up'], failed: ['Wrong password', 'down'], challenged: ['Asked for code', 'neutral'], code_failed: ['Wrong code', 'down'], blocked: ['Blocked', 'warn'],
}
const DeviceIcon = ({ d }: { d: string | null }) => (d === 'mobile' ? <Smartphone className="size-5" /> : d === 'tablet' ? <Tablet className="size-5" /> : <Laptop className="size-5" />)

function Panel({ title, sub, children }: { title: string; sub?: ReactNode; children: ReactNode }) {
  return (
    <Card className="space-y-4">
      <div>
        <span className="block font-semibold">{title}</span>
        {sub && <span className="block text-sm text-ink-3">{sub}</span>}
      </div>
      {children}
    </Card>
  )
}

/** A small form that sends `fields` and shows the server's field errors under each input. */
function useForm<T extends Record<string, string>>(init: T) {
  const [f, setF] = useState(init)
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)
  const [ok, setOk] = useState('')
  const bind = (k: keyof T & string) => ({ value: f[k], onChange: (e: React.ChangeEvent<HTMLInputElement>) => setF({ ...f, [k]: e.target.value }), error: err?.field(k) })
  async function send(fn: () => Promise<unknown>, done: string, reset?: Partial<T>) {
    setBusy(true)
    setErr(null)
    setOk('')
    try {
      await fn()
      setOk(done)
      if (reset) setF({ ...f, ...reset })
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }
  const general = err && !Object.keys(err.errors).length ? err.message : ''
  return { f, bind, send, busy, ok, general }
}

/** Admin → My profile (superadmin): name, sign-in email, password, authenticator and sign-ins. */
export default function AdminProfile() {
  const qc = useQueryClient()
  const { refresh } = useSession()
  const q = useQuery({ queryKey: ['admin', 'profile'], queryFn: () => api<Profile>('admin/profile') })
  const set = (p: Profile) => qc.setQueryData(['admin', 'profile'], p)
  const name = useForm({ name: '' })
  const email = useForm({ email: '', password: '', code: '' })
  const pw = useForm({ current_password: '', code: '', password: '', password_confirmation: '' })
  const rc = useForm({ code: '' })
  const rep = useForm({ password: '', code: '' })
  const [codes, setCodes] = useState<string[] | null>(null)
  const [replacing, setReplacing] = useState(false)
  if (!q.data) return <Spinner />
  const d = q.data

  return (
    <>
      <H>My profile</H>
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Panel title="Name" sub="Shown to your team and in the audit log.">
          <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); name.send(async () => { set(await put<Profile>('admin/profile', { name: name.f.name || d.name })); refresh() }, 'Saved.') }}>
            <Field label="Your name" className="flex-1" placeholder={d.name ?? ''} {...name.bind('name')} />
            <Button className="mt-7" busy={name.busy} type="submit">Save</Button>
          </form>
          {name.ok && <p className="text-sm text-up">{name.ok}</p>}
        </Panel>

        <Panel title="Two-step sign-in" sub="A code from your authenticator app is needed at every sign-in.">
          <div className="flex flex-wrap items-center gap-2 text-sm">
            <Badge tone="up"><ShieldCheck className="size-3.5" /> Authenticator app on</Badge>
            {d.two_factor.since && <span className="text-ink-3">since {ago(d.two_factor.since)}</span>}
            <Badge tone={d.two_factor.recovery_left <= 3 ? 'warn' : 'neutral'}>{d.two_factor.recovery_left} recovery codes left</Badge>
          </div>
          {codes ? (
            <RecoveryCodes codes={codes} doneLabel="Done" onDone={() => setCodes(null)} />
          ) : (
            <form className="flex flex-wrap items-end gap-2" onSubmit={(e) => { e.preventDefault(); rc.send(async () => { const r = await post<{ recovery_codes: string[]; profile: Profile }>('admin/profile/recovery-codes', { code: rc.f.code }); set(r.profile); setCodes(r.recovery_codes) }, '', { code: '' }) }}>
              <Field label="Code from your app" className="min-w-40 flex-1" inputMode="numeric" autoComplete="one-time-code" {...rc.bind('code')} />
              <Button variant="soft" busy={rc.busy} type="submit"><KeyRound className="size-4" /> New recovery codes</Button>
            </form>
          )}
          {!replacing ? (
            <button type="button" className="text-sm font-semibold text-brand" onClick={() => setReplacing(true)}>Moving to a new phone? Replace the authenticator</button>
          ) : (
            <form className="space-y-3 rounded-2xl bg-surface-2 p-3" onSubmit={(e) => { e.preventDefault(); rep.send(async () => { await post('admin/profile/replace-authenticator', rep.f); await refresh() }, '') }}>
              <p className="text-sm text-ink-2">This removes the current authenticator and shows a new QR code. Scan it with the new phone before you leave the page.</p>
              <Field label="Password" type="password" autoComplete="current-password" {...rep.bind('password')} />
              <Field label="Code from your current app" inputMode="numeric" autoComplete="one-time-code" {...rep.bind('code')} />
              {rep.general && <ErrorNote>{rep.general}</ErrorNote>}
              <div className="flex gap-2"><Button busy={rep.busy} type="submit">Replace</Button><Button variant="ghost" type="button" onClick={() => setReplacing(false)}>Cancel</Button></div>
            </form>
          )}
        </Panel>

        <Panel title="Sign-in email" sub={<>Now <b className="text-ink-2">{d.email}</b>. The old address is told about the change.</>}>
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); email.send(async () => { set(await put<Profile>('admin/profile/email', email.f)); refresh() }, 'Email changed.', { password: '', code: '' }) }}>
            <Field label="New email" type="email" autoComplete="email" {...email.bind('email')} />
            <div className="grid grid-cols-2 gap-2">
              <Field label="Password" type="password" autoComplete="current-password" {...email.bind('password')} />
              <Field label="App code" inputMode="numeric" autoComplete="one-time-code" {...email.bind('code')} />
            </div>
            {email.general && <ErrorNote>{email.general}</ErrorNote>}
            {email.ok && <p className="text-sm text-up">{email.ok}</p>}
            <Button busy={email.busy} type="submit">Change email</Button>
          </form>
        </Panel>

        <Panel title="Password" sub="At least 10 characters. Your other devices are signed out.">
          <form className="space-y-3" onSubmit={(e) => { e.preventDefault(); pw.send(async () => set(await put<Profile>('admin/profile/password', pw.f)), 'Password changed. Other devices were signed out.', { current_password: '', code: '', password: '', password_confirmation: '' }) }}>
            <div className="grid grid-cols-2 gap-2">
              <Field label="Current password" type="password" autoComplete="current-password" {...pw.bind('current_password')} />
              <Field label="App code" inputMode="numeric" autoComplete="one-time-code" {...pw.bind('code')} />
            </div>
            <div className="grid grid-cols-2 gap-2">
              <Field label="New password" type="password" autoComplete="new-password" {...pw.bind('password')} />
              <Field label="New password again" type="password" autoComplete="new-password" {...pw.bind('password_confirmation')} />
            </div>
            {pw.general && <ErrorNote>{pw.general}</ErrorNote>}
            {pw.ok && <p className="text-sm text-up">{pw.ok}</p>}
            <Button busy={pw.busy} type="submit">Change password</Button>
          </form>
        </Panel>

        <Panel title="Signed-in devices" sub="Anything you don't recognise? Sign it out, then change your password.">
          <ul className="divide-y divide-line">
            {d.sessions.map((s) => (
              <li key={s.id} className="flex items-center gap-3 py-2.5">
                <span className="text-ink-3"><DeviceIcon d={s.device} /></span>
                <span className="min-w-0 flex-1 text-sm">
                  <span className="block font-semibold">{s.browser ?? 'Browser'} on {s.os ?? 'unknown'} {s.current && <Badge tone="brand">This device</Badge>}</span>
                  <span className="block truncate text-ink-3">{s.place ? `near ${s.place} · ` : ''}{s.ip} · active {ago(s.last_seen_at ?? s.created_at)}</span>
                </span>
                {!s.current && <button className="text-sm font-semibold text-down" onClick={async () => { await del(`security/sessions/${s.id}`); q.refetch() }}>Sign out</button>}
              </li>
            ))}
          </ul>
          {d.sessions.length > 1 && <Button variant="soft" onClick={async () => { await post('security/sessions/revoke-others'); q.refetch() }}>Sign out everywhere else</Button>}
        </Panel>

        <Panel title="Recent sign-ins">
          {!d.history.length ? <p className="py-4 text-center text-ink-3">No sign-ins recorded yet.</p> : (
            <ul className="divide-y divide-line">
              {d.history.slice(0, 12).map((a, i) => {
                const [label, tone] = OUTCOME[a.outcome] ?? [a.outcome, 'neutral']
                return (
                  <li key={i} className="flex items-center gap-3 py-2 text-sm">
                    <span className="w-24 shrink-0 text-ink-3 tabular">{stamp(a.at)}</span>
                    <span className="min-w-0 flex-1 truncate">{a.browser ?? '—'} · {a.os ?? '—'}{a.place ? ` · ${a.place}` : ''} · {a.ip ?? ''}</span>
                    <Badge tone={tone}>{label}</Badge>
                  </li>
                )
              })}
            </ul>
          )}
        </Panel>
      </div>
    </>
  )
}
