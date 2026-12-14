import { useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { OtpInput } from '../../components/OtpInput'
import { Button, ErrorNote, Field, Step } from '../../components/ui'
import { ApiError, post } from '../../lib/api'
import { isAdmin, nextStep, useSession } from '../../lib/session'
import type { User } from '../../lib/types'

export default function Auth({ mode }: { mode: 'signup' | 'login' }) {
  const nav = useNavigate()
  const { refresh } = useSession()
  const [f, setF] = useState({ name: '', email: '', password: '', accept_terms: false })
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)
  const [twoStep, setTwoStep] = useState<{ email: string; minutes: number } | null>(null)
  const signup = mode === 'signup'

  if (twoStep) return <CodeStep info={twoStep} onBack={() => setTwoStep(null)} />

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      const res = await post<{ user: User | null; two_factor?: { email: string; minutes: number } }>(signup ? 'auth/register' : 'auth/login', signup ? f : { email: f.email, password: f.password })
      if (!res.user && res.two_factor) return setTwoStep(res.two_factor)
      const user = res.user!
      await refresh()
      nav(isAdmin(user) ? '/admin' : nextStep(user), { replace: true })
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="contents">
      <Step
        step={signup ? 1 : undefined}
        back="/"
        title={signup ? 'Create your account' : 'Welcome back'}
        subtitle={signup ? 'It takes a minute. You start on a Practice account with simulated money, so you can test everything before any real account is involved.' : 'Sign in to see your trades.'}
        action={
          <div className="space-y-3">
            <Button type="submit" block busy={busy}>
              {signup ? 'Create account' : 'Sign in'}
            </Button>
            <p className="text-center text-sm text-ink-3">
              {signup ? (
                <>
                  Have an account? <Link className="font-semibold text-brand" to="/login">Sign in</Link>
                </>
              ) : (
                <>
                  New here? <Link className="font-semibold text-brand" to="/signup">Create an account</Link>
                </>
              )}
            </p>
          </div>
        }
      >
        {signup && (
          <Field label="Your name" autoComplete="name" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} error={err?.field('name')} required />
        )}
        <Field label="Email" type="email" inputMode="email" autoComplete="email" value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} error={err?.field('email')} required />
        <Field
          label="Password"
          type="password"
          autoComplete={signup ? 'new-password' : 'current-password'}
          value={f.password}
          onChange={(e) => setF({ ...f, password: e.target.value })}
          error={err?.field('password')}
          hint={signup ? 'At least 8 characters.' : <Link className="font-semibold text-brand" to="/forgot-password">Forgot your password?</Link>}
          required
        />
        {signup && <RiskSummary />}
        {signup && (
          <label className="flex items-start gap-3 rounded-2xl border border-line bg-surface p-3.5 text-[14px] leading-snug text-ink-2">
            <input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-[var(--brand)]" checked={f.accept_terms}
              onChange={(e) => setF({ ...f, accept_terms: e.target.checked })} required />
            <span>
              I am 18 or older and I accept the <LegalLink to="/terms">Terms of Service</LegalLink>, <LegalLink to="/privacy">Privacy Policy</LegalLink> and{' '}
              <LegalLink to="/risk">Risk Disclosure</LegalLink>. I understand forex trading is high risk and PipStream is not financial advice.
              {err?.field('accept_terms') && <span className="mt-1.5 block text-down">{err.field('accept_terms')}</span>}
            </span>
          </label>
        )}
        {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
      </Step>
    </form>
  )
}

/** The key risks in plain words, before the consent box (the full documents are linked). */
export function RiskSummary() {
  return (
    <div className="rounded-2xl border border-warn/30 bg-warn-soft/60 p-3.5 text-[13.5px] leading-snug text-ink-2">
      <p className="font-semibold text-ink">Before you start</p>
      <ul className="mt-1.5 list-disc space-y-1 pl-4">
        <li>PipStream copies the trades your chosen channels post, using the settings you choose. It does not give advice and cannot promise profits or prevent losses.</li>
        <li>Forex, gold and CFDs are leveraged. You can lose money quickly, including more than you expect.</li>
        <li>Automation repeats mistakes fast: a wrong setting, an unclear post, a delay or an outage can cause losing trades.</li>
        <li>Start on the Practice account or a MetaTrader <b>demo</b> account. Moving to a live account is your choice, never a requirement.</li>
        <li>You can pause copying any time from Home, and disconnect a broker or channel in one tap.</li>
      </ul>
    </div>
  )
}

/** Second step of sign-in: the code we emailed. */
function CodeStep({ info, onBack }: { info: { email: string; minutes: number }; onBack: () => void }) {
  const nav = useNavigate()
  const { refresh } = useSession()
  const [code, setCode] = useState('')
  const [err, setErr] = useState('')
  const [note, setNote] = useState('')
  const [busy, setBusy] = useState(false)

  async function verify(c = code) {
    if (c.length !== 6) return
    setBusy(true)
    setErr('')
    try {
      const { user } = await post<{ user: User }>('auth/2fa', { code: c })
      await refresh()
      nav(isAdmin(user) ? '/admin' : nextStep(user), { replace: true })
    } catch (e) {
      setErr((e as ApiError).field('code') ?? (e as ApiError).message)
      setCode('')
    } finally {
      setBusy(false)
    }
  }

  async function resend() {
    setErr('')
    try {
      await post('auth/2fa/resend')
      setNote('A new code is on its way. Earlier codes no longer work.')
    } catch (e) {
      setErr((e as ApiError).field('code') ?? (e as ApiError).message)
    }
  }

  return (
    <Step
      title="Check your email"
      subtitle={`We sent a 6-digit code to ${info.email}. It works once and expires in ${info.minutes} minutes.`}
      action={
        <div className="space-y-3">
          <Button block busy={busy} disabled={code.length !== 6} onClick={() => verify()}>Sign in</Button>
          <p className="text-center text-sm text-ink-3">
            <button type="button" className="font-semibold text-brand" onClick={resend}>Send a new code</button>
            {' · '}
            <button type="button" className="font-semibold text-brand" onClick={onBack}>Start again</button>
          </p>
        </div>
      }
    >
      <OtpInput length={6} value={code} onChange={setCode} onComplete={verify} error={!!err} disabled={busy} />
      {err && <ErrorNote>{err}</ErrorNote>}
      {note && <p className="text-sm text-ink-3">{note}</p>}
      <p className="text-sm text-ink-3">No email? Check spam. Lost access to your inbox? Contact support@pips.stream from another address and we will verify it's you before changing anything.</p>
    </Step>
  )
}

/** Opens in a new tab so the half-filled form isn't lost. */
function LegalLink({ to, children }: { to: string; children: React.ReactNode }) {
  return <Link className="font-semibold text-brand underline-offset-2 hover:underline" to={to} target="_blank" rel="noopener">{children}</Link>
}
