import { TriangleAlert } from 'lucide-react'
import { useEffect, type ReactNode } from 'react'
import { Link } from 'react-router'
import { CookiePreferencesLink } from '../components/CookieConsent'
import { ThemeButton } from '../components/Plan'
import { Logo } from '../components/ui'

/**
 * How it works, Terms (including the software licence and acceptable use), Privacy, Risk Disclosure,
 * Cookie Policy and the Founding Member Offer. Short on purpose: plain language, PipStream's real behaviour.
 * Details not settled yet (legal entity, address, governing law, payment provider, timeframes) are left out,
 * never invented: see docs/legal-open-items.md. NOT YET REVIEWED BY COUNSEL.
 * When a document changes in a way customers must agree to again, bump LEGAL_UPDATED here and its version
 * in config/pipstream.php ('legal_versions').
 */
export const LEGAL_UPDATED = '14 December 2026'
const CONTACT = 'support@pips.stream'
const PRIVACY = 'privacy@pips.stream'

export type LegalDoc = 'how' | 'terms' | 'privacy' | 'risk' | 'cookies' | 'founding'

const TITLES: Record<LegalDoc, string> = {
  how: 'How PipStream works', terms: 'Terms of Service', privacy: 'Privacy Policy', risk: 'Risk Disclosure',
  cookies: 'Cookie Policy', founding: 'Founding Member Offer',
}

/** Footer columns, the same on the website and these pages. */
export const footerColumns: { title: string; links: [string, string][] }[] = [
  { title: 'Product', links: [['/how-it-works', 'How it works'], ['/#pricing', 'Pricing'], ['/signup', 'Create account']] },
  { title: 'Resources', links: [['/guide', 'Setup guide'], ['/riskmanager', 'RiskGuard EA'], ['/founding-terms', 'Founding offer'], ['/status', 'Status'], [`mailto:${CONTACT}`, 'Contact']] },
  { title: 'Legal', links: [['/terms', 'Terms'], ['/privacy', 'Privacy'], ['/risk-disclosure', 'Risk disclosure'], ['/cookies', 'Cookie policy']] },
]
export const legalLinks: [string, string][] = footerColumns[2].links

export const DISCLAIMER = 'PipStream is software that routes trading instructions from Telegram channels you choose to a trading account you connect. '
  + 'It does not create signals or give investment advice, does not hold your money, and is not a broker. Trading forex and CFDs carries a high risk of loss '
  + 'and is not suitable for everyone; only trade money you can afford to lose. The software is provided as is, without any promise of results.'

export function SiteFooter() {
  return (
    <footer className="border-t border-line safe-bottom">
      <div className="mx-auto grid max-w-6xl gap-8 px-5 py-10 sm:grid-cols-2 md:grid-cols-4">
        <div>
          <Logo size={22} />
          <p className="mt-3 max-w-xs text-sm text-ink-3">Copy the Telegram signals you choose to your MetaTrader account.</p>
        </div>
        {footerColumns.map((c) => (
          <nav key={c.title} aria-label={c.title}>
            <p className="text-sm font-semibold text-ink">{c.title}</p>
            <ul className="mt-3 space-y-2 text-sm text-ink-2">
              {c.links.map(([to, label]) => (
                <li key={to}>{to.startsWith('mailto:') ? <a href={to} className="hover:text-ink">{label}</a> : <Link to={to} className="hover:text-ink">{label}</Link>}</li>
              ))}
              {c.title === 'Legal' && <li><CookiePreferencesLink className="hover:text-ink" /></li>}
            </ul>
          </nav>
        ))}
      </div>
      <div className="mx-auto max-w-6xl border-t border-line px-5 py-6">
        <p className="text-sm text-ink-3">© {new Date().getFullYear()} PipStream · pips.stream</p>
        <p className="mt-3 text-xs leading-relaxed text-ink-3">{DISCLAIMER}</p>
      </div>
    </footer>
  )
}

