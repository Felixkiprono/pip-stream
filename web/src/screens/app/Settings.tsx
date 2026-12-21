import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronRight, CirclePlay, CreditCard, FileSearch, FlaskConical, Globe, History, KeyRound, Layers, LogOut, RadioTower, ScrollText, Mail, Send, Shield, ShieldCheck, Sparkles, Wallet } from 'lucide-react'
import { FeedbackButton, MyFeedback } from '../../components/Feedback'
import { useState, type ReactNode } from 'react'
import { Link, useNavigate } from 'react-router'
import { Page, Section } from '../../components/AppShell'
import { PlanCard, ThemeSwitch } from '../../components/Plan'
import { InstallCard } from '../../components/Install'
import { Button, Card, ErrorNote, Field, Toggle } from '../../components/ui'
import { api, ApiError, post, put, settle } from '../../lib/api'
import { isAdmin, signOut, useSession } from '../../lib/session'
import type { TgStatus } from '../../lib/types'
import { COUNTRIES, countryByCode } from '../../lib/countries'

type S = {
  name: string; email: string; country: string | null; hide_noise?: boolean; alerts: { telegram: boolean; email: boolean }; bot_username: string | null; bot_ready: boolean
  bot: { name: string | null; username: string | null; trade_alerts: boolean; daily_summary: boolean; blocked: boolean } | null
}

function Row({ icon, title, sub, right, to, site }: { icon: ReactNode; title: string; sub?: ReactNode; right?: ReactNode; to?: string; site?: boolean }) {
  const body = (
    <>
      <span className="grid size-10 shrink-0 place-items-center rounded-2xl bg-surface-2 text-ink-2">{icon}</span>
      <span className="min-w-0 flex-1">
        <span className="block font-semibold">{title}</span>
        {sub && <span className="block line-clamp-3 text-sm text-ink-3">{sub}</span>}
      </span>
      {right ?? (to && <ChevronRight className="size-5 text-ink-3" />)}
    </>
  )
  return <li>{to ? <Link to={to} state={site ? { site: true } : undefined} className="flex items-center gap-3 py-3">{body}</Link> : <div className="flex items-center gap-3 py-3">{body}</div>}</li>
}

/** Change the sign-in email: password, then a link to the new address. Nothing changes until it's opened. */
function EmailCard() {
  const { user } = useSession()
  const [open, setOpen] = useState(false)
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [busy, setBusy] = useState(false)
  const [sent, setSent] = useState('')
  const [err, setErr] = useState<ApiError | null>(null)

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      const r = await post<{ email: string }>('security/email/change', { email, password })
      setSent(r.email)
      setOpen(false)
      setPassword('')
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }

  if (!open)
    return (
      <Card className="py-0">
        <ul>
          <Row
            icon={<Mail className="size-5" />}
            title="Email"
            sub={sent ? `Open the link we sent to ${sent} to finish.` : `${user?.email ?? ''}${user?.email_verified === false ? ' · not confirmed yet' : ''}`}
            right={<button className="text-sm font-semibold text-brand" onClick={() => { setOpen(true); setSent('') }}>Change</button>}
          />
        </ul>
      </Card>
    )
  return (
    <Card>
      <form onSubmit={submit} className="space-y-3">
        <Field label="New email" type="email" inputMode="email" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} error={err?.field('email')} required />
        <Field label="Current password" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} error={err?.field('password')} hint="We'll email a link to the new address. Your email changes when you open it." required />
        {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
        <div className="flex flex-wrap items-center gap-2">
          <Button type="submit" busy={busy}>Send link</Button>
          <Button type="button" variant="ghost" onClick={() => { setOpen(false); setErr(null) }}>Cancel</Button>
        </div>
      </form>
    </Card>
  )
}

