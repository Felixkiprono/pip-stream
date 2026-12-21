import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { Badge, Button, Card, ErrorNote, Spinner, Toggle } from '../../components/ui'
import { api, post, put } from '../../lib/api'
import { H } from './Admin'

type Plan = {
  id: string; name: string; description: string | null; price: number; currency: string; interval: 'month' | 'year'
  max_accounts: number; max_channels: number | null; max_demo_accounts: number; max_live_accounts: number; max_orders_month: number | null; features: string[]; allow_live: boolean; hosted_mt: boolean; public: boolean; sort_order: number
  provider_prices: Record<string, string>; fixed_free: boolean; subscribers: Record<string, number>
}
type Resp = { billing_enabled: boolean; provider: string; provider_ready: boolean; plans: Plan[] }

/** Plans & pricing (superadmin). Prices in USD; nobody is charged while billing is off. */
export default function AdminPlans() {
  const q = useQuery({ queryKey: ['admin', 'plans'], queryFn: () => api<Resp>('admin/plans') })
  const [adding, setAdding] = useState(false)
  if (!q.data) return <Spinner />
  const d = q.data
  return (
    <>
      <H right={<Button variant="soft" onClick={() => setAdding(true)}>New plan</Button>}>Plans & pricing</H>
      <Card className={`mb-4 ${d.billing_enabled ? 'border-up' : 'border-warn'}`}>
        <p className="font-semibold">{d.billing_enabled ? `Billing is on (${d.provider}${d.provider_ready ? '' : ', keys missing'})` : 'Billing is off: trial mode'}</p>
        <p className="mt-1 text-sm text-ink-2">
          {d.billing_enabled
            ? 'Paid plans can be bought. Access changes only when the payment provider confirms a payment (webhook), never when someone returns from checkout.'
            : 'Prices you set here show on the website and in the app, but nobody is asked for payment details or charged. Paid plans show “Get early access”. Billing is switched on with BILLING_ENABLED=true in the server settings once a payment provider is set up.'}
          {' '}Channel and account limits apply straight away. The monthly order limit counts executed opens per calendar month (UTC); at the limit new opens are skipped, while closes and SL/TP changes still go through.
        </p>
      </Card>
      <div className="space-y-3">
        {adding && <PlanForm onDone={() => setAdding(false)} />}
        {d.plans.map((p) => <PlanForm key={p.id} plan={p} />)}
      </div>
    </>
  )
}

