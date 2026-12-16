import clsx from 'clsx'
import { useQueryClient } from '@tanstack/react-query'
import { Bell, CirclePlay, CreditCard, FileSearch, FlaskConical, Globe, History, Home, Info, Landmark, Layers, List, LogOut, Radio, RadioTower, ScrollText, Settings, Shield, ShieldCheck, Sparkles } from 'lucide-react'
import { useState } from 'react'
import { FeedbackButton, FeedbackHost } from './Feedback'
import type { ReactNode } from 'react'
import { Link, NavLink, Outlet, useNavigate } from 'react-router'
import { post } from '../lib/api'
import { useLiveUpdates } from '../lib/live'
import { isAdmin, signOut, useSession } from '../lib/session'
import { BetaPill, CrownMark, PlanBadge, ThemeSwitch } from './Plan'
import { Logo } from './ui'

const TABS = [
  { to: '/app', label: 'Home', icon: Home, end: true },
  { to: '/app/trades', label: 'Trades', icon: List },
  { to: '/app/channels', label: 'Channels', icon: Radio },
  { to: '/app/alerts', label: 'Alerts', icon: Bell },
  { to: '/app/settings', label: 'Settings', icon: Settings },
]
// The logs; on phones they are reached from Settings.
export const LOGS = [
  { to: '/app/signal-log', label: 'Signal log', icon: RadioTower },
  { to: '/app/trade-log', label: 'Trade log', icon: ScrollText },
  { to: '/app/position-log', label: 'Position log', icon: Layers },
  { to: '/app/parsing-log', label: 'Parsing log', icon: FileSearch },
]
// Reached from Settings on phones; listed in the sidebar on bigger screens.
const MORE = [
  { to: '/app/sandbox', label: 'Sandbox', icon: FlaskConical },
  { to: '/app/activity', label: 'Activity log', icon: History },
  { to: '/app/brokers', label: 'Brokers', icon: Landmark },
  { to: '/app/security', label: 'Security', icon: ShieldCheck },
  { to: '/app/billing', label: 'Plan & billing', icon: CreditCard },
  { to: '/app/guide', label: 'Setup guide', icon: CirclePlay },
  { to: '/app/whats-new', label: "What's new", icon: Sparkles },
]

/** Sign out and land on the home page. Used by the app and the admin console. */
export function SignOutButton({ className }: { className?: string }) {
  const qc = useQueryClient()
  const nav = useNavigate()
  return (
    <button
      className={clsx('flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-semibold text-down hover:bg-down-soft', className)}
      onClick={() => signOut(qc, nav)}
    >
      <LogOut className="size-5" /> Sign out
    </button>
  )
}

function Count({ n, className }: { n?: number; className?: string }) {
  if (!n) return null
  return <span className={clsx('min-w-4 rounded-full bg-down px-1 text-center text-[10px] leading-4 font-semibold text-white', className)}>{n > 9 ? '9+' : n}</span>
}

/**
 * Mobile first: phones get a bottom tab bar and one column. From tablet width up the tabs move
 * into a sidebar and the content gets room to breathe (screens add columns at lg).
 */
