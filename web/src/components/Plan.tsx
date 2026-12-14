import clsx from 'clsx'
import { Award, Crown, FlaskConical, Gem, Infinity as InfinityIcon, Monitor, Moon, Server, Sun, Ticket } from 'lucide-react'
import { Link } from 'react-router'
import type { PlanInfo, UserBadge } from '../lib/types'
import { useTheme, type Theme } from '../lib/theme'
import { Card } from './ui'

/** "BETA" pill shown next to the logo while PipStream is in beta. */
export function BetaPill({ className }: { className?: string }) {
  return (
    <span className={clsx('inline-flex items-center gap-1 rounded-full bg-warn-soft px-2 py-0.5 text-[10px] font-bold tracking-wider text-warn uppercase', className)} title="PipStream is in beta">
      <FlaskConical className="size-3" /> Beta
    </span>
  )
}

/** Crown for paying and lifetime members. */
export function CrownMark({ plan, className }: { plan?: PlanInfo | null; className?: string }) {
  if (plan?.tier !== 'premium') return null
  return <Crown className={clsx('size-4 fill-current text-warn', className)} aria-label={`${plan.name} member`} />
}

/** "Founding Member", and "Founding Member #3" once every founding place is taken. */
export function FoundingBadge({ number, className }: { number?: number | null; className?: string }) {
  return (
    <span className={clsx('inline-flex items-center gap-1 rounded-full bg-coin px-2.5 py-0.5 text-xs font-bold', className)} title="One of PipStream's first members: Pro features at no cost while PipStream runs the service">
      <Award className="size-3.5" /> Founding Member{number ? ` #${number}` : ''}
    </span>
  )
}

/** One look per status, the same in the app, Plan & billing and the admin console. */
const BADGE: Record<UserBadge['key'], { cls: string; Icon: typeof Award; title: string }> = {
  founding: { cls: 'bg-coin', Icon: Award, title: "One of PipStream's first members: Pro features at no cost while PipStream runs the service" },
  lifetime: { cls: 'bg-warn-soft text-warn', Icon: InfinityIcon, title: 'Free for life' },
  max: { cls: 'bg-ink text-bg', Icon: Gem, title: 'Max plan' },
  pro: { cls: 'bg-warn-soft text-warn', Icon: Crown, title: 'Pro plan' },
  early_access: { cls: 'bg-brand-soft text-brand', Icon: Ticket, title: 'On the early access list for a paid plan' },
  hosting: { cls: 'bg-up-soft text-up', Icon: Server, title: 'On the hosted MetaTrader waiting list' },
}

export function StatusBadge({ badge, number, className }: { badge: UserBadge; number?: number | null; className?: string }) {
  if (badge.key === 'founding') return <FoundingBadge number={number} className={className} />
  const s = BADGE[badge.key] ?? BADGE.pro
  return (
    <span className={clsx('inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-bold', s.cls, className)} title={badge.detail ? `${s.title}: ${badge.detail}` : s.title}>
      <s.Icon className={clsx('size-3.5', badge.key === 'pro' && 'fill-current')} /> {badge.label}{badge.detail && badge.key === 'early_access' ? ` · ${badge.detail}` : ''}
    </span>
  )
}

/** Every badge a customer carries (founding, plan, early access, hosting waitlist). */
export function StatusBadges({ badges, number, className }: { badges?: UserBadge[] | null; number?: number | null; className?: string }) {
  if (!badges?.length) return null
  return <span className={clsx('inline-flex flex-wrap items-center gap-1', className)}>{badges.map((b) => <StatusBadge key={b.key} badge={b} number={number} />)}</span>
}

export function PlanBadge({ plan }: { plan?: PlanInfo | null }) {
  if (!plan) return null
  if (plan.badges?.length) return <StatusBadges badges={plan.badges} number={plan.founding} />
  if (plan.founding_member) return <FoundingBadge number={plan.founding} />
  const premium = plan.tier === 'premium'
  return (
    <span className={clsx('inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold', premium ? 'bg-warn-soft text-warn' : 'bg-surface-2 text-ink-2')}>
      {premium && <Crown className="size-3.5 fill-current" />}
      {plan.lifetime ? 'Lifetime' : premium ? plan.name : 'Free'}
    </span>
  )
}

function Meter({ label, used, max }: { label: string; used: number; max: number }) {
  const pct = max > 0 ? Math.min(100, Math.round((100 * used) / max)) : 0
  return (
    <div>
      <div className="mb-1 flex justify-between text-xs">
        <span className="text-ink-3">{label}</span>
        <span className="font-semibold tabular">{used} / {max}</span>
      </div>
      <div className="h-2 overflow-hidden rounded-full bg-surface-2" role="meter" aria-valuenow={used} aria-valuemax={max} aria-label={label}>
        <div className={clsx('h-full rounded-full', pct >= 100 ? 'bg-warn' : 'bg-brand')} style={{ width: `${pct}%` }} />
      </div>
    </div>
  )
}