export default function Legal({ doc }: { doc: LegalDoc }) {
  useEffect(() => {
    document.title = `${TITLES[doc]} · PipStream`
    if (!location.hash) window.scrollTo(0, 0)
    else document.getElementById(location.hash.slice(1))?.scrollIntoView()
    return () => { document.title = 'PipStream' }
  }, [doc])

  return (
    <div className="min-h-dvh bg-bg">
      <header className="sticky top-0 z-40 border-b border-line/60 bg-bg/80 backdrop-blur-xl safe-top">
        <div className="mx-auto flex h-16 max-w-3xl items-center justify-between gap-2 px-5">
          <Link to="/" state={{ site: true }} aria-label="PipStream home"><Logo size={26} /></Link>
          <span className="flex items-center gap-1">
            <ThemeButton />
            <Link to="/signup" className="rounded-full bg-brand px-4 py-2 text-sm font-semibold text-brand-ink">Create account</Link>
          </span>
        </div>
      </header>
      <main className="mx-auto max-w-3xl px-5 pt-10 pb-16">
        <h1 className="text-[32px] leading-tight font-bold tracking-tight md:text-[40px]">{TITLES[doc]}</h1>
        <p className="mt-2 text-sm text-ink-3">Last updated {LEGAL_UPDATED}</p>
        <div className="mt-8 space-y-7 text-[16px] leading-relaxed text-ink-2">
          {{ how: <How />, terms: <Terms />, privacy: <Privacy />, risk: <Risk />, cookies: <Cookies />, founding: <Founding /> }[doc]}
        </div>
        <p className="mt-12 text-sm text-ink-3">Questions? Email <a className="font-semibold text-brand" href={`mailto:${CONTACT}`}>{CONTACT}</a>.</p>
      </main>
      <SiteFooter />
    </div>
  )
}

function S({ id, title, children }: { id?: string; title: string; children: ReactNode }) {
  return (
    <section id={id} className="scroll-mt-20 space-y-2">
      <h2 className="text-[19px] font-bold tracking-tight text-ink">{title}</h2>
      {children}
    </section>
  )
}

function L({ children }: { children: ReactNode }) {
  return <ul className="list-disc space-y-1 pl-5">{children}</ul>
}

const A = ({ to, children }: { to: string; children: ReactNode }) => <Link className="font-semibold text-brand" to={to}>{children}</Link>

function RiskBox() {
  return (
    <div className="flex gap-3 rounded-2xl border border-warn/40 bg-warn-soft p-4 text-ink" role="note">
      <TriangleAlert className="mt-0.5 size-5 shrink-0 text-warn" />
      <p className="text-[15px]"><b>Trading forex, gold and CFDs is high risk.</b> You can lose some or all of your money. PipStream does not give financial advice.</p>
    </div>
  )
}

/* ------------------------------------------------------------------ How it works */

function How() {
  return (
    <>
      <p>PipStream is software. It copies trading signals from Telegram channels you choose to a trading account you connect, using settings you set.</p>
      <S title="What it does">
        <L>
          <li>Reads the Telegram channels you pick, through your own Telegram account, read-only.</li>
          <li>Recognises supported signals (symbol, buy or sell, entry, stop loss, take profits) and follow-ups such as “close half” or “move SL to entry”.</li>
          <li>Checks each one against your settings (lot size or risk, limits, filters) and sends the order to your Practice account or your MetaTrader 4/5 through the PipStream EA.</li>
          <li>Records what happened to every signal and alerts you to fills, refusals and failures.</li>
        </L>
      </S>
      <S title="What it doesn't do">
        <L>
          <li>Give advice, pick channels or instruments, or create signals.</li>
          <li>Promise profits, or that a signal is accurate or will be executed.</li>
          <li>Hold your money, act as a broker, or trade at its own discretion.</li>
          <li>Remove slippage, broker delays, outages or losses.</li>
        </L>
      </S>
      <S title="What stays with you">
        <p>
          You choose the channels and decide whether to follow them, set your own risk limits, choose and maintain your broker account, and monitor
          your positions. Test on Practice or a demo account first. Execution depends on Telegram, your broker, MetaTrader and the internet; posts can be
          unclear, late or duplicated, and fills can differ from the signal.
        </p>
      </S>
      <S title="How to stop">
        <p>
          <b>Pause copying</b> on Home stops new trades at once. You can also turn off a channel, remove a broker or disconnect Telegram. Open trades stay
          open until you close them at your broker.
        </p>
      </S>
    </>
  )
}

/* ------------------------------------------------------------------ Terms (with licence and acceptable use) */

