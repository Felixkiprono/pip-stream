import { useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { Laptop, MailCheck, MapPin, ShieldCheck, Smartphone, Tablet } from 'lucide-react'
import { useState } from 'react'
import { Page, Section } from '../../components/AppShell'
import { OtpInput } from '../../components/OtpInput'
import { Badge, Button, Card, ErrorNote, Field, Spinner } from '../../components/ui'
import { api, ApiError, del, post } from '../../lib/api'
import { useSession } from '../../lib/session'
import { stamp } from './Home'

type Sess = { id: string; current: boolean; ip: string | null; device: string | null; browser: string | null; os: string | null; place: string | null; how: string | null; created_at: string; last_seen_at: string | null }
type Attempt = { outcome: string; at: string; ip: string | null; device: string | null; browser: string | null; os: string | null; place: string | null }
type Sec = { email: string; email_verified: boolean; two_factor: { email: boolean; since: string | null; masked: string }; sessions: Sess[]; history: Attempt[]; retention_days: number }

const OUTCOME: Record<string, [string, 'up' | 'down' | 'warn' | 'neutral']> = {
  success: ['Signed in', 'up'],
  failed: ['Wrong password', 'down'],
  challenged: ['Code emailed', 'neutral'],
  code_failed: ['Wrong code', 'down'],
  blocked: ['Blocked: too many tries', 'warn'],
}

const DeviceIcon = ({ d }: { d: string | null }) => (d === 'mobile' ? <Smartphone className="size-5" /> : d === 'tablet' ? <Tablet className="size-5" /> : <Laptop className="size-5" />)

/** Settings → Security: two-step sign-in, signed-in devices and recent sign-ins. */
export default function Security() {
  const qc = useQueryClient()
  const { refresh } = useSession()
  const q = useQuery({ queryKey: ['security'], queryFn: () => api<Sec>('security') })
  const [err, setErr] = useState('')
  if (!q.data) return <Spinner />
  const d = q.data
  const update = (s: Sec) => { qc.setQueryData(['security'], s); refresh() }

  return (
    <Page title="Security">
      <Section title="Two-step sign-in">
        <TwoStep sec={d} onChange={update} />
      </Section>

      <Section
        title="Signed-in devices"
        action={d.sessions.length > 1 && (
          <button className="text-sm font-semibold text-down" onClick={async () => {
            if (!window.confirm('Sign out every other device? This browser stays signed in.')) return
            try { update(await post<Sec>('security/sessions/revoke-others')) } catch (e) { setErr((e as Error).message) }
          }}>Sign out all others</button>
        )}
      >
        <Card className="py-1">
          <ul className="divide-y divide-line">
            {d.sessions.map((s) => (
              <li key={s.id} className="flex items-center gap-3 py-3">
                <span className="grid size-10 shrink-0 place-items-center rounded-2xl bg-surface-2 text-ink-2"><DeviceIcon d={s.device} /></span>
                <span className="min-w-0 flex-1">
                  <span className="flex flex-wrap items-center gap-2 font-semibold">{s.browser ?? 'Browser'} on {s.os ?? 'unknown system'} {s.current && <Badge tone="up">This device</Badge>}</span>
                  <span className="block truncate text-sm text-ink-3">
                    {s.place ? <><MapPin className="-mt-0.5 mr-0.5 inline size-3.5" />near {s.place} · </> : null}IP {s.ip ?? 'unknown'} · active {s.last_seen_at ? stamp(s.last_seen_at) : 'now'}
                  </span>
                </span>
                {!s.current && (
                  <button className="shrink-0 text-sm font-semibold text-down" onClick={async () => update(await del<Sec>(`security/sessions/${s.id}`))}>Sign out</button>
                )}
              </li>
            ))}
          </ul>
        </Card>
        {err && <ErrorNote>{err}</ErrorNote>}
        <p className="mt-2 px-1 text-xs text-ink-3">Places come from the IP address and are approximate. A VPN, a mobile network or a work network can show a different city or country. Don't recognise a device? Sign it out, then change your password.</p>
      </Section>

      <Section title="Recent sign-ins">
        <Card className="py-1">
          {!d.history.length ? <p className="py-6 text-center text-ink-3">No sign-ins recorded yet.</p> : (
            <ul className="divide-y divide-line">
              {d.history.map((a, i) => {
                const [label, tone] = OUTCOME[a.outcome] ?? [a.outcome, 'neutral']
                return (
                  <li key={i} className="flex items-center gap-3 py-2.5 text-sm">
                    <span className="w-28 shrink-0 text-ink-3 tabular">{stamp(a.at)}</span>
                    <span className="min-w-0 flex-1 truncate">{a.browser ?? '—'} · {a.os ?? '—'}{a.place ? ` · near ${a.place}` : ''} · {a.ip ?? ''}</span>
                    <Badge tone={tone}>{label}</Badge>
                  </li>
                )
              })}
            </ul>
          )}
        </Card>
        <p className="mt-2 px-1 text-xs text-ink-3">Kept for {d.retention_days} days, then deleted. Only you and authorised PipStream support staff can see it. We never store passwords or codes here.</p>
      </Section>
    </Page>
  )
}

function TwoStep({ sec, onChange }: { sec: Sec; onChange: (s: Sec) => void }) {
  const on = sec.two_factor.email
  const [stage, setStage] = useState<'idle' | 'password' | 'code'>('idle')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<ApiError | null>(null)

  async function send() {
    setBusy(true)
    setErr(null)
    try {
      await post('security/2fa/code', on ? { purpose: 'disable', password } : { purpose: 'enable' })
      setStage('code')
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }
  async function confirm(c = code) {
    if (c.length !== 6) return
    setBusy(true)
    setErr(null)
    try {
      onChange(await post<Sec>(on ? 'security/2fa/disable' : 'security/2fa/enable', on ? { code: c, password } : { code: c }))
      setStage('idle')
      setPassword('')
      setCode('')
    } catch (e) {
      setErr(e as ApiError)
      setCode('')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card className="space-y-3">
      <div className="flex items-start gap-3">
        <span className={clsx('grid size-10 shrink-0 place-items-center rounded-2xl', on ? 'bg-up-soft text-up' : 'bg-surface-2 text-ink-3')}>
          {on ? <ShieldCheck className="size-5" /> : <MailCheck className="size-5" />}
        </span>
        <span className="min-w-0 flex-1">
          <span className="flex items-center gap-2 font-semibold">Email codes {on ? <Badge tone="up">On</Badge> : <Badge>Off</Badge>}</span>
          <span className="block text-sm text-ink-3">
            {on ? `Signing in needs your password and a code sent to ${sec.two_factor.masked}.`
              : 'Ask for a code from your email as well as your password when you sign in. It stops someone who knows your password.'}
          </span>
        </span>
      </div>
      {stage === 'idle' && (
        <Button variant={on ? 'ghost' : 'primary'} onClick={() => (on ? setStage('password') : send())} busy={busy}>
          {on ? 'Turn off' : 'Turn on'}
        </Button>
      )}
      {stage === 'password' && (
        <div className="space-y-2">
          <Field label="Your password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} error={err?.field('password')} />
          <Button onClick={send} busy={busy} disabled={!password}>Email me a code</Button>
        </div>
      )}
      {stage === 'code' && (
        <div className="space-y-2">
          <p className="text-sm text-ink-2">Enter the 6-digit code we sent to {sec.two_factor.masked}.</p>
          <OtpInput length={6} value={code} onChange={setCode} onComplete={confirm} error={!!err} disabled={busy} />
        </div>
      )}
      {err && (err.field('code') || !Object.keys(err.errors).length) && <ErrorNote>{err.field('code') ?? err.message}</ErrorNote>}
      <p className="text-xs text-ink-3">Email codes protect you if your password leaks, but anyone who can read your inbox can read them too. Keep your email account secure. Authenticator apps and passkeys are planned.</p>
    </Card>
  )
}