export function AppShell({ badge }: { badge?: number }) {
  const { user } = useSession()
  useLiveUpdates()
  const side = (to: string, label: string, Icon: typeof Home, end?: boolean, n?: number) => (
    <NavLink
      key={to}
      to={to}
      end={end}
      className={({ isActive }) => clsx('flex items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-semibold', isActive ? 'bg-brand-soft text-brand' : 'text-ink-2 hover:bg-surface-2')}
    >
      <Icon className="size-5" />
      <span className="flex-1">{label}</span>
      <Count n={n} />
    </NavLink>
  )
  return (
    <div className="min-h-dvh md:pl-[232px] lg:pl-[256px]">
      {/* fixed, so the menu and profile never scroll away with the page */}
      <aside className="fixed inset-y-0 left-0 z-30 hidden w-[232px] flex-col border-r border-line bg-surface md:flex lg:w-[256px]">
        <div className="flex h-16 items-center gap-2 px-5">
          <Link to="/" state={{ site: true }} aria-label="PipStream website"><Logo size={26} /></Link>
          {user?.beta && <BetaPill />}
        </div>
        <nav className="flex flex-1 flex-col gap-1 overflow-y-auto px-3 pb-4">
          {TABS.map((t) => side(t.to, t.label, t.icon, t.end, t.label === 'Alerts' ? badge : undefined))}
          <span className="mt-4 mb-1 px-3 text-xs font-semibold tracking-wide text-ink-3 uppercase">Logs</span>
          {LOGS.map((t) => side(t.to, t.label, t.icon))}
          <span className="mt-4 mb-1 px-3 text-xs font-semibold tracking-wide text-ink-3 uppercase">Account</span>
          {MORE.map((t) => side(t.to, t.label, t.icon))}
          <FeedbackButton />
          <Link to="/" state={{ site: true }} className="flex items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-semibold text-ink-2 hover:bg-surface-2">
            <Globe className="size-5" /> PipStream website
          </Link>
          <Link to="/how-it-works" className="flex items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-semibold text-ink-2 hover:bg-surface-2">
            <Info className="size-5" /> How PipStream works
          </Link>
          <div className="mt-auto space-y-3 pt-4">
            {isAdmin(user) && user?.admin_path && side(user.admin_path, 'Admin console', Shield)}
            <div className="flex items-center gap-2 rounded-xl bg-surface-2 px-3 py-2.5">
              <span className="min-w-0 flex-1">
                <span className="flex items-center gap-1 truncate text-sm font-semibold">{user?.name || user?.email} <CrownMark plan={user?.plan} /></span>
                <PlanBadge plan={user?.plan} />
              </span>
            </div>
            <SignOutButton />
            <ThemeSwitch compact />
          </div>
        </nav>
      </aside>

      <div className="mx-auto w-full max-w-md min-w-0 pb-24 md:max-w-3xl md:px-4 md:pt-4 md:pb-10 lg:max-w-5xl lg:px-8">
        <LegalUpdate />
        <Outlet />
      </div>
      <FeedbackHost />

      <nav className="fixed inset-x-0 bottom-0 z-40 border-t border-line bg-surface/90 backdrop-blur-lg safe-bottom md:hidden">
        <ul className="mx-auto flex max-w-md">
          {TABS.map((t) => (
            <li key={t.to} className="flex-1">
              <NavLink
                to={t.to}
                end={t.end}
                className={({ isActive }) => clsx('relative flex flex-col items-center gap-0.5 pt-2.5 pb-1 text-[11px] font-semibold', isActive ? 'text-brand' : 'text-ink-3')}
              >
                <t.icon className="size-6" />
                {t.label}
                {t.label === 'Alerts' && <Count n={badge} className="absolute top-1.5 left-1/2 ml-2" />}
              </NavLink>
            </li>
          ))}
        </ul>
      </nav>
    </div>
  )
}

const DOC_NAMES: Record<string, [string, string]> = { terms: ['Terms of Service', '/terms'], privacy: ['Privacy Policy', '/privacy'], risk: ['Risk Disclosure', '/risk-disclosure'] }

/**
 * Updated legal documents: asks for an explicit tick, never pre-ticked. It does not block the
 * app, so pausing copying or closing trades is never held behind a consent screen.
 */
function LegalUpdate() {
  const { user, refresh } = useSession()
  const [ok, setOk] = useState(false)
  const [busy, setBusy] = useState(false)
  const docs = user?.legal_outstanding ?? []
  if (!docs.length) return null
  return (
    <div className="mx-4 mt-3 rounded-2xl border border-brand/30 bg-brand-soft p-4 text-sm text-ink-2 md:mx-0" role="region" aria-label="Updated documents">
      <p className="font-semibold text-ink">We updated our {docs.map((d) => DOC_NAMES[d]?.[0] ?? d).join(', ')}</p>
      <p className="mt-1">Please read what changed: {docs.map((d, i) => <span key={d}>{i ? ', ' : ''}<Link className="font-semibold text-brand underline" to={DOC_NAMES[d]?.[1] ?? '/terms'} target="_blank" rel="noopener">{DOC_NAMES[d]?.[0] ?? d}</Link></span>)}. Copying keeps working while you read.</p>
      <label className="mt-2 flex items-start gap-2">
        <input type="checkbox" className="mt-0.5 size-5 accent-[var(--brand)]" checked={ok} onChange={(e) => setOk(e.target.checked)} />
        <span>I have read and accept the updated documents.</span>
      </label>
      <button disabled={!ok || busy} className="mt-2 inline-flex h-10 items-center rounded-2xl bg-brand px-4 font-semibold text-brand-ink disabled:opacity-50"
        onClick={async () => { setBusy(true); try { await post('legal/accept', { documents: docs, accept: true }); await refresh() } finally { setBusy(false) } }}>
        Accept
      </button>
    </div>
  )
}

export function Page({ title, right, children }: { title: ReactNode; right?: ReactNode; children: ReactNode }) {
  return (
    <div className="anim-rise px-4 md:px-0">
      {/* stays at the top while the page scrolls */}
      <header className="page-bar flex items-center justify-between gap-3">
        <h1 className="text-[26px] font-bold tracking-tight md:text-3xl">{title}</h1>
        {right}
      </header>
      <div className="space-y-4">{children}</div>
    </div>
  )
}

export function Section({ title, action, children }: { title: string; action?: ReactNode; children: ReactNode }) {
  return (
    <section>
      <div className="mb-2 flex items-center justify-between px-1">
        <h2 className="text-sm font-semibold tracking-wide text-ink-3 uppercase">{title}</h2>
        {action}
      </div>
      {children}
    </section>
  )
}
