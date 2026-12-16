import { useQueryClient } from '@tanstack/react-query'
import { Check, Copy, Download, KeyRound, ShieldCheck, Smartphone } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { Navigate, useNavigate } from 'react-router'
import { OtpInput } from '../../components/OtpInput'
import { Button, Card, ErrorNote, Field, Logo, Spinner } from '../../components/ui'
import { api, post, type ApiError } from '../../lib/api'
import { A } from '../../lib/admin'
import { afterSignOut, confirmSignedIn, isAdmin, signOut, useSession } from '../../lib/session'
import type { User } from '../../lib/types'

/** A quiet, centred page for the console's own sign-in and its authenticator steps. */
function Frame({ title, subtitle, children }: { title: string; subtitle?: ReactNode; children: ReactNode }) {
  return (
    <div className="mx-auto flex min-h-dvh w-full max-w-md flex-col justify-center px-5 py-10">
      <div className="mb-6 flex items-center gap-3">
        <Logo size={26} />
        <span className="rounded-full bg-surface-2 px-2.5 py-1 text-xs font-semibold text-ink-3">Staff</span>
      </div>
      <h1 className="text-2xl font-bold tracking-tight">{title}</h1>
      {subtitle && <p className="mt-1.5 text-[15px] text-ink-2">{subtitle}</p>}
      <div className="mt-6 space-y-4">{children}</div>
    </div>
  )
}

/** Six digits from the app, or (one tap away) a recovery code. */
export function CodeEntry({ busy, err, onSubmit }: { busy: boolean; err: string; onSubmit: (code: string) => void }) {
  const [recovery, setRecovery] = useState(false)
  const [code, setCode] = useState('')
  useEffect(() => setCode(''), [err])
  return (
    <>
      {recovery ? (
        <Field label="Recovery code" placeholder="xxxxx-xxxxx" autoComplete="off" autoCapitalize="none" spellCheck={false} value={code}
          onChange={(e) => setCode(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && code.trim() && onSubmit(code)} error={err || undefined} autoFocus />
      ) : (
        <>
          <OtpInput length={6} value={code} onChange={setCode} onComplete={onSubmit} error={!!err} disabled={busy} />
          {err && <ErrorNote>{err}</ErrorNote>}
        </>
      )}
      <Button block busy={busy} disabled={recovery ? code.trim().length < 10 : code.length !== 6} onClick={() => onSubmit(code)}>Continue</Button>
      <p className="text-center text-sm text-ink-3">
        <button type="button" className="font-semibold text-brand" onClick={() => { setRecovery(!recovery); setCode('') }}>
          {recovery ? 'Use the authenticator app' : 'Lost your phone? Use a recovery code'}
        </button>
      </p>
    </>
  )
}

/** /<hidden>/login: staff only. Customers' accounts get the same "don't match" as a wrong password. */
export function AdminLogin() {
  const qc = useQueryClient()
  const nav = useNavigate()
  const { user } = useSession()
  const [f, setF] = useState({ email: '', password: '' })
  const [step, setStep] = useState<'password' | 'code'>('password')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  if (user && isAdmin(user) && step === 'password') return <Navigate to={A} replace />

  async function signIn(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr('')
    try {
      await afterSignOut()
      const res = await post<{ user: User | null; two_factor?: { method: string } }>('admin/login', f)
      if (!res.user && res.two_factor) return setStep('code')
      await confirmSignedIn(qc)
      nav(A, { replace: true })
    } catch (e) {
      const x = e as ApiError
      setErr(x.field?.('email') ?? x.message)
    } finally {
      setBusy(false)
    }
  }

  async function code(c: string) {
    setBusy(true)
    setErr('')
    try {
      await post('auth/2fa', { code: c })
      await confirmSignedIn(qc)
      nav(A, { replace: true })
    } catch (e) {
      const x = e as ApiError
      setErr(x.field?.('code') ?? x.message)
    } finally {
      setBusy(false)
    }
  }

  if (step === 'code') {
    return (
      <Frame title="Enter your code" subtitle="Open your authenticator app and type the 6-digit code for PipStream.">
        <CodeEntry busy={busy} err={err} onSubmit={code} />
        <p className="text-center text-sm text-ink-3"><button type="button" className="font-semibold text-brand" onClick={() => { setStep('password'); setErr('') }}>Start again</button></p>
      </Frame>
    )
  }
  return (
    <Frame title="Staff sign-in" subtitle="Password, then a code from your authenticator app.">
      <form onSubmit={signIn} className="space-y-4">
        <Field label="Email" type="email" autoComplete="username" required value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} autoFocus />
        <Field label="Password" type="password" autoComplete="current-password" required value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} />
        {err && <ErrorNote>{err}</ErrorNote>}
        <Button block busy={busy} type="submit">Continue</Button>
      </form>
    </Frame>
  )
}