/** Change password while signed in. A "your password was changed" email follows. */
function PasswordCard() {
  const [open, setOpen] = useState(false)
  const [current, setCurrent] = useState('')
  const [next, setNext] = useState('')
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState(false)
  const [err, setErr] = useState<ApiError | null>(null)

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      await put('settings/password', { current_password: current, password: next })
      setDone(true)
      setOpen(false)
      setCurrent('')
      setNext('')
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }

  if (!open)
    return (
      <Card className="py-0">
        <ul>
          <Row
            icon={<KeyRound className="size-5" />}
            title="Password"
            sub={done ? 'Changed. We emailed you a confirmation.' : 'Change the password you sign in with'}
            right={<button className="text-sm font-semibold text-brand" onClick={() => { setOpen(true); setDone(false) }}>Change</button>}
          />
        </ul>
      </Card>
    )
  return (
    <Card>
      <form onSubmit={submit} className="space-y-3">
        <Field label="Current password" type="password" autoComplete="current-password" value={current} onChange={(e) => setCurrent(e.target.value)} error={err?.field('current_password')} required />
        <Field label="New password" type="password" autoComplete="new-password" value={next} onChange={(e) => setNext(e.target.value)} error={err?.field('password')} hint="At least 8 characters." required />
        {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
        <div className="flex flex-wrap items-center gap-2">
          <Button type="submit" busy={busy}>Save new password</Button>
          <Button type="button" variant="ghost" onClick={() => { setOpen(false); setErr(null) }}>Cancel</Button>
          <Link to="/forgot-password" className="ml-auto text-sm font-semibold text-brand">Forgot it?</Link>
        </div>
      </form>
    </Card>
  )
}

