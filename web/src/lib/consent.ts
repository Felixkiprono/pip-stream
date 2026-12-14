// Cookie consent. PipStream today uses only strictly necessary cookies and storage (sign-in session,
// CSRF, the consent choice itself, preferences you set such as theme) plus first-party visit counting on
// our own server for operations, which runs for everyone. The optional categories below exist so that
// anything optional added later (a product-analytics tool, an ad pixel) is blocked until the visitor says
// yes: load it ONLY through loadOptionalScript() or whenConsented(), never with a plain <script> tag.
//
// The choice is kept in this browser (localStorage 'ps.consent') and recorded on the server
// (POST /api/v1/consent) with the categories, the policy version and the time. Separate from the Terms.
import { post } from './api'

/** Must match config('pipstream.legal_versions.cookies'). A new version asks everyone again. */
export const COOKIE_POLICY_VERSION = '2026-12-14'

export type Category = 'analytics' | 'marketing'
export type Consent = { id: string; v: string; at: string; analytics: boolean; marketing: boolean }
type Action = 'accept_all' | 'reject_optional' | 'custom' | 'withdraw'

const KEY = 'ps.consent'
const listeners = new Set<() => void>()
const waiting: { cat: Category; fn: () => void }[] = []

export function readConsent(): Consent | null {
  try {
    const c = JSON.parse(localStorage.getItem(KEY) || 'null') as Consent | null
    return c && c.v === COOKIE_POLICY_VERSION ? c : null
  } catch {
    return null
  }
}

/** False until the visitor actively said yes to this category. Continued browsing is never consent. */
export function hasConsent(cat: Category): boolean {
  return readConsent()?.[cat] === true
}

function newId() {
  try { return crypto.randomUUID() } catch { return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}` }
}

export function saveConsent(choice: { analytics: boolean; marketing: boolean }, action: Action) {
  const prev = readConsent()
  const c: Consent = { id: prev?.id ?? newId(), v: COOKIE_POLICY_VERSION, at: new Date().toISOString(), ...choice }
  try { localStorage.setItem(KEY, JSON.stringify(c)) } catch { /* private mode: asked again next visit */ }
  post('consent', { consent_id: c.id, action, categories: choice, version: c.v }).catch(() => {})
  // withdrawing can't unload a script that already ran: reload so nothing optional is left running
  const withdrew = (prev?.analytics && !choice.analytics) || (prev?.marketing && !choice.marketing)
  if (withdrew) { location.reload(); return }
  for (const w of [...waiting]) if (c[w.cat]) { waiting.splice(waiting.indexOf(w), 1); w.fn() }
  listeners.forEach((l) => l())
}

/** Run `fn` once the visitor allows `cat` (straight away if they already have). */
export function whenConsented(cat: Category, fn: () => void) {
  if (hasConsent(cat)) fn()
  else waiting.push({ cat, fn })
}

/** The only way to add an optional third-party script. */
export function loadOptionalScript(cat: Category, src: string) {
  whenConsented(cat, () => {
    if (document.querySelector(`script[src="${src}"]`)) return
    const s = document.createElement('script')
    s.src = src
    s.async = true
    s.dataset.consent = cat
    document.head.appendChild(s)
  })
}

export function onConsentChange(fn: () => void) {
  listeners.add(fn)
  return () => { listeners.delete(fn) }
}

/** Opens the preferences panel (footer link "Cookie preferences"). */
export function openCookiePreferences() {
  window.dispatchEvent(new Event('ps:cookie-preferences'))
}