/** The recovery codes, shown once: copy, download, and a tick before moving on. */
export function RecoveryCodes({ codes, onDone, doneLabel = 'Open the admin console' }: { codes: string[]; onDone: () => void; doneLabel?: string }) {
  const [saved, setSaved] = useState(false)
  const [copied, setCopied] = useState(false)
  const text = `PipStream staff recovery codes (each works once)\n${codes.join('\n')}\n`
  return (
    <div className="space-y-4">
      <Card className="grid grid-cols-2 gap-x-4 gap-y-2 font-mono text-[15px] tabular">
        {codes.map((c) => <span key={c}>{c}</span>)}
      </Card>
      <div className="flex gap-2">
        <Button variant="soft" className="flex-1" onClick={() => navigator.clipboard?.writeText(text).then(() => setCopied(true))}>
          {copied ? <Check className="size-4" /> : <Copy className="size-4" />} {copied ? 'Copied' : 'Copy'}
        </Button>
        <a className="inline-flex min-h-12 flex-1 items-center justify-center gap-2 rounded-2xl bg-brand-soft px-5 text-[15px] font-semibold text-brand"
          href={`data:text/plain;charset=utf-8,${encodeURIComponent(text)}`} download="pipstream-recovery-codes.txt" onClick={() => setSaved(true)}>
          <Download className="size-4" /> Download
        </a>
      </div>
      <label className="flex items-start gap-3 text-sm text-ink-2">
        <input type="checkbox" className="mt-0.5 size-4 accent-[var(--brand)]" checked={saved} onChange={(e) => setSaved(e.target.checked)} />
        I saved these codes somewhere safe (a password manager, or printed). They won't be shown again.
      </label>
      <Button block disabled={!saved} onClick={onDone}>{doneLabel}</Button>
    </div>
  )
}

type Setup = { secret: string; uri: string; qr: string; account: string }

/** Scan, confirm with a first code, save the recovery codes. Also used after "Replace authenticator". */
export function TwoFactorSetup({ onDone }: { onDone: () => void }) {
  const [s, setS] = useState<Setup | null>(null)
  const [loadErr, setLoadErr] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const [code, setCode] = useState('')
  const [codes, setCodes] = useState<string[] | null>(null)
  const { user } = useSession()
  const qc = useQueryClient()
  const nav = useNavigate()
  useEffect(() => {
    api<Setup>('admin/two-factor/setup').then(setS, (e) => setLoadErr((e as ApiError).message))
  }, [])

  async function confirm(c: string) {
    setBusy(true)
    setErr('')
    try {
      const r = await post<{ recovery_codes: string[] }>('admin/two-factor/confirm', { code: c })
      setCodes(r.recovery_codes)
    } catch (e) {
      setErr((e as ApiError).field('code') ?? (e as ApiError).message)
      setCode('')
    } finally {
      setBusy(false)
    }
  }

  if (codes) {
    return (
      <Frame title="Save your recovery codes" subtitle="If you lose your phone, each of these signs you in once instead of an app code.">
        <RecoveryCodes codes={codes} onDone={async () => { await qc.invalidateQueries({ queryKey: ['me'] }); onDone() }} />
      </Frame>
    )
  }
  return (
    <Frame title="Set up two-step sign-in" subtitle={<>The admin console needs a code from an authenticator app every time you sign in{user?.role === 'superadmin' ? ', because this account can change everything' : ''}.</>}>
      {loadErr && <ErrorNote>{loadErr}</ErrorNote>}
      {!s && !loadErr && <Spinner />}
      {s && (
        <>
          <ol className="space-y-3 text-[15px] text-ink-2">
            <li className="flex gap-3"><Smartphone className="mt-0.5 size-5 shrink-0 text-brand" /> Open Google Authenticator, 1Password, Authy or Microsoft Authenticator and add an account.</li>
            <li className="flex gap-3"><KeyRound className="mt-0.5 size-5 shrink-0 text-brand" /> Scan this QR code, or type the key by hand.</li>
          </ol>
          <Card className="flex flex-col items-center gap-3">
            <img src={s.qr} alt="QR code for your authenticator app" width={200} height={200} className="rounded-xl bg-white p-2" />
            <span className="text-xs text-ink-3">{s.account}</span>
            <code className="select-all break-all rounded-lg bg-surface-2 px-3 py-2 text-center font-mono text-sm tracking-wide">{s.secret}</code>
            <a href={s.uri} className="text-sm font-semibold text-brand md:hidden">Open in authenticator app</a>
          </Card>
          <p className="flex gap-3 text-[15px] text-ink-2"><ShieldCheck className="mt-0.5 size-5 shrink-0 text-brand" /> Type the 6-digit code it shows:</p>
          <OtpInput length={6} value={code} onChange={setCode} onComplete={confirm} error={!!err} disabled={busy} />
          {err && <ErrorNote>{err}</ErrorNote>}
          <Button block busy={busy} disabled={code.length !== 6} onClick={() => confirm(code)}>Turn on</Button>
        </>
      )}
      <p className="text-center text-sm text-ink-3"><button type="button" className="font-semibold text-brand" onClick={() => signOut(qc, nav)}>Sign out</button></p>
    </Frame>
  )
}

/** Signed in before the authenticator existed, or restored by "remember me": one code opens the console. */
export function TwoFactorVerify({ onDone }: { onDone: () => void }) {
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const qc = useQueryClient()
  const nav = useNavigate()
  async function verify(c: string) {
    setBusy(true)
    setErr('')
    try {
      await post('admin/two-factor/verify', { code: c })
      await qc.invalidateQueries({ queryKey: ['me'] })
      onDone()
    } catch (e) {
      setErr((e as ApiError).field('code') ?? (e as ApiError).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Frame title="Enter your code" subtitle="Open your authenticator app and type the 6-digit code for PipStream to open the admin console.">
      <CodeEntry busy={busy} err={err} onSubmit={verify} />
      <p className="text-center text-sm text-ink-3"><button type="button" className="font-semibold text-brand" onClick={() => signOut(qc, nav)}>Sign out</button></p>
    </Frame>
  )
}
