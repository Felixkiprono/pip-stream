import { Download, FileText, TriangleAlert } from 'lucide-react'
import { useEffect, type ReactNode } from 'react'
import { Link } from 'react-router'
import { ThemeButton } from '../components/Plan'
import { ArtAllow, ArtFolder, ArtInputs, ArtPanel, ArtRiskNavigator } from '../components/RiskGuardArt'
import { Logo } from '../components/ui'
import { SiteFooter } from './Legal'

/*
 * RiskGuard, Felix's free risk manager EA. Separate from the PipStream EA.
 * The text is Guide.pdf (version 1.03) as a page: when the guide changes, change both.
 */

const FILES = '/downloads/riskguard'

const SETTINGS: [name: string, value: string, what: string][] = [
  ['When a limit is reached', 'Close and lock', 'Or alert only, which never touches your trades.'],
  ['Daily loss limit', '1%', '1% of your balance at the start of the day: 5 on a 500 account. Counts closed and open trades. When you hit it, RiskGuard locks for 24 hours, then starts again from the new balance.'],
  ['Total loss limit', 'Off', 'Optional. Measured from the starting balance. Stays locked until you change that balance.'],
  ['Starting balance', '0', '0 uses the balance when first attached. Prop accounts: enter the original size.'],
  ['Reset hour / minute', '00:00', 'Start of your trading day, in broker time.'],
  ['Max trades / lots', 'Off', 'Closes the newest trade when you go over.'],
  ['Risk per trade / stop loss points', '1% / 200', 'The panel shows the matching lot size. 200 points is 20 pips on most pairs.'],
]

function Part({ id, title, children }: { id: string; title: string; children: ReactNode }) {
  return (
    <section id={id} className="scroll-mt-24">
      <h2 className="text-[24px] leading-tight font-bold tracking-tight md:text-[30px]">{title}</h2>
      <div className="mt-4 space-y-3 text-[16px] leading-relaxed text-ink-2">{children}</div>
    </section>
  )
}

function Steps({ items }: { items: ReactNode[] }) {
  return (
    <ol className="space-y-3">
      {items.map((s, i) => (
        <li key={i} className="flex gap-3">
          <span className="grid size-7 shrink-0 place-items-center rounded-full bg-brand-soft text-sm font-bold text-brand">{i + 1}</span>
          <div className="min-w-0 flex-1">{s}</div>
        </li>
      ))}
    </ol>
  )
}

/** A picture under the step it belongs to. */
const Pic = ({ children }: { children: ReactNode }) => <div className="mt-3 max-w-[440px] text-ink">{children}</div>

function DownloadButton({ file, children }: { file: string; children: ReactNode }) {
  return (
    <a href={`${FILES}/${file}`} download={file} className="inline-flex min-h-13 items-center justify-center gap-2 rounded-2xl bg-brand px-6 text-[16px] font-semibold text-brand-ink shadow-card transition hover:brightness-110">
      <Download className="size-5" /> {children}
    </a>
  )
}