function Terms() {
  return (
    <>
      <p>
        These Terms are the agreement between you and PipStream for the website, app, Expert Advisor and Telegram bot (the “Service”). By creating an
        account you accept them, the <A to="/privacy">Privacy Policy</A> and the <A to="/risk-disclosure">Risk Disclosure</A>.
      </p>
      <RiskBox />
      <S title="1. The Service">
        <p>
          PipStream is a software tool in a trial stage. It is not a broker, adviser or fund, does not hold a licence from any financial regulator
          (such as the US SEC or CFTC, the UK FCA or Kenya's CMA), and we do not claim that one is not required. Nothing we provide is financial advice.
        </p>
      </S>
      <S title="2. Your account">
        <L>
          <li>You must be 18 or older, allowed to trade leveraged products where you live, and follow your broker's and Telegram's terms.</li>
          <li>Keep your login safe; one person per account. You authorise PipStream to read the channels you select and to place, change and close orders on the account you connect, following your settings.</li>
        </L>
      </S>
      <S id="licence" title="3. Software licence">
        <p>
          We give you a limited, personal, non-transferable, revocable right to use the Service while your account is in good standing. We keep all
          rights in the software, its code, branding and documentation. Your trading accounts, settings and data remain yours.
        </p>
      </S>
      <S id="acceptable-use" title="4. Acceptable use">
        <p>Don't: resell or share access to get around limits; reverse engineer the software (except where the law allows); overload, probe or attack the Service; access other people's accounts; copy channels you have no right to; trade for others without any licence that requires; or break the law.</p>
      </S>
      <S title="5. Trial, plans and payments">
        <p>
          Any free or trial access is limited, may change, and is not a promise of permanent free access. Paid plans are priced in US dollars and are
          opening by early access; nothing is charged today. When payments open, a plan starts only when the payment provider confirms payment, renews
          until you cancel, and stays active to the end of the paid period. We never store full card details.
        </p>
      </S>
      <S title="6. Availability">
        <p>
          The Service depends on Telegram, brokers, MetaTrader, hosting and the internet. Signals can be missed, misread, delayed or filled at a different
          price. The Service is provided as is and as available.
        </p>
      </S>
      <S title="7. Liability">
        <p>
          To the extent the law allows, we are not liable for trading losses, lost profits or indirect loss, and our total liability is limited to what you
          paid us in the 3 months before the claim. This doesn't limit liability for fraud or gross negligence, or rights that consumer law gives you.
        </p>
      </S>
      <S title="8. Suspension and closing">
        <p>
          You can close your account at any time. We may suspend or close it for abuse, security risks, unlawful use, non-payment or a breach of these
          Terms, with notice where we reasonably can. <b>Suspension or closing never closes your open trades or removes their stop losses or take profits</b>;
          they stay at your broker and remain your responsibility.
        </p>
      </S>
      <S title="9. Changes, complaints and disputes">
        <p>
          We'll tell you before significant changes and ask you to accept them in the app. For a complaint or dispute, email {CONTACT} first so we can try to
          resolve it. Nothing here removes rights the law of your country gives you.
        </p>
      </S>
    </>
  )
}

/* ------------------------------------------------------------------ Privacy */

function Privacy() {
  return (
    <>
      <p>
        What we collect, why, and your choices. We follow data protection laws such as the EU/UK GDPR and Kenya's Data Protection Act where they apply.
        We don't sell your data. Contact: <a className="font-semibold text-brand" href={`mailto:${PRIVACY}`}>{PRIVACY}</a>.
      </p>
      <S title="What we collect">
        <L>
          <li><b>Account:</b> name, email, a one-way hash of your password, and the documents you accepted (version, time, IP).</li>
          <li><b>Telegram:</b> phone number, the login session (sealed so only the trading engine can use it), the channels you follow and their posts.</li>
          <li><b>Broker:</b> server, account number and login (passwords sealed, never shown again), plus balance, positions and prices your terminal reports.</li>
          <li><b>Activity:</b> when you use PipStream, your settings, each signal and what happened to it, orders, alerts, support messages and feedback.</li>
          <li><b>Security:</b> sign-in times, IP address, approximate location, browser and device.</li>
          <li><b>Website visits:</b> IP, approximate location, browser, referrer and campaign tags, counted on our own server.</li>
          <li><b>Plans:</b> your plan and early access requests. When payments open, payment status from the provider, never full card details.</li>
        </L>
      </S>
      <S title="Why">
        <p>To run the Service, secure your account, send account emails and alerts, understand how people find us, and meet legal obligations.</p>
      </S>
      <S title="Who we share it with">
        <p>Only service providers that need it: Telegram, your broker (and MetaApi if you use hosted MetaTrader), Google (only if you sign in with Google), Resend (email), Cloudflare and ipinfo.io (hosting, security, location from IP), our hosting providers, and a payment provider once payments open. Some are outside your country.</p>
      </S>
      <S title="How long we keep it">
        <p>Account and trading history while your account is open and for a limited time after. Sign-in history 180 days. Audit records 2 years. Payment records as long as tax law requires.</p>
      </S>
      <S title="Security">
        <p>HTTPS, sealed Telegram sessions and broker passwords, hashed passwords and keys, optional two-step sign-in, and staff access that is limited and logged.</p>
      </S>
      <S title="Your rights and deleting your account">
        <p>
          You can ask to see, correct, export or delete your data, or object to how we use it, by emailing {PRIVACY}. To delete your account, email us from
          its address; we disconnect Telegram and your brokers (open trades stay at your broker) and delete your data except what the law requires us to keep.
          You can also complain to your data protection authority. PipStream is for adults only.
        </p>
      </S>
      <S title="Cookies">
        <p>See the <A to="/cookies">Cookie Policy</A>.</p>
      </S>
    </>
  )
}

/* ------------------------------------------------------------------ Risk */

function Risk() {
  return (
    <>
      <RiskBox />
      <L>
        <li><b>Leverage</b> magnifies gains and losses. You can lose your whole deposit quickly, and most retail traders of leveraged products lose money.</li>
        <li><b>Signals</b> come from third parties we don't control or check. They can be wrong, late or dishonest. Past results don't predict future results.</li>
        <li><b>Automation</b> can misread a post, miss or duplicate a trade, or fill at a different price. Slippage, rejected orders, broker outages and connection failures happen.</li>
        <li><b>Stop losses</b> are not guaranteed: prices can gap past them.</li>
        <li><b>Test first</b> on Practice or a demo account. Demo results are not live results.</li>
        <li><b>Regulation:</b> PipStream is software in a trial stage, not licensed by any financial regulator. This disclosure explains risks; it does not replace any authorisation that may be required.</li>
      </L>
      <p>You decide which channels to follow, what to risk and whether to trade live. Only trade money you can afford to lose.</p>
    </>
  )
}

/* ------------------------------------------------------------------ Cookies */

function Cookies() {
  return (
    <>
      <p>PipStream only uses cookies and browser storage it needs to work. There are no advertising or third-party analytics tools.</p>
      <S title="Necessary (always on)">
        <L>
          <li>Session, remember-me and XSRF-TOKEN cookies: keep you signed in and protect forms.</li>
          <li>Browser storage for your choices: cookie choice (ps.consent), theme, price currency and hidden notices.</li>
          <li>The installable app caches its own files.</li>
        </L>
      </S>
      <S title="Visit counting">
        <p>We count website visits on our own server to operate PipStream. It uses no third-party script; a note for the current tab (ps_visit_sent) avoids counting a page twice.</p>
      </S>
      <S title="Optional analytics and marketing">
        <p>Off and unused today. If we add any, they won't load unless you allow them.</p>
      </S>
      <S title="Your choice">
        <p>Change or withdraw your choice any time: <CookiePreferencesLink className="font-semibold text-brand" />. We record each choice with this policy's version and the time.</p>
      </S>
    </>
  )
}

/* ------------------------------------------------------------------ Founding Member Offer */

function Founding() {
  return (
    <>
      <p>Adds to the <A to="/terms">Terms</A>.</p>
      <L>
        <li><b>Who:</b> the first 10 customer accounts, in sign-up order (staff excluded). Recorded by our system; can't be bought or transferred. Numbers #1 to #10 show once all places are taken.</li>
        <li><b>What:</b> paid-plan features (today: live copying, up to 5 live and 3 demo broker accounts) at no cost, with no expiry. Add-ons that rely on a paid third-party service, such as hosted MetaTrader, may cost extra; we'll say so first.</li>
        <li><b>“Lifetime”</b> means for as long as PipStream runs the service. If we shut it down we'll give at least 60 days' notice by email and a way to export your history.</li>
        <li><b>Ends</b> only if you close your account or we close it for serious or repeated breaches of the Terms. It never depends on trading, feedback or reviews.</li>
        <li>It's about price only; the <A to="/risk-disclosure">Risk Disclosure</A> still applies.</li>
      </L>
    </>
  )
}
