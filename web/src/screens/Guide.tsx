import clsx from 'clsx'
import { Check, ChevronDown, Copy, Download, Lightbulb, RefreshCw, TriangleAlert } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Page } from '../components/AppShell'
import { copyText } from '../components/EaPair'
import { ArtChart, ArtConnected, ArtNavigator, ArtOptions, ArtTerminal, ArtTgChannel } from '../components/GuideArt'
import { GuideVideo } from '../components/GuideVideo'
import { ThemeButton } from '../components/Plan'
import { Logo } from '../components/ui'
import { nextStep, useSession } from '../lib/session'

/*
 * The setup guide, written for people who are not technical: short parts, one action per step,
 * "you should see" after each, pictures of the MetaTrader screens, and a help section at the end.
 */

const EA_VERSION = '1.17'

function CopyPost({ text }: { text: string }) {
  const [ok, setOk] = useState(false)
  return (
    <div className="mt-2 flex items-start gap-2 rounded-2xl bg-tg/10 p-3">
      <code className="min-w-0 flex-1 font-mono text-[13px] break-all whitespace-pre-wrap">{text}</code>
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

/** One part of the guide ("Part 2 · Connect Telegram"). */
function Part({ id, n, title, time, intro, children }: { id: string; n: number; title: string; time: string; intro: ReactNode; children: ReactNode }) {
  return (
    <section id={id} className="scroll-mt-24">
      <p className="text-sm font-semibold tracking-wide text-brand uppercase">Part {n} · {time}</p>
      <h2 className="mt-1 text-[24px] leading-tight font-bold tracking-tight md:text-[30px]">{title}</h2>
      <p className="mt-1.5 max-w-[65ch] text-[16px] leading-relaxed text-ink-2">{intro}</p>
      <ol className="mt-5 space-y-3">{children}</ol>
    </section>
  )
}

/** One action. `see` is what the person should see when it worked. */
function S({ n, title, children, see, art, go }: { n: number; title: ReactNode; children?: ReactNode; see?: ReactNode; art?: ReactNode; go?: { to: string; label: string } }) {
  return (
    <li className="rounded-3xl border border-line bg-surface p-4 md:p-5">
      <div className={clsx('gap-6', art && 'md:grid md:grid-cols-[1fr_minmax(0,340px)]')}>
        <div className="flex gap-4">
          <span className="grid size-9 shrink-0 place-items-center rounded-full bg-brand-soft font-bold text-brand">{n}</span>
          <div className="min-w-0 flex-1">
            <h3 className="text-[17px] font-bold">{title}</h3>
            {children && <div className="mt-1.5 space-y-2 text-[15px] leading-relaxed text-ink-2">{children}</div>}
            {see && (
              <p className="mt-3 flex items-start gap-2 rounded-2xl bg-up-soft px-3 py-2 text-sm text-ink-2">
                <Check className="mt-0.5 size-4 shrink-0 text-up" strokeWidth={3} />
                <span><b className="text-up">You should see:</b> {see}</span>
              </p>
            )}
            {go && (
              <Link to={go.to} className="mt-3 inline-flex min-h-11 items-center rounded-2xl bg-brand px-4 text-sm font-semibold text-brand-ink">{go.label}</Link>
            )}
          </div>
        </div>
        {art && <div className="mt-4 md:mt-0">{art}</div>}
      </div>
    </li>
  )
}

function Tip({ children, tone = 'brand' }: { children: ReactNode; tone?: 'brand' | 'warn' }) {
  return (
    <li className={clsx('flex items-start gap-3 rounded-3xl p-4 text-[15px] text-ink-2', tone === 'brand' ? 'bg-brand-soft' : 'border border-warn/40 bg-warn-soft')}>
      {tone === 'brand' ? <Lightbulb className="mt-0.5 size-5 shrink-0 text-brand" /> : <TriangleAlert className="mt-0.5 size-5 shrink-0 text-warn" />}
      <div>{children}</div>
    </li>
  )
}

function Faq({ q, children }: { q: string; children: ReactNode }) {
  return (
    <details className="group rounded-3xl border border-line bg-surface p-4 md:p-5">
      <summary className="flex cursor-pointer list-none items-center gap-3 text-[16px] font-bold">
        <span className="flex-1">{q}</span>
        <ChevronDown className="size-5 shrink-0 text-ink-3 transition group-open:rotate-180" />
      </summary>
      <div className="mt-3 space-y-2 text-[15px] leading-relaxed text-ink-2">{children}</div>
    </details>
  )
}

const TESTS: { name: string; post: string; expect: string; reply?: boolean }[] = [
  { name: 'Test 1 · a normal signal', post: 'XAUUSD BUY 3758\nSL 3751.5\nTP1 3761.5\nTP2 3765.5\nTP3 open', expect: 'three 0.01 buys open in MetaTrader: one for TP1, one for TP2 and one with no take profit (“TP3 open”) that rides on, all with the stop loss. Change the prices to be close to the gold price right now.' },
  { name: 'Test 2 · lock profit', post: 'Lock half, BE+', reply: true, expect: 'the TP1 trade closes and the other two move their stop loss to entry + 10 pips (or to entry if price is not there yet).' },
  { name: 'Test 3 · enter now, levels later', post: 'XAUUSD BUY NOW', expect: 'three 0.01 buys open straight away with the 100 pip safety stop loss. Post the next message within 3 minutes.' },
  { name: 'Test 4 · the levels', post: 'SL 3750.5\nTP1 3762.5\nTP2 3766.5', expect: 'the stop loss and take profits are set on the same three trades from test 3. Nothing new opens.' },
]

/** The video, then the parts, then help. Used on /guide and inside the app. */
export function GuideContent({ cta, inApp }: { cta: { to: string; label: string }; inApp?: boolean }) {
  const site = typeof window === 'undefined' ? 'https://pips.stream' : window.location.origin
  const parts: [string, string][] = [['before', 'Before you start'], ['account', '1 · Account'], ['telegram', '2 · Telegram'], ['channels', '3 · Channels'], ['metatrader', '4 · MetaTrader'], ['settings', '5 · Settings'], ['test', '6 · Test'], ['logs', '7 · Trades and logs'], ['live', '8 · Go live'], ['help', 'Help']]
  return (
    <div className="space-y-12">
      <GuideVideo cta={cta} />

      <nav aria-label="Guide parts" className="-mt-4 flex flex-wrap gap-2">
        {parts.map(([id, label]) => (
          <a key={id} href={`#${id}`} className="rounded-full border border-line bg-surface px-3.5 py-1.5 text-sm font-semibold text-ink-2 hover:text-ink">{label}</a>
        ))}
      </nav>

      <section id="before" className="scroll-mt-24">
        <h2 className="text-[24px] font-bold tracking-tight md:text-[30px]">Before you start</h2>
        <p className="mt-1.5 text-[16px] text-ink-2">The whole setup takes about 15 minutes, once. Have these ready:</p>
        <ul className="mt-4 grid gap-3 sm:grid-cols-2">
          {[
            ['Your phone with Telegram', 'The same Telegram account that is in your signal channels.'],
            ['A computer: Windows or Mac', 'MetaTrader 5 runs there and places the trades. A VPS works too.'],
            ['MetaTrader 5 with a demo account', 'Download MetaTrader 5 from your broker and open a free demo account. You test with demo money first.'],
            ['About 15 minutes', 'You only do this once.'],
          ].map(([t, d]) => (
            <li key={t} className="flex gap-3 rounded-3xl border border-line bg-surface p-4">
              <span className="grid size-6 shrink-0 place-items-center rounded-full bg-up text-white"><Check className="size-3.5" strokeWidth={3} /></span>
              <span><span className="block font-bold">{t}</span><span className="block text-sm text-ink-2">{d}</span></span>
            </li>
          ))}
        </ul>
      </section>

      <Part id="account" n={1} title="Create your PipStream account" time="1 minute" intro="Your account starts with a free trial and practice money, so nothing real can be traded while you learn.">
        <S n={1} title="Open the sign-up page" go={inApp ? undefined : { to: '/signup', label: 'Open sign-up' }}>
          <p>Go to <b>{site.replace(/^https?:\/\//, '')}</b> and tap <b>Start free</b>.</p>
        </S>
        <S n={2} title="Fill in your name, email and a password" see="the “Connect your Telegram” screen.">
          <p>Use a password of at least 8 characters that you don't use anywhere else. Tick the box to confirm you are 18 or older and accept the terms, then tap <b>Create account</b>.</p>
        </S>
      </Part>

      <Part id="telegram" n={2} title="Connect your Telegram" time="2 minutes" intro="PipStream reads the signals through your own Telegram. It only reads the chats you pick. It never posts and never reads your private chats.">
        <S n={1} title="Type your phone number">
          <p>Use the number of the Telegram account that is in your signal channels, with your country code (for example <b>+44</b> for the UK). Tap <b>Send me a code</b>.</p>
        </S>
        <S n={2} title="Type the code from the Telegram app" see="“Telegram connected”.">
          <p>The code arrives <b>inside the Telegram app</b>, as a message from “Telegram”, not by SMS. Type it into PipStream.</p>
          <p>If you set a <b>two-step verification password</b> in Telegram, PipStream asks for it next. That is your Telegram password, not your PipStream one.</p>
          <p>No code? Tap <b>Log in with a QR code instead</b>. On your phone open Telegram → <b>Settings → Devices → Link Desktop Device</b> and point the camera at the code.</p>
        </S>
      </Part>

      <Part id="channels" n={3} title="Choose the channels to copy" time="2 minutes" intro="PipStream lists the channels and groups on your Telegram. You pick which ones it copies.">
        <S n={1} title="Make your own private test channel in Telegram" art={<ArtTgChannel />}>
          <p>In Telegram tap the pencil (or <b>New Message</b>) → <b>New Channel</b>, name it <b>My Test Channel</b> and choose <b>Private</b>. Only you are in it.</p>
          <p>This is where you post practice signals in Part 6, so you can see PipStream work without waiting for a real signal.</p>
        </S>
        <S n={2} title="Tick your signal channels and your test channel" see="a short test screen. You can skip it and do the full test in Part 6." go={inApp ? { to: '/start/channels?from=app', label: 'Pick channels' } : undefined}>
          <p>Tap each channel that posts signals, plus <b>My Test Channel</b>, then tap <b>Copy</b>. New channel not in the list? Go back and open the list again.</p>
        </S>
      </Part>

      <Part id="metatrader" n={4} title="Connect MetaTrader 5" time="5 minutes" intro="PipStream sends each trade to a small helper called the PipStream EA. It runs inside MetaTrader 5 on your computer and places the order. Do this part on the computer where MetaTrader 5 is installed.">
        <S n={1} title="Open MetaTrader 5 and log in to your demo account">
          <p>In MetaTrader 5 click <b>File → Login to Trade Account</b> and use the demo login from your broker. Leave MetaTrader open.</p>
        </S>
        <S n={2} title="In PipStream, open Brokers → Connect MetaTrader" go={inApp ? { to: '/app/brokers', label: 'Open Brokers' } : undefined}>
          <p>On the same computer, sign in to PipStream, open <b>Brokers</b> (under Settings on a phone), tap <b>Connect MetaTrader</b> and choose <b>MetaTrader 5</b>.</p>
        </S>
        <S n={3} title="Easiest way: the one-line setup" art={<ArtTerminal />} see="“Connected” on the Brokers page within about a minute.">
          <p>Choose <b>Windows</b> or <b>Mac</b>, tap <b>Get my setup command</b>, then <b>Copy</b>.</p>
          <p><b>Windows:</b> press the Windows key, type <b>PowerShell</b>, press Enter. <b>Mac:</b> press Cmd+Space, type <b>Terminal</b>, press Enter.</p>
          <p>Paste the command (Ctrl+V on Windows, Cmd+V on Mac) and press <b>Enter</b>. It installs the PipStream EA, allows it, reopens MetaTrader with PipStream on a chart and links it to your account. Follow anything it asks on screen.</p>
          <p className="text-sm text-ink-3">The command works once, for 24 hours, and only touches MetaTrader's PipStream files, never your broker login. It worked? Go to step 8.</p>
        </S>

        <li className="px-1 pt-2 text-sm font-semibold tracking-wide text-ink-3 uppercase">Or do it by hand: steps 4 to 7</li>
        <S n={4} title="Download the PipStream EA and put it in MetaTrader" art={<ArtNavigator />}>
          <a href="/ea/PipStream.mq5" download className="inline-flex min-h-11 items-center gap-2 rounded-2xl bg-brand px-4 text-sm font-semibold text-brand-ink">
            <Download className="size-4" /> Download PipStream.mq5
          </a>
          <p><b>Windows:</b> in MetaTrader 5 click <b>File → Open Data Folder</b>, open <b>MQL5 → Experts</b> and drag the downloaded file in.</p>
          <p><b>Mac:</b> open Finder, press <b>Cmd+Shift+G</b>, paste the folder shown on the Brokers page and drag the file in.</p>
          <p>Back in MetaTrader, in the <b>Navigator</b> panel (Ctrl+N), right-click <b>Expert Advisors → Refresh</b>. Still not listed? Click <b>IDE</b> in the toolbar, open <b>Experts → PipStream</b> and press <b>Compile</b>.</p>
        </S>
        <S n={5} title="Allow PipStream to reach the internet" art={<ArtOptions url={site} />}>
          <p>Click <b>Tools → Options</b>, then the <b>Expert Advisors</b> tab. Tick <b>Allow algorithmic trading</b> and <b>Allow WebRequest for listed URL</b>, add this address, and press OK:</p>
          <CopyPost text={site} />
        </S>
        <S n={6} title="Drag PipStream onto one chart and turn on Algo Trading" art={<ArtChart version={EA_VERSION} />} see={<>a 6-digit code in big gold numbers on the chart, and <b>PipStream {EA_VERSION}</b> at the top left.</>}>
          <p>Open any chart (XAUUSD is fine). Drag <b>PipStream</b> from the Navigator onto it, leave the settings as they are and press <b>OK</b>.</p>
          <p>In the toolbar, click <b>Algo Trading</b> so it turns <b>green</b>.</p>
        </S>
        <S n={7} title="Type the code into PipStream" see="“Connected”, with your demo account and balance." art={<ArtConnected />}>
          <p>On the Brokers page, type the 6-digit code from the chart.</p>
        </S>
        <S n={8} title="Keep MetaTrader 5 running">
          <p>Your computer places the trades, so MetaTrader must stay open and the computer awake and online. To copy around the clock without your computer, use a VPS or MetaTrader's own hosting (right-click your account in the Navigator → <b>Register a Virtual Server</b>).</p>
          {inApp && <p className="text-sm text-ink-3">We're also planning to host MetaTrader for you on our servers. It isn't available yet, but you can <Link className="font-semibold text-brand underline" to="/app/hosting">join the waiting list</Link>.</p>}
        </S>
        <Tip tone="warn">
          <p className="flex items-center gap-1.5 font-bold text-warn"><RefreshCw className="size-4" /> Connected before today? Update to PipStream EA {EA_VERSION}.</p>
          <p className="mt-1">Version {EA_VERSION} is needed to track pending orders and cancel them when the channel says so. Look at the top left of your chart. If it shows an older number:</p>
          <ol className="mt-2 list-decimal space-y-1 pl-5">
            <li><b>Easiest:</b> run the one-line setup again (step 3). It installs the new version and links it for you.</li>
            <li><b>By hand:</b> download the file again (step 4) and replace the old one in <b>MQL5 → Experts</b>. Right-click <b>Expert Advisors → Refresh</b>, remove PipStream from the chart (right-click the chart → <b>Expert list → Remove</b>) and drag it on again. If a code shows, type it on the Brokers page.</li>
          </ol>
          <p className="mt-1">The chart should then say <b>PipStream {EA_VERSION}</b>.</p>
        </Tip>
      </Part>

      <Part id="settings" n={5} title="Choose your copy settings" time="2 minutes" intro="These say where trades go and how big they are. Set them for each channel, including your test channel.">
        <S n={1} title="Open Channels and tap a channel" go={inApp ? { to: '/app/channels', label: 'Open Channels' } : undefined}>
          <p>The <b>Copy settings</b> tab opens.</p>
        </S>
        <S n={2} title="Send trades to your MetaTrader demo">
          <p>Under <b>Send trades to</b>, tap your MetaTrader account, then switch on <b>Place trades in this demo account</b>.</p>
        </S>
        <S n={3} title="Set the trade size">
          <p>Under <b>Trade size</b>, choose <b>The same lot size every time</b> and type <b>0.03</b> lots. A signal with several targets shares this total: 0.03 gives three 0.01 trades. Not sure? 0.03 on a demo is a good start.</p>
        </S>
        <S n={4} title="Keep your trades protected">
          <p>Under <b>Stop loss and take profit</b>, leave <b>Only copy signals with a stop loss</b> on, and turn on <b>Protect profit after the first target</b>: when TP1 is hit, the stop loss on the rest moves to your entry plus a little profit.</p>
          <p>Under <b>Limits</b> you can set <b>Most open at once</b> and <b>Stop after losing</b> a set amount in a day.</p>
        </S>
        <S n={5} title={<>Turn on Trade right away on “BUY NOW”</>} see="“Saved”.">
          <p>Open <b>More options</b>. Many channels post “BUY NOW” first and the stop loss and take profits a minute later. With this on, PipStream enters straight away with a <b>safety stop loss</b> (100 pips, which is $10 on gold) and sets the real levels when they arrive. <b>Profit to keep when protecting</b> is 10 pips, used when the channel says BE+. Tap <b>Save</b>.</p>
        </S>
      </Part>

      <Part id="test" n={6} title="Test with your own signals" time="4 minutes" intro="First check how PipStream reads a post in the Sandbox. Then, from your phone, post the tests in My Test Channel one at a time and watch MetaTrader and the Inbox in PipStream.">
        <S n={1} title="Try a post in the Sandbox" see="“PipStream reads this as” with the pair, direction, entry, stop loss and take profits, and “Nothing was traded”." go={inApp ? { to: '/app/sandbox', label: 'Open Sandbox' } : undefined}>
          <p>Open <b>Settings → Sandbox</b>. Paste a post from one of your channels (or tap an example) and tap <b>Read this signal</b>. Nothing on that page places a trade, so try as many posts as you like. Read wrong? Tap <b>Read wrong?</b> and tell us.</p>
        </S>
        {TESTS.map((x, i) => (
          <S key={x.name} n={i + 2} title={x.name} see={x.expect}>
            {x.reply && <p>In Telegram, <b>reply</b> to your test 1 signal with this (press and hold the signal, then <b>Reply</b>). Without the reply PipStream can't be sure which trade it is about, and leaves it alone.</p>}
            <CopyPost text={x.post} />
          </S>
        ))}
        <Tip>
          Close the test trades in MetaTrader before the next round. Want a quick check that trades nothing? Open the channel and use <b>Test this channel</b>: it reads your post and shows the trade it would place.
        </Tip>
      </Part>

      <Part id="logs" n={7} title="Check your trades and logs" time="1 minute" intro="Everything PipStream did is written down, so you can check it any time.">
        <S n={1} title="Open Trades" go={inApp ? { to: '/app/trades', label: 'Open Trades' } : undefined} see="your test trades, each closed one with its profit, whether it closed at the take profit, the stop loss or by hand in MetaTrader.">
          <p>Tap <b>Open</b>, <b>Closed</b> or <b>Failed</b> at the top. Tap any trade to see the original post and what happened, step by step.</p>
        </S>
        <S n={2} title="Open Settings → History for the full logs" go={inApp ? { to: '/app/history', label: 'Open History' } : undefined}>
          <p><b>All trades</b> lists entry, exit and profit for each trade. <b>All signals</b> shows every signal and what happened to it. <b>Posts not copied</b> shows what PipStream left alone, and why. <b>Search and download</b> saves a file for a date or market.</p>
        </S>
      </Part>

      <Part id="live" n={8} title="Go live, when you're ready" time="1 minute" intro="Only when the tests did what you expected, and only with money you can afford to lose.">
        <S n={1} title="Connect your real MetaTrader account">
          <p>Log in to your real account in MetaTrader 5 and connect it on the Brokers page, the same way as the demo.</p>
        </S>
        <S n={2} title="Tap Live on Home" see="your MetaTrader balance, open trades, open profit and today's closed profit on Home.">
          <p>At the top of Home, tap <b>Live</b>, pick your real account and confirm <b>Yes, trade with real money</b>. All your channels move to that account and keep their settings. Tap <b>Practice</b> to switch back at any time.</p>
        </S>
        <S n={3} title="Keep an eye on it" see="every trade on Home and in Trades, and every open, close or skipped signal in your Inbox and on Telegram.">
          <p>Tap <b>Pause copying</b> on Home at any time. Open trades are not touched.</p>
        </S>
      </Part>

      <section id="help" className="scroll-mt-24">
        <h2 className="text-[24px] font-bold tracking-tight md:text-[30px]">Something not working?</h2>
        <p className="mt-1.5 text-[16px] text-ink-2">The most common problems and how to fix them. Tap one to open it.</p>
        <div className="mt-5 space-y-3">
          <Faq q="MetaTrader shows as offline, or “Waiting for your terminal”">
            <ul className="list-disc space-y-1 pl-5">
              <li>MetaTrader 5 is open and logged in, and the computer is awake and online.</li>
              <li><b>Algo Trading</b> in the toolbar is <b>green</b>.</li>
              <li>PipStream is still on a chart: its name shows at the top left of that chart. Closed the chart? Drag PipStream onto a chart again.</li>
              <li><b>Tools → Options → Expert Advisors</b> lists <b>{site}</b> exactly, with <b>Allow WebRequest</b> ticked.</li>
              <li>The chart says <b>PipStream {EA_VERSION}</b>. Older? Update it (end of Part 4).</li>
              <li>The top left of the chart says what's wrong, if anything. Still stuck? Run the one-line setup again: it fixes all of the above.</li>
            </ul>
          </Faq>
          <Faq q="A signal was posted but no trade opened">
            <p>First open your <b>Inbox</b>, or <b>Settings → History → Posts not copied</b>: every skipped signal says why. The usual reasons:</p>
            <ul className="list-disc space-y-1 pl-5">
              <li><b>Copying is paused</b> on Home, or <b>Copy this channel</b> is off in the channel's settings.</li>
              <li>Trades go to <b>Practice</b>, not MetaTrader: check <b>Send trades to</b> in Copy settings.</li>
              <li><b>Ask me before each trade</b> is on and nobody answered the bot within 5 minutes.</li>
              <li>By the time the post came, the price had already passed the stop loss or TP1, or moved too far from the entry. PipStream skips late signals on purpose.</li>
              <li>The post only said “SELL NOW” or “BUY NOW”: see the next question.</li>
              <li>MetaTrader was offline, the market was closed, or the lot size is below your broker's minimum. The alert says which.</li>
            </ul>
          </Faq>
          <Faq q="“SELL NOW” or “BUY NOW” didn't open anything straight away">
            <p>That is the setting doing its job. With <b>Trade right away on “BUY NOW”</b> off, PipStream waits for the channel's next post with the stop loss and take profits, and opens the trade then.</p>
            <p>To enter immediately, turn it on in the channel's <b>Copy settings</b> (Part 5). PipStream then opens with the safety stop loss and sets the real levels when they come. If none come within 3 minutes, the trade keeps the safety stop and you get a ⏳ alert.</p>
          </Faq>
          <Faq q="A pending order wasn't cancelled when the channel cancelled it">
            <p>Update to <b>PipStream EA {EA_VERSION}</b> (end of Part 4). Older versions can't see pending orders.</p>
          </Faq>
          <Faq q="The Telegram code doesn't arrive">
            <p>Look in the Telegram app, not your SMS: the code comes as a message from “Telegram”. Still nothing? Use <b>Log in with a QR code instead</b>. Asked for a password? That is your Telegram two-step verification password.</p>
          </Faq>
          <Faq q="PipStream isn't listed in MetaTrader's Navigator">
            <p>Right-click <b>Expert Advisors → Refresh</b>. Still missing? Click <b>IDE</b> in the toolbar, open <b>Experts → PipStream</b> and press <b>Compile</b>. Or use the one-line setup, which does this for you.</p>
          </Faq>
        </div>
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
            <Link to={cta.to} className="rounded-full bg-brand px-4 py-2 text-sm font-semibold text-brand-ink">{cta.label}</Link>
          </span>
        </div>
      </header>
      <main className="mx-auto max-w-4xl px-5 pt-8 pb-20 md:pt-12">
        <p className="text-sm font-semibold tracking-wide text-brand uppercase">Setup guide</p>
        <h1 className="mt-2 text-[32px] leading-tight font-bold tracking-tight text-balance md:text-[44px]">Set up PipStream, step by step</h1>
        <p className="mt-3 max-w-[60ch] text-[17px] leading-relaxed text-ink-2">
          No technical knowledge needed. Watch the short video, then follow the parts below in order. Each step says exactly what to tap and what you should see.
        </p>
        <div className="mt-8"><GuideContent cta={cta} /></div>
      </main>
    </div>
  )
}

/** The same guide inside the app. */
export function AppGuide() {
  const { user } = useSession()
  const done = user?.onboarding.complete
  return (
    <Page title="Setup guide">
      <GuideContent inApp cta={done ? { to: '/app/channels', label: 'Open my channels' } : { to: user ? nextStep(user) : '/app', label: 'Continue setup' }} />
    </Page>
  )
}
