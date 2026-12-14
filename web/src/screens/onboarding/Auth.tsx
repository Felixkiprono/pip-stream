import { useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { OtpInput } from '../../components/OtpInput'
import { Button, ErrorNote, Field, Spinner, Step } from '../../components/ui'
import { api, ApiError, post } from '../../lib/api'
import { afterSignOut, isAdmin, nextStep, useSession } from '../../lib/session'
import type { User } from '../../lib/types'

export default function Auth({ mode }: { mode: 'signup' | 'login' }) {
  const nav = useNavigate()
  const { refresh } = useSession()
  const [f, setF] = useState({ name: '', email: '', password: '', accept_terms: false })
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)
  const [twoStep, setTwoStep] = useState<{ email: string; minutes: number } | null>(null)
  const [params, setParams] = useSearchParams()
  const signup = mode === 'signup'
  const googleOn = useQuery({ queryKey: ['google-enabled'], queryFn: () => api<{ enabled: boolean }>('auth/google/enabled'), staleTime: 300_000 }).data?.enabled
  const back = params.get('google')

  // back from Google with two-step sign-in on: the code was emailed, ask for it here
  useEffect(() => {
    if (params.get('step') !== 'code') return
    api<{ two_factor: { email: string; minutes: number } | null }>('auth/2fa/pending').then((r) => {
      if (r.two_factor) setTwoStep(r.two_factor)
      setParams({}, { replace: true })
    })
  }, [params, setParams])

  if (twoStep) return <CodeStep info={twoStep} onBack={() => setTwoStep(null)} />
  if (signup && back === 'terms') return <GoogleFinish onBack={() => setParams({}, { replace: true })} />

  async function google() {
    await afterSignOut()
    // without the tick, a new account is asked to accept the terms after Google
    window.location.href = signup && f.accept_terms ? '/auth/google?terms=1' : '/auth/google'
  }

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      await afterSignOut() // a sign-out still finishing must not end this new session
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
        {googleOn && (
          <>
            <GoogleButton onClick={google} />
            {back && GOOGLE_BACK[back] && <ErrorNote>{GOOGLE_BACK[back]}</ErrorNote>}
            <div className="flex items-center gap-3 text-xs font-semibold uppercase tracking-wide text-ink-3">
              <span className="h-px flex-1 bg-line" /> or with email <span className="h-px flex-1 bg-line" />
            </div>
          </>
        )}
        {!googleOn && back && GOOGLE_BACK[back] && <ErrorNote>{GOOGLE_BACK[back]}</ErrorNote>}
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
        {signup && <p className="text-[13px] text-ink-3">Before you start: <LegalLink to="/what-we-do">what PipStream does and doesn't do</LegalLink>.</p>}
        {signup && (
          <label className="flex items-start gap-3 rounded-2xl border border-line bg-surface p-3.5 text-[14px] leading-snug text-ink-2">
            <input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-[var(--brand)]" checked={f.accept_terms}
              onChange={(e) => setF({ ...f, accept_terms: e.target.checked })} required />
            <span>
              I am 18 or older and I accept the <LegalLink to="/terms">Terms of Service</LegalLink>, <LegalLink to="/software-licence">Software Licence</LegalLink>, <LegalLink to="/privacy">Privacy Policy</LegalLink> and{' '}
              <LegalLink to="/risk-disclosure">Risk Disclosure</LegalLink>. I understand forex trading is high risk and PipStream is not financial advice.
              {err?.field('accept_terms') && <span className="mt-1.5 block text-down">{err.field('accept_terms')}</span>}
            </span>
          </label>
        )}
        {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
      </Step>
    </form>
  )
}

/** Why a Google sign-in came back without signing in (?google=… from the server). */
const GOOGLE_BACK: Record<string, string> = {
  off: "Sign in with Google isn't available right now. Use your email and password.",
  expired: 'That took too long, or started in another browser. Press Continue with Google again.',
  cancelled: 'Google sign-in was cancelled.',
  failed: "Google couldn't confirm who you are. Please try again.",
  unverified: "Google hasn't verified that account's email address. Use another Google account, or your email and password.",
  taken: 'That Google account is already connected to a different PipStream account.',
  another: 'A different Google account is already connected to this PipStream account.',
  password: "An account with this email already exists. Sign in with its password once and we'll connect Google to it, so next time Google is enough.",
  suspended: 'This account is suspended. Contact support@pips.stream.',
}

export function GoogleButton({ onClick, label = 'Continue with Google' }: { onClick: () => void; label?: string }) {
  return (
    <button type="button" onClick={onClick}
      className="flex w-full items-center justify-center gap-3 rounded-2xl border border-line bg-surface px-4 py-3 font-semibold text-ink shadow-sm transition hover:bg-surface-2 active:scale-[0.99]">
      <svg viewBox="0 0 48 48" className="size-5" aria-hidden>
        <path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.4-.4-3.5z" />
        <path fill="#FF3D00" d="M6.3 14.7l6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z" />
        <path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-8l-6.5 5C9.5 39.6 16.2 44 24 44z" />
        <path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.4-.4-3.5z" />
      </svg>
      {label}
    </button>
  )
}

/** Back from Google with no PipStream account yet: the same risks and consent as the signup form. */
function GoogleFinish({ onBack }: { onBack: () => void }) {
  const nav = useNavigate()
  const { refresh } = useSession()
  const q = useQuery({ queryKey: ['google-pending'], queryFn: () => api<{ google: { email: string; name: string } | null }>('auth/google/pending') })
  const [accept, setAccept] = useState(false)
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)
  if (!q.data) return <Spinner />
  const g = q.data.google
  async function finish() {
    setBusy(true)
    setErr(null)
    try {
      const { user } = await post<{ user: User }>('auth/google/complete', { accept_terms: accept })
      await refresh()
      nav(nextStep(user), { replace: true })
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }
  if (!g) {
    return (
      <Step step={1} back="/" title="Create your account" subtitle="That Google sign-in timed out." action={<Button block onClick={onBack}>Start again</Button>}>
        <p className="text-ink-2">Press Continue with Google again to pick up where you left off.</p>
      </Step>
    )
  }
  return (
    <Step step={1} back="/" title="Create your account" subtitle={`Signing up as ${g.name} (${g.email}) with Google.`}
      action={<Button block busy={busy} disabled={!accept} onClick={finish}>Create account</Button>}>
      <RiskSummary />
      <label className="flex items-start gap-3 rounded-2xl border border-line bg-surface p-3.5 text-[14px] leading-snug text-ink-2">
        <input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-[var(--brand)]" checked={accept} onChange={(e) => setAccept(e.target.checked)} />
        <span>
          I am 18 or older and I accept the <LegalLink to="/terms">Terms of Service</LegalLink>, <LegalLink to="/software-licence">Software Licence</LegalLink>, <LegalLink to="/privacy">Privacy Policy</LegalLink> and{' '}
          <LegalLink to="/risk-disclosure">Risk Disclosure</LegalLink>. I understand forex trading is high risk and PipStream is not financial advice.
        </span>
      </label>
      {err && <ErrorNote>{err.field('accept_terms') ?? err.field('google') ?? err.message}</ErrorNote>}
      <p className="text-sm text-ink-3">Not you? <button type="button" className="font-semibold text-brand" onClick={onBack}>Use another account</button></p>
    </Step>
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