export default function Settings() {
  const nav = useNavigate()
  const qc = useQueryClient()
  const { user, refresh } = useSession()
  const s = useQuery({ queryKey: ['settings'], queryFn: () => api<S>('settings') })
  const [botTest, setBotTest] = useState<string | null>(null)
  const tg = useQuery({ queryKey: ['telegram'], queryFn: () => api<{ account: { linked: boolean; phone_hint: string | null } | null }>('telegram') })
  const set = async (body: object) => {
    qc.setQueryData(['settings'], await put<S>('settings', body))
  }
  const linked = tg.data?.account?.linked
  const [tgTest, setTgTest] = useState<{ busy?: boolean; ok?: boolean; text?: string } | null>(null)
  async function testTelegram() {
    setTgTest({ busy: true })
    try {
      const r = await settle(await post<TgStatus & { info?: { name?: string; username?: string | null; live?: boolean } }>('telegram/test'))
      if (r.status === 'test_ok') {
        const who = r.info?.username ? `@${r.info.username}` : r.info?.name || 'your account'
        setTgTest({ ok: true, text: `Working: signed in as ${who}${r.info?.live ? ', reading your channels now' : ''}. We left a note in your Saved Messages.` })
      } else {
        setTgTest({ ok: false, text: r.error ? `Not working: ${r.error}. Connect Telegram again.` : 'Not working. Connect Telegram again.' })
      }
    } catch (e) {
      setTgTest({ ok: false, text: (e as Error).message })
    }
  }

  return (
    <Page title="Settings">
      <Card className="flex items-center gap-3">
        <span className="grid size-12 place-items-center rounded-full bg-brand text-lg font-bold text-white">{(user?.name ?? user?.email ?? '?')[0].toUpperCase()}</span>
        <span className="min-w-0">
          <span className="block font-semibold">{user?.name}</span>
          <span className="block truncate text-sm text-ink-3">{user?.email}</span>
        </span>
      </Card>

      <Section title="Region">
        <Card className="py-0">
          <ul>
            <Row
              icon={<Globe className="size-5" />}
              title="Country"
              sub={s.data?.country
                ? 'Used for your phone prefix, payment options and local price estimates'
                : user?.country ? `Not set: we use where you connect from (${countryByCode(user.country)?.name ?? user.country})` : 'Not set: prices in US dollars, card payments'}
              right={
                <select
                  aria-label="Country"
                  className="h-9 max-w-[11rem] rounded-xl border border-line bg-surface px-2 text-sm text-ink"
                  value={s.data?.country ?? ''}
                  disabled={!s.data}
                  onChange={async (e) => { await set({ country: e.target.value || null }); refresh(); qc.invalidateQueries({ queryKey: ['billing'] }) }}
                >
                  <option value="">Automatic</option>
                  {COUNTRIES.map((c) => <option key={c.code} value={c.code}>{c.flag} {c.name}</option>)}
                </select>
              }
            />
          </ul>
        </Card>
      </Section>

      <Section title="Logs">
        <Card className="py-0">
          <ul className="divide-y divide-line">
            <Row icon={<RadioTower className="size-5" />} title="Signal log" sub="Every signal and its outcome, by day" to="/app/signal-log" />
            <Row icon={<ScrollText className="size-5" />} title="Trade log" sub="Every trade with entry, exit and P&L, day totals" to="/app/trade-log" />
            <Row icon={<Layers className="size-5" />} title="Position log" sub="Positions grouped by the signal that opened them" to="/app/position-log" />
            <Row icon={<FileSearch className="size-5" />} title="Parsing log" sub="Posts that weren't copied, why, and try them yourself" to="/app/parsing-log" />
            <li className="flex items-center gap-3 py-3 pl-[52px]"><span className="min-w-0 flex-1"><span className="block font-semibold">Hide chat & promo posts</span><span className="block text-sm text-ink-3">Greetings, adverts and result posts stay out of your logs. Missed signals are always shown.</span></span><Toggle label="Hide chat and promo posts" on={!!s.data?.hide_noise} onChange={(on) => { set({ hide_noise: on }).then(() => qc.invalidateQueries({ queryKey: ['history'] })) }} /></li>
          </ul>
        </Card>
      </Section>

      <Section title="Sign-in and security">
        <div className="space-y-2">
          <EmailCard />
          <PasswordCard />
          <Card className="py-0">
            <ul className="divide-y divide-line">
              <Row icon={<ShieldCheck className="size-5" />} title="Security" sub={user?.two_factor ? 'Two-step sign-in is on · devices · sign-in history' : 'Turn on two-step sign-in · devices · sign-in history'} to="/app/security" />
              <Row icon={<History className="size-5" />} title="Activity log" sub="Every signal and what PipStream did with it · export" to="/app/activity" />
            </ul>
          </Card>
        </div>
      </Section>

      <Section title="Your feedback" action={<FeedbackButton className="!px-0 !py-0 text-sm text-brand" label="Send feedback" />}>
        <MyFeedback />
      </Section>

      <Section title="Your plan">
        <PlanCard plan={user?.plan} />
      </Section>

      <Section title="MetaTrader EA">
        <Card>
          <p className="text-[15px] text-ink-2">
            Copy trades into your own MetaTrader 4 or 5 with the free PipStream EA. Add your account under Brokers to get your personal key and the install steps.
          </p>
          <div className="mt-3 flex flex-wrap gap-2">
            <Link to="/app/brokers" className="inline-flex min-h-11 items-center rounded-2xl bg-brand px-4 text-sm font-semibold text-brand-ink">
              Set up MetaTrader
            </Link>
            <a href="/ea/PipStream.mq5" download className="inline-flex min-h-11 items-center rounded-2xl bg-brand-soft px-4 text-sm font-semibold text-brand">
              EA for MT5
            </a>
            <a href="/ea/PipStream.mq4" download className="inline-flex min-h-11 items-center rounded-2xl bg-brand-soft px-4 text-sm font-semibold text-brand">
              EA for MT4
            </a>
          </div>
        </Card>
      </Section>

      <Section title="Appearance">
        <ThemeSwitch />
      </Section>

      <Section title="Connections">
        <Card className="py-0">
          <ul className="divide-y divide-line">
            <Row
              icon={<Send className="size-5 text-tg" />}
              title="Telegram"
              sub={
                tgTest?.text ? <span className={tgTest.ok ? 'text-up' : 'text-down'}>{tgTest.text}</span>
                  : tgTest?.busy ? 'Checking…' : linked ? `Connected · ···${tg.data?.account?.phone_hint}` : 'Not connected'
              }
              right={
                linked ? (
                  <span className="flex shrink-0 items-center gap-3">
                  <button className="text-sm font-semibold text-brand disabled:opacity-50" disabled={tgTest?.busy} onClick={testTelegram}>
                    Test
                  </button>
                  <button
                    className="text-sm font-semibold text-down"
                    onClick={async () => {
                      if (!window.confirm('Disconnect Telegram? Copying stops for all your channels.')) return
                      settle(await post<TgStatus>('telegram/disconnect')).finally(() => {
                        qc.invalidateQueries({ queryKey: ['telegram'] })
                        refresh()
                      })
                    }}
                  >
                    Disconnect
                  </button>
                  </span>
                ) : (
                  <Link to="/start/telegram" className="text-sm font-semibold text-brand">Connect</Link>
                )
              }
            />
            <Row icon={<Wallet className="size-5" />} title="Brokers" sub="Practice, MetaTrader 4/5 (EA download), Deriv" to="/app/brokers" />
            <Row icon={<CreditCard className="size-5" />} title="Plan and billing" to="/app/billing" />
            <Row icon={<FlaskConical className="size-5" />} title="Sandbox" sub="Try signals and practice with your own channel, no real money" to="/app/sandbox" />
            <Row icon={<CirclePlay className="size-5" />} title="Setup guide" sub="1-minute video, steps and test signals" to="/app/guide" />
            <Row icon={<Sparkles className="size-5" />} title="What's new" sub="The latest improvements to PipStream" to="/app/whats-new" />
            <Row icon={<Globe className="size-5" />} title="PipStream website" sub="Back to the home page" to="/" site />
            <Row icon={<Shield className="size-5" />} title="How PipStream works" sub="What is automated, what stays with you, what we store" to="/how-it-works" site />
          </ul>
        </Card>
      </Section>

      <Section title="Alerts">
        <Card className="py-0">
          <ul className="divide-y divide-line">
            <Row
              icon={<Send className="size-5" />}
              title="Telegram alerts"
              sub={s.data?.alerts.telegram
                ? (s.data.bot?.blocked ? 'You blocked the PipStream bot. Open it and tap Restart.' : `Connected to @${s.data.bot_username}. Check trades, pause copying and get help right in Telegram.`)
                : 'One tap: trade alerts, a daily summary, and buttons to check trades or pause copying in Telegram'}
              right={
                <Toggle
                  label="Telegram alerts"
                  on={!!s.data?.alerts.telegram}
                  disabled={!s.data?.bot_ready && !s.data?.alerts.telegram}
                  onChange={async (on) => {
                    if (!on) return set({ telegram_alerts: false })
                    const { url } = await post<{ url: string }>('settings/telegram-alerts')
                    window.location.href = url
                  }}
                />
              }
            />
            {s.data?.alerts.telegram && s.data.bot && (
              <>
                <li className="flex items-center gap-3 py-3 pl-[52px]"><span className="min-w-0 flex-1"><span className="block font-semibold">Trade alerts</span><span className="block text-sm text-ink-3">A message when a trade opens, changes or closes</span></span><Toggle label="Trade alerts" on={s.data.bot.trade_alerts} onChange={(on) => set({ bot_trade_alerts: on })} /></li>
                <li className="flex items-center gap-3 py-3 pl-[52px]"><span className="min-w-0 flex-1"><span className="block font-semibold">Daily summary</span><span className="block text-sm text-ink-3">A short recap every evening, only on days with trades</span></span><Toggle label="Daily summary" on={s.data.bot.daily_summary} onChange={(on) => set({ bot_daily_summary: on })} /></li>
                <li className="flex flex-wrap gap-4 py-3 pl-[52px]">
                  <button className="text-sm font-semibold text-brand disabled:opacity-50" disabled={botTest === 'busy'} onClick={async () => {
                    setBotTest('busy')
                    try {
                      await post('settings/telegram-alerts/test')
                      setBotTest('Sent. Check Telegram.')
                    } catch (e) {
                      setBotTest((e as Error).message)
                    }
                  }}>Send me a test</button>
                  <a className="text-sm font-semibold text-brand" href={`https://t.me/${s.data.bot_username}`} target="_blank" rel="noreferrer">Open the bot</a>
                  {botTest && botTest !== 'busy' && <span className="text-sm text-ink-3">{botTest}</span>}
                </li>
              </>
            )}
            <Row icon={<Mail className="size-5" />} title="Email for failed trades" right={<Toggle label="Email alerts" on={!!s.data?.alerts.email} onChange={(on) => set({ email_alerts: on })} />} />
          </ul>
        </Card>
      </Section>

      <InstallCard />

      <Card className="py-0">
        <ul className="divide-y divide-line">
          {isAdmin(user) && user?.admin_path && <Row icon={<Shield className="size-5" />} title="Admin console" to={user.admin_path} />}
          <li>
            <button
              className="flex w-full items-center gap-3 py-3 font-semibold text-down"
              onClick={() => signOut(qc, nav)}
            >
              <span className="grid size-10 place-items-center rounded-2xl bg-down-soft">
                <LogOut className="size-5" />
              </span>
              Sign out
            </button>
          </li>
        </ul>
      </Card>
      <p className="pb-4 text-center text-xs text-ink-3">PipStream · pips.stream</p>
    </Page>
  )
}
