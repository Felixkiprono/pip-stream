import clsx from 'clsx'
import { Check, Copy, TriangleAlert } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Page } from '../components/AppShell'
import { copyText } from '../components/EaPair'
import { GuideVideo, SCENES } from '../components/GuideVideo'
import { ThemeButton } from '../components/Plan'
import { Logo } from '../components/ui'
import { nextStep, useSession } from '../lib/session'

/** Where each step lives in the app, and what to do there. Same order as the video. */
const STEPS: { where: string; to?: string; body: ReactNode }[] = [
  { where: 'Sign up', to: '/signup', body: 'Create your account with your email and a password. You get a free trial and a practice account, so nothing real is traded while you set up.' },
  { where: 'Setup → Telegram', to: '/start/telegram', body: <>Enter the phone number of the Telegram account that is in your signal channels, then the code Telegram sends you (or scan the QR from <b>Telegram → Settings → Devices</b>). If you use two-step verification, enter that Telegram password too.</> },
  { where: 'Channels', to: '/app/channels', body: <>Tick the channels that post signals. <b>Also make a private channel of your own in Telegram</b> (New Channel → Private) and tick it: it is your safe place to post test signals.</> },
  { where: 'Brokers → Connect MetaTrader', to: '/app/brokers', body: <>Copy the one-line setup command, or do it by hand: download the PipStream EA, tick <b>Allow algorithmic trading</b> in Tools → Options → Expert Advisors, drag PipStream onto one chart, turn on <b>Algo Trading</b> and type the pairing code. Use a <b>demo</b> account first. Your terminal must stay running (your computer, a VPS or MetaQuotes hosting).</> },
  { where: 'Channels → your channel → Copy settings', to: '/app/channels', body: <>Send trades to your MT5 demo. Trade size: <b>Fixed</b>, <b>0.03</b> lots, split into one 0.01 trade per TP plus a runner. Turn on <b>Enter on "BUY NOW"</b> with a <b>100 pip</b> safety stop loss (gold: $10 of price) and let <b>BE+</b> keep 10 pips. Save. Do the same for your test channel.</> },
  { where: 'Your private test channel', body: 'Post test 1 below. Within a second you should see three 0.01 trades in MetaTrader, all with the stop loss, and an alert in PipStream and on Telegram.' },
  { where: 'Your private test channel', body: 'Post tests 2 and 3. Each alert tells you what was changed and why. If something is skipped, the alert says why too.' },
  { where: 'Home and Alerts', to: '/app', body: 'Every trade and alert shows up here. Pause copying any time. When your tests do what you expect, switch the channel to your real account in Copy settings.' },
]

const TESTS: { name: string; post: string; expect: string }[] = [
  { name: 'Test 1 · a clean signal', post: 'XAUUSD BUY 3758\nSL 3751.5\nTP1 3761.5\nTP2 3765.5', expect: 'Three 0.01 buys open: TP1, TP2 and a runner, all with SL 3751.5. Use a price near the market now.' },
  { name: 'Test 2 · lock profit', post: 'Lock half, BE+', expect: 'The TP1 trade closes and the other two move their SL to entry + 10 pips (or to entry, if price is not there yet).' },
  { name: 'Test 3 · enter first, levels after', post: 'XAUUSD BUY NOW', expect: 'Three 0.01 buys open straight away with the 100 pip safety SL. Then post the levels below; they are set on the same trades and nothing new opens.' },
  { name: 'Test 3 · the follow-up', post: 'SL 3750.5\nTP1 3762.5\nTP2 3766.5', expect: 'Within 3 minutes of the BUY NOW. No follow-up? The trades keep the safety stop and you get a ⏳ alert.' },
]

function CopyPost({ text }: { text: string }) {
  const [ok, setOk] = useState(false)
  return (
    <div className="mt-2 flex items-start gap-2 rounded-2xl bg-tg/10 p-3">
      <code className="min-w-0 flex-1 font-mono text-[13px] whitespace-pre-wrap">{text}</code>
      <button
        type="button"
        onClick={async () => { setOk(await copyText(text)); setTimeout(() => setOk(false), 1500) }}
        className="inline-flex shrink-0 items-center gap-1 text-sm font-semibold text-brand"
      >
        {ok ? <Check className="size-4" /> : <Copy className="size-4" />} {ok ? 'Copied' : 'Copy'}
      </button>
    </div>
  )
}