/** The customer's plan: tier, crown, what it allows and how much they use. */
export function PlanCard({ plan }: { plan?: PlanInfo | null }) {
  if (!plan) return null
  const premium = plan.tier === 'premium'
  return (
    <Card className={clsx('space-y-3', premium && 'border-warn/40')}>
      <div className="flex items-start gap-3">
        <span className={clsx('grid size-11 shrink-0 place-items-center rounded-2xl', premium ? 'bg-warn-soft text-warn' : 'bg-surface-2 text-ink-3')}>
          <Crown className={clsx('size-6', premium && 'fill-current')} />
        </span>
        <span className="min-w-0 flex-1">
          <span className="flex flex-wrap items-center gap-2 font-bold">
            {plan.founding_member ? 'Founding Member' : plan.lifetime ? 'Lifetime member' : premium ? `${plan.name} member` : 'Free plan'}
            <PlanBadge plan={plan} />
          </span>
          <span className="block text-sm text-ink-2">
            {plan.founding_member
              ? `Your founding membership is active: Pro features at no cost for as long as PipStream runs the service. Nothing to pay, no expiry date.`
              : plan.lifetime
              ? 'Free for life, with every Pro feature.'
              : premium
                ? plan.until ? `Renews ${new Date(plan.until).toLocaleDateString()}.` : 'Active.'
                : plan.days_left != null
                  ? `${plan.days_left} day${plan.days_left === 1 ? '' : 's'} left on your free trial.`
                  : 'Practice trading with no time limit.'}
          </span>
        </span>
      </div>
      <Meter label="Broker accounts" used={plan.usage.brokers} max={plan.limits.brokers} />
      {plan.limits.live && plan.limits.live_accounts != null && <Meter label="Live (real-money) accounts" used={plan.usage.live_accounts ?? 0} max={plan.limits.live_accounts} />}
      <div className="flex items-center justify-between text-sm">
        <span className="text-ink-3">Live trading with real money</span>
        <span className={clsx('font-semibold', plan.limits.live ? 'text-up' : 'text-ink-3')}>{plan.limits.live ? 'Included' : 'Pro and Max'}</span>
      </div>
      {plan.limits.channels != null ? <Meter label="Channels & groups copied" used={plan.usage.channels} max={plan.limits.channels} /> : (
        <div className="flex items-center justify-between text-sm">
          <span className="text-ink-3">Channels & groups copied</span>
          <span className="font-semibold tabular">{plan.usage.channels} · no limit</span>
        </div>
      )}
      {plan.limits.orders_month != null && (
        <div className="flex items-center justify-between text-sm">
          <span className="text-ink-3">Orders executed this month</span>
          <span className="font-semibold tabular">{(plan.usage.orders_month ?? 0).toLocaleString()} of {plan.limits.orders_month.toLocaleString()}</span>
        </div>
      )}
      {!premium && (
        <Link to="/app/billing" className="flex min-h-11 items-center justify-center gap-2 rounded-2xl bg-warn-soft text-sm font-semibold text-warn">
          <Crown className="size-4" /> See Pro and Max
        </Link>
      )}
    </Card>
  )
}

const THEMES: { id: Theme; label: string; icon: typeof Sun }[] = [
  { id: 'light', label: 'Light', icon: Sun },
  { id: 'dark', label: 'Dark', icon: Moon },
  { id: 'system', label: 'Auto', icon: Monitor },
]

/** Light / Dark / Auto (follows the device). */
export function ThemeSwitch({ compact }: { compact?: boolean }) {
  const [theme, setTheme] = useTheme()
  return (
    <div className="grid grid-cols-3 rounded-xl bg-surface-2 p-1 text-sm font-semibold" role="radiogroup" aria-label="Theme">
      {THEMES.map((t) => (
        <button
          key={t.id}
          role="radio"
          aria-checked={theme === t.id}
          onClick={() => setTheme(t.id)}
          className={clsx('flex items-center justify-center gap-1.5 rounded-lg px-2 py-1.5', theme === t.id ? 'bg-surface text-ink shadow-sm' : 'text-ink-3')}
        >
          <t.icon className="size-4" />
          {!compact && t.label}
        </button>
      ))}
    </div>
  )
}

/** One-tap light/dark flip for headers. */
export function ThemeButton() {
  const [, setTheme, dark] = useTheme()
  return (
    <button onClick={() => setTheme(dark ? 'light' : 'dark')} className="grid size-10 place-items-center rounded-full text-ink-2 hover:bg-surface-2" aria-label={dark ? 'Switch to light theme' : 'Switch to dark theme'}>
      {dark ? <Sun className="size-5" /> : <Moon className="size-5" />}
    </button>
  )
}