/** Public page: pips.stream/riskmanager. Linked from the footer. */
export default function RiskManager() {
  useEffect(() => {
    document.title = 'RiskGuard for MT4 and MT5 · PipStream'
    window.scrollTo(0, 0)
    return () => { document.title = 'PipStream' }
  }, [])

  return (
    <div className="min-h-dvh bg-bg">
      <header className="sticky top-0 z-40 border-b border-line/60 bg-bg/80 backdrop-blur-xl safe-top">
        <div className="mx-auto flex h-16 max-w-3xl items-center justify-between gap-2 px-5">
          <Link to="/" state={{ site: true }} aria-label="PipStream home"><Logo size={26} /></Link>
          <ThemeButton />
        </div>
      </header>

      <main className="mx-auto max-w-3xl px-5 pt-8 pb-20 md:pt-12">
        <p className="text-sm font-semibold tracking-wide text-brand uppercase">Free EA for MetaTrader 4 and 5</p>
        <h1 className="mt-2 text-[36px] leading-tight font-bold tracking-tight md:text-[48px]">RiskGuard</h1>
        <p className="mt-3 text-[18px] leading-relaxed text-ink-2">RiskGuard closes all trades and locks your account when you hit your loss limit.</p>
        <p className="mt-2 text-sm text-ink-3">By Felix · Version 1.03</p>

        <div className="mt-7 grid gap-3 sm:grid-cols-2">
          <DownloadButton file="RiskGuard.ex4">Download for MT4</DownloadButton>
          <DownloadButton file="RiskGuard.ex5">Download for MT5</DownloadButton>
        </div>
        <div role="note" className="mt-4 flex gap-3 rounded-2xl border border-warn/40 bg-warn-soft p-4 text-[15px] text-ink">
          <TriangleAlert className="mt-0.5 size-5 shrink-0 text-warn" />
          <p>Test on a demo account first. RiskGuard closes ALL trades on the account, including those from other EAs. It helps limit losses but cannot guarantee it.</p>
        </div>
        <a href={`${FILES}/Guide.pdf`} download="Guide.pdf" className="mt-2 inline-flex min-h-11 items-center gap-2 font-semibold text-brand hover:underline">
          <FileText className="size-4" /> Download guide (PDF)
        </a>

        <div className="mt-10 space-y-12">
          <Part id="about" title="What it does">
            <p>RiskGuard watches your whole account. When you hit your loss limit, it closes every trade, deletes pending orders and locks trading for 24 hours. It does not open trades on your account.</p>
          </Part>

          <Part id="install" title="Install">
            <Steps items={[
              <>In MetaTrader, choose <b>File → Open Data Folder</b>.</>,
              <><b>MT4:</b> copy RiskGuard.ex4 into <b>MQL4/Experts</b>. <b>MT5:</b> copy RiskGuard.ex5 into <b>MQL5/Experts</b>.<Pic><ArtFolder /></Pic></>,
              <>In the Navigator, right-click <b>Expert Advisors</b> and choose <b>Refresh</b>.</>,
              <>Drag RiskGuard onto <b>one chart only</b>. Any symbol works; it protects them all.<Pic><ArtRiskNavigator /></Pic></>,
              <>Allow algo/live trading in the window that opens, and turn on <b>Algo Trading</b> (MT5) or <b>AutoTrading</b> (MT4) in the toolbar.<Pic><ArtAllow /></Pic></>,
            ]} />
            <p>The panel should show <b>ACTIVE</b> after about 5 seconds.</p>
            <div className="grid gap-4 sm:grid-cols-2"><ArtPanel /><ArtPanel locked /></div>
            <p className="text-sm text-ink-3">Pictures on this page are drawings, not screenshots. Panel amounts are examples.</p>
            <p><b>MT4 only:</b> in the Account History tab, right-click and choose <b>All History</b>.</p>
          </Part>

          <Part id="settings" title="Main settings">
            <ul className="divide-y divide-line rounded-3xl border border-line bg-surface">
              {SETTINGS.map(([name, value, what]) => (
                <li key={name} className="px-5 py-4">
                  <div className="flex items-baseline justify-between gap-4">
                    <span className="font-semibold text-ink">{name}</span>
                    <span className="shrink-0 text-sm font-semibold text-brand"><span className="sr-only">Default: </span>{value}</span>
                  </div>
                  <p className="mt-0.5 text-[15px]">{what}</p>
                </li>
              ))}
            </ul>
            <p className="text-sm text-ink-3">The value on the right is the default.</p>
            <p className="pt-2">You set these in the <b>Inputs</b> tab of the window that opens when you attach RiskGuard. The main ones are highlighted, shown with their defaults:</p>
            <div className="max-w-[560px] text-ink"><ArtInputs /></div>
          </Part>

          <Part id="test" title="Test it before you trust it">
            <h3 className="text-[17px] font-bold text-ink">Strategy Tester (no account risk)</h3>
            <Steps items={[
              <>Press <b>Ctrl+R</b> to open the tester and pick RiskGuard.</>,
              <>Choose EURUSD, H1, one month, with <b>Visual mode</b> on.</>,
              <>Press <b>Start</b>. Sample trades open by themselves.</>,
              <>Watch the panel go to <b>WARNING</b>, then <b>LOCKED</b>, and see trades close.</>,
            ]} />
            <h3 className="pt-4 text-[17px] font-bold text-ink">Demo account</h3>
            <Steps items={[
              <>Set <b>Limits are in</b> to <b>Money</b> and the daily limit to <b>5</b>.</>,
              <>Open a small trade and wait for a 5 loss.</>,
              <>It should close, and the panel should show <b>LOCKED 24H</b>.</>,
              <>Open another trade. It should close straight away.</>,
            ]} />
            <p className="rounded-2xl bg-surface-2 p-4 text-[15px]"><b>To clear a test lock:</b> remove RiskGuard, press F3, delete the entries starting with <code className="font-mono">RG_</code>, then attach it again.</p>
          </Part>

          <Part id="good-to-know" title="Good to know">
            <ul className="list-disc space-y-2 pl-5">
              <li>It works only while MetaTrader is open and online. Use a VPS for 24-hour cover. It cannot be installed in the phone app.</li>
              <li>The lock stays on if you restart MetaTrader or change the settings.</li>
              <li>Keep trades small. On a big trade, the spread alone can pass your limit the moment it opens.</li>
              <li>Price gaps and slippage can push a loss past the limit. Set yours tighter than your prop firm's rule.</li>
              <li>It closes all trades, including those from other EAs. It cannot stop an order opening, only close it right after.</li>
              <li>If the panel says <b>ALGO TRADING OFF</b>, you are not protected.</li>
            </ul>
            <p>You are responsible for your own trading.</p>
          </Part>
        </div>
      </main>
      <SiteFooter />
    </div>
  )
}