/** The video, the written steps and the test posts. Used on /guide and inside the app. */
export function GuideContent({ cta, inApp }: { cta: { to: string; label: string }; inApp?: boolean }) {
  return (
    <div className="space-y-10">
      <GuideVideo cta={cta} />

      <section>
        <h2 className="text-[22px] font-bold tracking-tight md:text-[26px]">Step by step</h2>
        <p className="mt-1 text-ink-2">The same steps as the video, with where to find each one.</p>
        <ol className="mt-5 space-y-3">
          {SCENES.map((s, i) => {
            const st = STEPS[i]
            const link = st.to && (inApp ? !st.to.startsWith('/signup') : true)
            return (
              <li key={s.id} className="flex gap-4 rounded-3xl border border-line bg-surface p-4 md:p-5">
                <span className="grid size-9 shrink-0 place-items-center rounded-full bg-brand-soft font-bold text-brand">{i + 1}</span>
                <div className="min-w-0 flex-1">
                  <h3 className="font-bold">{s.title}</h3>
                  <p className="text-sm font-semibold text-ink-3">
                    {link ? <Link to={st.to!} className="text-brand hover:underline">{st.where}</Link> : st.where}
                  </p>
                  <p className="mt-1.5 text-[15px] leading-relaxed text-ink-2">{st.body}</p>
                </div>
              </li>
            )
          })}
        </ol>
      </section>

      <section id="tests">
        <h2 className="text-[22px] font-bold tracking-tight md:text-[26px]">Test posts to copy</h2>
        <p className="mt-1 text-ink-2">Post these in <b>your own private channel</b>, one at a time, with copying sent to your MT5 demo. Close the test trades before the next round.</p>
        <div className="mt-5 grid gap-3 md:grid-cols-2">
          {TESTS.map((x) => (
            <div key={x.name} className="rounded-3xl border border-line bg-surface p-4 md:p-5">
              <h3 className="font-bold">{x.name}</h3>
              <CopyPost text={x.post} />
              <p className="mt-2 text-sm text-ink-2"><b className="text-ink">You should see:</b> {x.expect}</p>
            </div>
          ))}
        </div>
        <p className="mt-4 text-sm text-ink-3">
          Prefer a quick check without trading? Open the channel and use <b>Test this channel</b>: it gives you a one-time code, reads your post and shows the trade it would place, without placing it.
        </p>
      </section>

      <div className="flex items-start gap-3 rounded-3xl border border-warn/40 bg-warn-soft p-4 text-sm text-ink-2">
        <TriangleAlert className="mt-0.5 size-5 shrink-0 text-warn" />
        <span>
          <b className="text-warn">Trading forex and gold is high risk.</b> Test on demo or practice money first and go live only with money you can afford to lose. PipStream copies the signals you choose and is not financial advice.
        </span>
      </div>
    </div>
  )
}

/** Public page: pips.stream/guide. Linked from the landing page and the app. */
export default function GuidePage() {
  const { user } = useSession()
  useEffect(() => {
    document.title = 'Setup guide · PipStream'
    return () => { document.title = 'PipStream' }
  }, [])
  const cta = user ? { to: nextStep(user), label: 'Open PipStream' } : { to: '/signup', label: 'Start free' }
  return (
    <div className="min-h-dvh bg-bg">
      <header className="sticky top-0 z-40 border-b border-line/60 bg-bg/80 backdrop-blur-xl safe-top">
        <div className="mx-auto flex h-16 max-w-4xl items-center justify-between gap-2 px-5">
          <Link to="/" state={{ site: true }} aria-label="PipStream home"><Logo size={26} /></Link>
          <span className="flex items-center gap-1">
            <ThemeButton />
            <Link to={cta.to} className={clsx('rounded-full bg-brand px-4 py-2 text-sm font-semibold text-brand-ink')}>{cta.label}</Link>
          </span>
        </div>
      </header>
      <main className="mx-auto max-w-4xl px-5 pt-8 pb-20 md:pt-12">
        <p className="text-sm font-semibold tracking-wide text-brand uppercase">Setup guide</p>
        <h1 className="mt-2 text-[32px] leading-tight font-bold tracking-tight text-balance md:text-[44px]">Set up PipStream and test your first signals</h1>
        <p className="mt-3 max-w-[60ch] text-[17px] leading-relaxed text-ink-2">
          Watch the one-minute walkthrough, then follow the steps. You'll go from sign-up to tested trades on a MetaTrader 5 demo in about 10 minutes.
        </p>
        <div className="mt-8"><GuideContent cta={cta} /></div>
      </main>
    </div>
  )
}

/** The same guide inside the app, under Home's menu. */
export function AppGuide() {
  const { user } = useSession()
  const done = user?.onboarding.complete
  return (
    <Page title="Setup guide">
      <GuideContent inApp cta={done ? { to: '/app/channels', label: 'Open my channels' } : { to: user ? nextStep(user) : '/app', label: 'Continue setup' }} />
    </Page>
  )
}
