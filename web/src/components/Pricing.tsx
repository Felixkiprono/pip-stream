import { CircleCheck, Globe } from 'lucide-react'
import { useState, type FormEvent } from 'react'
import { post } from '../lib/api'
import type { AccessRequest, Plan, Pricing } from '../lib/types'
import { Button, ErrorNote } from './ui'

/** "$19": the real price. Whole dollars stay whole. */
export function usd(n: number) {
  return `$${n.toLocaleString('en-US', { minimumFractionDigits: Number.isInteger(n) ? 0 : 2, maximumFractionDigits: 2 })}`
}

/** "≈ EUR 18": an estimate only, never what's billed. */
export function approx(local: Plan['local']) {
  if (!local) return null
  return `≈ ${local.currency} ${local.amount.toLocaleString('en-US', { maximumFractionDigits: local.amount < 100 ? 1 : 0 })}`
}

/** The price: USD always, the estimate under it when the customer picked a currency. */
export function PriceTag({ plan, big, align = 'end' }: { plan: Plan; big?: boolean; align?: 'start' | 'end' | 'center' }) {
  const items = align === 'start' ? 'items-start' : align === 'center' ? 'items-center' : 'items-end'
  if (!plan.price) return <span className={big ? 'text-3xl font-bold' : 'font-bold'}>Free</span>
  const est = approx(plan.local)
  return (
    <span className={`inline-flex flex-col leading-tight ${items}`}>
      <span className={big ? 'text-3xl font-bold tabular' : 'font-bold tabular'}>
        {usd(plan.price)}<span className="text-sm font-medium text-ink-3"> /{plan.interval ?? 'month'}</span>
      </span>
      {est && <span className="text-xs text-ink-3 tabular" title="Estimate at today's exchange rate. Prices are in US dollars.">{est}</span>}
    </span>
  )
}

/**
 * Show prices in another currency, or in US dollars only (the default). USD is always the price;
 * the other currency is an estimate at today's rate.
 */
export function CurrencyPicker({ pricing, value, onChange, busy }: { pricing: Pricing; value: string; onChange: (c: string) => void; busy?: boolean }) {
  if (pricing.currencies.length < 2) return null // no rates right now: USD only
  const sug = pricing.suggested_currency
  const rank = (c: string) => (c === 'USD' ? 0 : c === sug ? 1 : 2)
  const list = [...pricing.currencies].sort((a, b) => rank(a.code) - rank(b.code) || a.name.localeCompare(b.name))
  return (
    <label className="inline-flex items-center gap-2 text-sm text-ink-2">
      <Globe className="size-4 shrink-0 text-ink-3" />
      <span className="sr-only">Show prices in</span>
      <select className="h-9 max-w-xs rounded-xl border border-line bg-surface px-2 text-sm text-ink" value={value} disabled={busy} onChange={(e) => onChange(e.target.value)}>
        {list.map((c) => (
          <option key={c.code} value={c.code}>
            {c.code === 'USD' ? 'USD · US dollar' : `${c.code} · ${c.name}`}{c.code === sug && sug !== 'USD' ? ' (your country)' : ''}
          </option>
        ))}
      </select>
    </label>
  )
}

/** Small print under prices: what is the price and what is an estimate. */
export function PriceNote({ pricing, className }: { pricing: Pricing; className?: string }) {
  const local = pricing.display_currency !== 'USD'
  return (
    <p className={className ?? 'text-xs text-ink-3'}>
      Prices are in US dollars.
      {local && (
        <>
          {' '}{pricing.display_currency} amounts are estimates at today's exchange rate
          {pricing.rates_source && <> (<a className="underline" href="https://www.exchangerate-api.com" target="_blank" rel="noreferrer">rates by {pricing.rates_source}</a>)</>}
          ; your bank or payment provider sets the final amount.
        </>
      )}
    </p>
  )
}

const OPEN = ['pending', 'contacted', 'invited']

/**
 * "Get early access" to a paid plan while it opens to new members in stages. Signed in: one tap
 * with the account email. Signed out: asks for an email. No card, nothing charged.
 */
export function EarlyAccess({ plan, request, currency, signedIn, onDone, onWithdraw }: {
  plan: Plan; request?: AccessRequest | null; currency?: string; signedIn: boolean
  onDone?: (r: AccessRequest | null) => void; onWithdraw?: () => Promise<void>
}) {
  const [email, setEmail] = useState('')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const [done, setDone] = useState('')
  const open = request && request.plan_id === plan.id && OPEN.includes(request.status)

  async function submit(e?: FormEvent) {
    e?.preventDefault()
    setBusy(true)
    setErr('')
    try {
      const r = await post<{ request: AccessRequest | null; message: string }>('early-access', { plan: plan.id, email: signedIn ? undefined : email, currency })
      setDone(r.message)
      onDone?.(r.request)
    } catch (x) {
      setErr((x as Error).message)
    } finally {
      setBusy(false)
    }
  }

  async function leave() {
    if (!onWithdraw) return
    setBusy(true)
    try {
      await onWithdraw()
      setDone('')
    } finally {
      setBusy(false)
    }
  }

  if (open) {
    return (
      <div className="space-y-1.5 text-center">
        <p className="flex items-center justify-center gap-2 font-semibold text-up">
          <CircleCheck className="size-5" /> {request.status === 'invited' ? `You're invited to ${plan.name}. Check your email.` : `You're on the early access list for ${plan.name}.`}
        </p>
        <p className="text-sm text-ink-3">We'll email {request.email} when your place opens. Nothing is charged until you choose to start.</p>
        {onWithdraw && <button type="button" className="text-xs font-semibold text-ink-3 underline" onClick={leave} disabled={busy}>Leave the list</button>}
      </div>
    )
  }
  if (done) return <p className="flex items-start justify-center gap-2 text-center text-sm font-semibold text-up"><CircleCheck className="mt-0.5 size-4 shrink-0" /> {done}</p>

  return (
    <form onSubmit={submit} className="space-y-2">
      {!signedIn && (
        <input
          type="email" required autoComplete="email" placeholder="you@example.com" value={email} onChange={(e) => setEmail(e.target.value)}
          className="h-12 w-full rounded-2xl border border-line bg-surface px-4 text-[15px] text-ink" aria-label="Email for early access"
        />
      )}
      <Button block busy={busy} type="submit">Get early access to {plan.name}</Button>
      <p className="text-center text-xs text-ink-3">{plan.name} is opening to new members in stages. Join the list and we'll email you when your place opens. No card needed, nothing is charged now.</p>
      <ErrorNote>{err}</ErrorNote>
    </form>
  )
}

/** What a plan includes, from its limits (Admin → Plans & pricing) and then its feature list. */
export function planPoints(p: Plan): string[] {
  const n = (x: number) => x.toLocaleString('en-US')
  return [
    p.channels != null ? `${n(p.channels)} Telegram channels` : 'Unlimited Telegram channels',
    p.demo_accounts != null || p.live_accounts != null
      ? `${n(p.demo_accounts ?? 0)} demo and ${n(p.live_accounts ?? 0)} live broker accounts`
      : `Up to ${n(p.brokers)} broker accounts`,
    ...(p.orders_month != null ? [`${n(p.orders_month)} executed orders a month`] : []),
    ...(p.features ?? []),
  ]
}
