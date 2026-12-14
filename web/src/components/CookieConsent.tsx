import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { onConsentChange, readConsent, saveConsent } from '../lib/consent'
import { Toggle } from './ui'

/**
 * Cookie banner and preferences. Accept and Reject are the same size and weight. Nothing optional
 * loads before a choice (see lib/consent.ts). Reopened any time from "Cookie preferences" in the footer.
 */
export function CookieConsent() {
  const [decided, setDecided] = useState(() => !!readConsent())
  const [manage, setManage] = useState(false)
  useEffect(() => onConsentChange(() => setDecided(!!readConsent())), [])
  useEffect(() => {
    const open = () => setManage(true)
    window.addEventListener('ps:cookie-preferences', open)
    return () => window.removeEventListener('ps:cookie-preferences', open)
  }, [])

  if (manage) return <Preferences onClose={() => setManage(false)} />
  if (decided) return null
  return (
    <div role="region" aria-label="Cookie choices" className="fixed inset-x-3 bottom-3 z-[60] mx-auto max-w-2xl rounded-3xl border border-line bg-surface p-4 shadow-card md:inset-x-6 md:p-5 safe-bottom">
      <p className="text-[15px] font-semibold text-ink">Cookies on PipStream</p>
      <p className="mt-1 text-sm text-ink-2">
        We use cookies and storage that PipStream needs to work (signing in, security, your settings). We don't use advertising or third-party analytics today.
        If we add optional analytics or marketing tools, they stay off unless you allow them. <Link className="font-semibold text-brand" to="/cookies">Cookie Policy</Link>
      </p>
      <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
        <button className="min-h-11 rounded-2xl border border-line bg-surface-2 px-4 text-sm font-semibold text-ink" onClick={() => saveConsent({ analytics: false, marketing: false }, 'reject_optional')}>Reject optional</button>
        <button className="min-h-11 rounded-2xl border border-line bg-surface-2 px-4 text-sm font-semibold text-ink" onClick={() => saveConsent({ analytics: true, marketing: true }, 'accept_all')}>Accept all</button>
        <button className="min-h-11 rounded-2xl px-4 text-sm font-semibold text-brand underline-offset-2 hover:underline" onClick={() => setManage(true)}>Manage preferences</button>
      </div>
    </div>
  )
}

function Preferences({ onClose }: { onClose: () => void }) {
  const c = readConsent()
  const [analytics, setAnalytics] = useState(c?.analytics ?? false)
  const [marketing, setMarketing] = useState(c?.marketing ?? false)
  const save = (a: boolean, m: boolean, action: 'accept_all' | 'reject_optional' | 'custom' | 'withdraw') => { saveConsent({ analytics: a, marketing: m }, action); onClose() }
  const Row = ({ title, body, on, set, locked }: { title: string; body: string; on: boolean; set?: (v: boolean) => void; locked?: boolean }) => (
    <div className="flex items-start gap-3 border-t border-line py-3 first:border-t-0">
      <div className="min-w-0 flex-1">
        <p className="text-sm font-semibold text-ink">{title}</p>
        <p className="mt-0.5 text-sm text-ink-3">{body}</p>
      </div>
      {locked ? <span className="pt-0.5 text-xs font-semibold text-ink-3">Always on</span> : <Toggle on={on} onChange={set!} label={title} />}
    </div>
  )
  return (
    <div className="fixed inset-0 z-[70] flex items-end justify-center bg-black/40 p-3 md:items-center" role="dialog" aria-modal="true" aria-label="Cookie preferences">
      <div className="w-full max-w-lg rounded-3xl border border-line bg-surface p-5 shadow-card safe-bottom">
        <p className="text-lg font-bold text-ink">Cookie preferences</p>
        <p className="mt-1 text-sm text-ink-2">Change these any time from “Cookie preferences” at the bottom of the website. <Link className="font-semibold text-brand" to="/cookies" onClick={onClose}>Cookie Policy</Link></p>
        <div className="mt-3">
          <Row title="Strictly necessary" body="Signing in, security (CSRF), remembering this choice, and settings you pick such as light or dark mode. PipStream can't work without these." on locked />
          <Row title="Analytics" body="Optional product analytics tools. None are in use today; if one is added it stays off unless this is on." on={analytics} set={setAnalytics} />
          <Row title="Marketing" body="Optional advertising or retargeting tools. None are in use today; if one is added it stays off unless this is on." on={marketing} set={setMarketing} />
        </div>
        <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
          <button className="min-h-11 rounded-2xl border border-line bg-surface-2 px-4 text-sm font-semibold text-ink" onClick={() => save(false, false, c && (c.analytics || c.marketing) ? 'withdraw' : 'reject_optional')}>Reject optional</button>
          <button className="min-h-11 rounded-2xl border border-line bg-surface-2 px-4 text-sm font-semibold text-ink" onClick={() => save(true, true, 'accept_all')}>Accept all</button>
          <button className="min-h-11 rounded-2xl bg-brand px-4 text-sm font-semibold text-brand-ink" onClick={() => save(analytics, marketing, 'custom')}>Save choices</button>
        </div>
      </div>
    </div>
  )
}

/** "Cookie preferences" for footers. */
export function CookiePreferencesLink({ className }: { className?: string }) {
  return <button type="button" className={className} onClick={() => window.dispatchEvent(new Event('ps:cookie-preferences'))}>Cookie preferences</button>
}