function PlanForm({ plan, onDone }: { plan?: Plan; onDone?: () => void }) {
  const qc = useQueryClient()
  const [f, setF] = useState({
    id: '', name: plan?.name ?? '', description: plan?.description ?? '', price: String(plan?.price ?? 0), interval: plan?.interval ?? 'month',
    max_demo_accounts: String(plan?.max_demo_accounts ?? 1), max_live_accounts: String(plan?.max_live_accounts ?? 0),
    max_orders_month: plan?.max_orders_month == null ? '' : String(plan.max_orders_month), features: (plan?.features ?? []).join('\n'),
    max_channels: plan?.max_channels == null ? '' : String(plan.max_channels),
    allow_live: plan?.allow_live ?? false, hosted_mt: plan?.hosted_mt ?? false, public: plan?.public ?? false, sort_order: String(plan?.sort_order ?? 50),
    provider_prices: Object.entries(plan?.provider_prices ?? {}).map(([k, v]) => `${k}=${v}`).join('\n'), reason: '',
  })
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const [ok, setOk] = useState('')
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value })
  async function save() {
    setBusy(true); setErr(''); setOk('')
    const body = {
      ...(plan ? {} : { id: f.id }), name: f.name, description: f.description || null, price: Number(f.price), interval: f.interval,
      max_demo_accounts: Number(f.max_demo_accounts), max_live_accounts: Number(f.max_live_accounts),
      max_orders_month: f.max_orders_month === '' ? null : Number(f.max_orders_month), features: f.features.split('\n').map((x) => x.trim()).filter(Boolean),
      max_channels: f.max_channels === '' ? null : Number(f.max_channels),
      allow_live: f.allow_live, hosted_mt: f.hosted_mt, public: f.public, sort_order: Number(f.sort_order) || 0, reason: f.reason || null,
      provider_prices: Object.fromEntries(f.provider_prices.split('\n').map((l) => l.split('=').map((x) => x.trim())).filter(([k, v]) => k && v)),
    }
    try {
      await (plan ? put(`admin/plans/${plan.id}`, body) : post('admin/plans', body))
      await qc.invalidateQueries({ queryKey: ['admin', 'plans'] })
      qc.invalidateQueries({ queryKey: ['pricing'] })
      setOk('Saved. The change is in the audit log.')
      onDone?.()
    } catch (e) { setErr((e as Error).message) } finally { setBusy(false) }
  }
  const input = 'mt-1 w-full rounded-xl border border-line bg-surface-2 px-3 py-2 text-[15px]'
  const subs = Object.entries(plan?.subscribers ?? {}).map(([s, n]) => `${n} ${s}`).join(' · ')
  return (
    <Card>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <span className="text-lg font-bold">{plan ? plan.name : 'New plan'}</span>
        {plan && <Badge>{plan.id}</Badge>}
        {plan && !plan.public && <Badge tone="neutral">hidden</Badge>}
        {subs && <span className="text-sm text-ink-3">{subs}</span>}
      </div>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        {!plan && <label className="text-sm font-semibold text-ink-2">Id (lowercase, permanent)<input className={input} value={f.id} onChange={set('id')} placeholder="team" /></label>}
        <label className="text-sm font-semibold text-ink-2">Name<input className={input} value={f.name} onChange={set('name')} /></label>
        <label className="text-sm font-semibold text-ink-2">Price (US$){plan?.fixed_free && <span className="font-normal text-ink-3"> · always free</span>}
          <input className={input} inputMode="decimal" value={f.price} onChange={set('price')} disabled={plan?.fixed_free} /></label>
        <label className="text-sm font-semibold text-ink-2">Billed every
          <select className={input} value={f.interval} onChange={set('interval')}><option value="month">month</option><option value="year">year</option></select></label>
        <label className="text-sm font-semibold text-ink-2">Telegram channels (empty: no limit)<input className={input} inputMode="numeric" value={f.max_channels} onChange={set('max_channels')} /></label>
        <label className="text-sm font-semibold text-ink-2">Demo broker accounts<input className={input} inputMode="numeric" value={f.max_demo_accounts} onChange={set('max_demo_accounts')} /></label>
        <label className="text-sm font-semibold text-ink-2">Live broker accounts<input className={input} inputMode="numeric" value={f.max_live_accounts} onChange={set('max_live_accounts')} /></label>
        <label className="text-sm font-semibold text-ink-2">Executed orders a month (empty: none)<input className={input} inputMode="numeric" value={f.max_orders_month} onChange={set('max_orders_month')} /></label>
        <label className="text-sm font-semibold text-ink-2">Order on pricing page<input className={input} inputMode="numeric" value={f.sort_order} onChange={set('sort_order')} /></label>
        <label className="text-sm font-semibold text-ink-2 sm:col-span-2">Description (optional)<input className={input} value={f.description} onChange={set('description')} maxLength={300} /></label>
        <label className="text-sm font-semibold text-ink-2 sm:col-span-2">Features on the pricing page (one per line; only list what PipStream does)
          <textarea className={input} rows={4} value={f.features} onChange={set('features')} /></label>
        <label className="text-sm font-semibold text-ink-2 sm:col-span-2">Provider price ids (one per line, e.g. paddle=pri_123)
          <textarea className={input} rows={2} value={f.provider_prices} onChange={set('provider_prices')} /></label>
        <label className="text-sm font-semibold text-ink-2 sm:col-span-2">Reason for the change (optional, for the audit log)<input className={input} value={f.reason} onChange={set('reason')} maxLength={300} /></label>
      </div>
      <div className="mt-3 flex flex-wrap gap-x-6 gap-y-2">
        {([['allow_live', 'Live (real-money) copying'], ['hosted_mt', 'Hosted MetaTrader'], ['public', 'Shown on pricing page']] as const).map(([k, l]) => (
          <span key={k} className="flex items-center gap-2 text-sm font-semibold text-ink-2">
            <Toggle on={f[k]} onChange={(v) => setF({ ...f, [k]: v })} label={l} disabled={k === 'public' && plan?.id === 'lifetime'} /> {l}
          </span>
        ))}
      </div>
      <div className="mt-3 flex items-center gap-3">
        <Button busy={busy} onClick={save}>{plan ? 'Save plan' : 'Create plan'}</Button>
        {onDone && <Button variant="soft" onClick={onDone}>Cancel</Button>}
        {ok && <span className="text-sm text-up">{ok}</span>}
      </div>
      <div className="mt-2"><ErrorNote>{err}</ErrorNote></div>
    </Card>
  )
}
