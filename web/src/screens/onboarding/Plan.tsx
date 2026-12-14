import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { Check, Smartphone } from 'lucide-react'
import { useState } from 'react'
import { useNavigate } from 'react-router'
import { Badge, Button, ErrorNote, Spinner, Step } from '../../components/ui'
import { api, post } from '../../lib/api'
import { useSession } from '../../lib/session'
import type { Billing } from '../../lib/types'
import { PriceNote, PriceTag, usd } from '../../components/Pricing'

/** "card", or "card or M-Pesa" where a local method is offered in the customer's country. */
const payBy = (m?: string[]) => { const l = (m ?? ['card']).filter((x) => x !== 'card'); return l.length ? `card or ${l.join(' or ')}` : 'card' }

export function PlanCards({ billing, pick, setPick }: { billing: Billing; pick: string; setPick: (p: string) => void }) {
  const perks: Record<string, string[]> = {
    trial: ['Copy every channel to practice money', 'Trade alerts in Telegram', '14 days free, no card'],
    pro: ['Copy to your real MT5 or Deriv account', 'Up to 3 broker accounts', 'Per-channel risk and daily loss limits'],
  }
  return (
    <div className="space-y-2.5">
      {billing.plans.map((p) => (
        <button
          key={p.id}
          onClick={() => setPick(p.id)}
          aria-pressed={pick === p.id}
          className={clsx('w-full rounded-3xl border-2 bg-surface p-4 text-left transition', pick === p.id ? 'border-brand' : 'border-line')}
        >
          <span className="flex items-center justify-between">
            <span className="flex items-center gap-2 text-lg font-bold">
              {p.name}
              {billing.current?.plan === p.id && <Badge tone="up">Current</Badge>}
            </span>
            <span className="text-right text-xl">{p.price ? <PriceTag plan={p} /> : <span className="font-bold">Free</span>}</span>
          </span>
          <ul className="mt-3 space-y-1.5">
            {(perks[p.id] ?? []).map((t) => (
              <li key={t} className="flex gap-2 text-[15px] text-ink-2">
                <Check className="mt-0.5 size-4 shrink-0 text-up" /> {t}
              </li>
            ))}
          </ul>
        </button>
      ))}
      <PriceNote pricing={billing} />
    </div>
  )
}

export async function checkout(plan: string) {
  const { url } = await post<{ url: string }>('billing/checkout', { plan })
  window.location.href = url
}

export default function Plan() {
  const nav = useNavigate()
  const q = useQuery({ queryKey: ['billing'], queryFn: () => api<Billing>('billing') })
  const [pick, setPick] = useState('trial')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const { user } = useSession()
  const free = user?.plan?.lifetime // founding / lifetime members: Pro is already theirs, nothing to buy or request
  const paid = free ? 0 : q.data?.plans.find((p) => p.id === pick)?.price
  const early = !!paid && q.data?.early_access
  return (
    <Step
      step={7}
      title="Your plan"
      subtitle="Everything is free while you practise. Go Pro when you want real trades."
      action={
        <div className="space-y-2">
          <Button
            block
            busy={busy}
            onClick={async () => {
              if (!paid) return nav('/start/done')
              setBusy(true)
              setErr('')
              try {
                if (early) {
                  // Pro opens to new members in stages: join the list, and practise on the free trial meanwhile
                  await post('early-access', { plan: pick, currency: q.data?.display_currency })
                  return nav('/start/done')
                }
                await checkout(pick)
              } catch (e) {
                setErr((e as Error).message)
                setBusy(false)
              }
            }}
          >
            {early ? (
              'Get early access and start practising free'
            ) : paid ? (
              <>
                <Smartphone className="size-4" /> Pay {usd(paid)} by {payBy(q.data?.payment_methods)}
              </>
            ) : free ? (
              'Continue: Pro is already yours'
            ) : (
              'Start my free trial'
            )}
          </Button>
          {!!paid && (
            <Button block variant="ghost" onClick={() => nav('/start/done')}>
              Maybe later
            </Button>
          )}
          {early && <p className="text-center text-xs text-ink-3">Pro is opening to new members in stages. We'll email you when your place opens. No card needed, nothing is charged now.</p>}
        </div>
      }
    >
      {q.data ? <PlanCards billing={q.data} pick={pick} setPick={setPick} /> : <Spinner />}
      <ErrorNote>{err}</ErrorNote>
    </Step>
  )
}
