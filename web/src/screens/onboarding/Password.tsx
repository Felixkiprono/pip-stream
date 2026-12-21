import { useEffect, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { Button, ErrorNote, Field, Step } from '../../components/ui'
import { ApiError, post } from '../../lib/api'
import { homeFor, useSession } from '../../lib/session'
import type { User } from '../../lib/types'

/** "Forgot password": emails a reset link. Same answer whether or not the email has an account. */
export function ForgotPassword() {
  const [email, setEmail] = useState('')
  const [sent, setSent] = useState('')
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      const r = await post<{ message: string }>('auth/forgot-password', { email })
      setSent(r.message)
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="contents">
      <Step
        back="/login"
        title="Reset your password"
        subtitle="Enter the email you signed up with. We'll send you a link to choose a new password."
        action={
          <div className="space-y-3">
            <Button type="submit" block busy={busy} disabled={!!sent}>
              {sent ? 'Link sent' : 'Send reset link'}
            </Button>
            <p className="text-center text-sm text-ink-3">
              Remembered it? <Link className="font-semibold text-brand" to="/login">Sign in</Link>
            </p>
          </div>
        }
      >
        <Field label="Email" type="email" inputMode="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} error={err?.field('email')} required />
        {sent && <p className="anim-rise rounded-2xl bg-up-soft px-4 py-3 text-sm font-medium text-up">{sent} Check your inbox and spam folder.</p>}
        {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
      </Step>
    </form>
  )
}

/** The page email links open: /verify-email?token=… (confirm after sign-up, or a new email after a change). */
export function VerifyEmail() {
  const [params] = useSearchParams()
  const { user, refresh } = useSession()
  const token = params.get('token') ?? ''
  const [state, setState] = useState<{ ok?: boolean; text: string } | null>(null)
  useEffect(() => {
    if (!token || state) return
    post<{ purpose: 'verify' | 'change'; email: string }>('auth/verify-email', { token })
      .then((r) => {
        setState({ ok: true, text: r.purpose === 'change' ? `Your sign-in email is now ${r.email}.` : `Thanks, ${r.email} is confirmed.` })
        refresh()
      })
      .catch((e) => setState({ ok: false, text: e instanceof ApiError ? (e.field('token') ?? e.message) : (e as Error).message }))
  }, [token]) // eslint-disable-line react-hooks/exhaustive-deps
  const done = state?.ok
  return (
    <Step
      back={false}
      title={done ? 'Email confirmed' : state ? "That link didn't work" : 'Confirming your email…'}
      subtitle={!token ? 'This link is missing its code. Open it again from the email.' : state?.text ?? ''}
      action={<Link to={user ? '/app' : '/login'} className="flex h-12 w-full items-center justify-center rounded-2xl bg-brand font-semibold text-brand-ink">{user ? 'Go to PipStream' : 'Sign in'}</Link>}
    >
      {state && !done && user && <p className="text-sm text-ink-2">You can ask for a new link in Settings.</p>}
    </Step>
  )
}

/** The page the reset email links to: /reset-password?token=…&email=… */
export function ResetPassword() {
  const [params] = useSearchParams()
  const nav = useNavigate()
  const { refresh } = useSession()
  const token = params.get('token') ?? ''
  const [email, setEmail] = useState(params.get('email') ?? '')
  const [password, setPassword] = useState('')
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      const { user, two_factor } = await post<{ user: User | null; two_factor?: boolean }>('auth/reset-password', { token, email, password })
      await refresh()
      nav(user ? homeFor(user) : '/login', { replace: true, state: two_factor ? { notice: 'Password changed. Sign in with it and the code we email you.' } : undefined })
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form onSubmit={submit} className="contents">
      <Step
        back="/login"
        title="Choose a new password"
        subtitle="Pick something you don't use anywhere else. Every device signed in with the old password is signed out."
        action={
          <Button type="submit" block busy={busy} disabled={!token}>
            Save new password
          </Button>
        }
      >
        {!token && (
          <ErrorNote>
            This link is missing its code. <Link className="underline" to="/forgot-password">Ask for a new link</Link>.
          </ErrorNote>
        )}
        <Field label="Email" type="email" inputMode="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} error={err?.field('email')} required />
        <Field label="New password" type="password" autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} error={err?.field('password')} hint="At least 8 characters." required />
        {err?.field('email')?.includes('expired') && (
          <p className="text-sm"><Link className="font-semibold text-brand" to="/forgot-password">Send me a new link</Link></p>
        )}
        {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
      </Step>
    </form>
  )
}
