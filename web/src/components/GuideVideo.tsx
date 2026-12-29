import clsx from 'clsx'
import { Check, CheckCircle2, ChevronLeft, ChevronRight, Loader2, Pause, Play, RotateCcw, Send, ShieldCheck } from 'lucide-react'
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Mark } from './ui'

/*
 * The self-onboarding "video": a short, narrated walkthrough drawn in code (not a video file), so it
 * matches the app, follows light/dark mode, weighs a few KB and stays in step with the real screens.
 * Sign up → Telegram → channels → MetaTrader → copy settings → test signal → test management → done.
 */

type Scene = { id: string; title: string; caption: string; ms: number; Screen: (p: { t: number }) => ReactNode }

/* ------------------------------------------------------------------ timing helpers */

/** Has the scene clock passed `ms`? */
const on = (t: number, ms: number) => t >= ms
/** Typed-out text: `cps` characters a second from `start`. */
function typed(text: string, t: number, start: number, cps = 22) {
  if (t < start) return ''
  return text.slice(0, Math.floor(((t - start) / 1000) * cps))
}
/** A tap: true for a moment at `ms`. */
const tap = (t: number, ms: number) => t >= ms && t < ms + 380

/* ------------------------------------------------------------------ phone pieces */

function Phone({ children, tg }: { children: ReactNode; tg?: string }) {
  return (
    <div className="relative mx-auto h-[468px] w-[246px] shrink-0 rounded-[38px] border-[7px] border-[#0b1220] bg-bg shadow-[0_30px_70px_-25px_rgb(0_0_0/0.6)]  ring-1 ring-line">
      <span aria-hidden className="absolute top-1.5 left-1/2 z-10 h-4 w-20 -translate-x-1/2 rounded-full bg-[#0b1220]" />
      <div className="flex h-full flex-col overflow-hidden rounded-[31px]">
        {tg ? (
          <div className="flex items-center gap-2 bg-tg px-3 pt-7 pb-2 text-white">
            <ChevronLeft className="size-4" />
            <span className="grid size-7 place-items-center rounded-full bg-white/25 text-[10px] font-bold">{tg.slice(0, 2).toUpperCase()}</span>
            <span className="text-[12px] leading-tight font-semibold">{tg}<span className="block text-[9px] font-normal opacity-80">private channel · you are the owner</span></span>
          </div>
        ) : (
          <div className="flex items-center gap-1.5 px-4 pt-7 pb-1">
            <Mark size={16} />
            <span className="text-[11px] font-bold">PipStream</span>
          </div>
        )}
        <div className="relative flex flex-1 flex-col px-3.5 pb-3 text-[11px] leading-snug">{children}</div>
      </div>
    </div>
  )
}

function H({ children, sub }: { children: ReactNode; sub?: ReactNode }) {
  return (
    <div className="mt-2 mb-3">
      <p className="text-[17px] leading-tight font-bold tracking-tight">{children}</p>
      {sub && <p className="mt-1 text-[10.5px] text-ink-2">{sub}</p>}
    </div>
  )
}

function Input({ label, value, caret, mono }: { label: string; value: string; caret?: boolean; mono?: boolean }) {
  return (
    <div className="mb-2">
      <span className="mb-0.5 block text-[10px] font-medium text-ink-2">{label}</span>
      <span className={clsx('flex h-8 items-center rounded-xl border bg-surface px-2.5 text-[11.5px]', caret ? 'border-brand ring-2 ring-brand/15' : 'border-line', mono && 'font-mono')}>
        {value}
        {caret && <span className="anim-blink ml-px h-3.5 w-px bg-brand" />}
      </span>
    </div>
  )
}

function Btn({ children, pressed, done, className }: { children: ReactNode; pressed?: boolean; done?: boolean; className?: string }) {
  return (
    <span
      className={clsx(
        'flex h-9 items-center justify-center gap-1.5 rounded-xl text-[12px] font-semibold transition duration-200',
        done ? 'bg-up text-white' : 'bg-brand text-brand-ink',
        pressed && 'scale-95 ring-4 ring-brand/30',
        className,
      )}
    >
      {children}
    </span>
  )
}

function Switch({ on: isOn, pressed }: { on: boolean; pressed?: boolean }) {
  return (
    <span className={clsx('relative h-4.5 w-8 shrink-0 rounded-full transition', isOn ? 'bg-up' : 'bg-line', pressed && 'ring-4 ring-brand/30')}>
      <span className={clsx('absolute top-0.5 size-3.5 rounded-full bg-white shadow transition-all', isOn ? 'left-4' : 'left-0.5')} />
    </span>
  )
}

/** A PipStream alert sliding in. */
function Alert({ show, tone = 'up', title, children }: { show: boolean; tone?: 'up' | 'brand' | 'warn'; title: string; children?: ReactNode }) {
  return (
    <div
      className={clsx(
        'rounded-xl border bg-surface p-2 shadow-card transition-all duration-500',
        tone === 'up' && 'border-up/40', tone === 'brand' && 'border-brand/40', tone === 'warn' && 'border-warn/40',
        show ? 'translate-y-0 opacity-100' : 'pointer-events-none h-0 -translate-y-2 overflow-hidden border-0 p-0 opacity-0',
      )}
    >
      <p className="flex items-center gap-1.5 text-[10.5px] font-bold">
        <Mark size={13} /> <span className={clsx(tone === 'up' && 'text-up', tone === 'brand' && 'text-brand', tone === 'warn' && 'text-warn')}>{title}</span>
      </p>
      {children && <div className="mt-1 text-[10px] text-ink-2">{children}</div>}
    </div>
  )
}

/** A post in the Telegram channel. */
function Post({ text, show, time, typing }: { text: string; show: boolean; time: string; typing?: boolean }) {
  if (!show) return null
  return (
    <div className="anim-rise ml-auto max-w-[88%] rounded-2xl rounded-br-md bg-tg/15 px-2.5 py-1.5 font-mono text-[10.5px] whitespace-pre-wrap">
      {text}
      {typing ? <span className="anim-blink ml-px inline-block h-3 w-px translate-y-0.5 bg-tg" /> : <span className="mt-0.5 block text-right font-sans text-[8.5px] text-ink-3">{time} ✓✓</span>}
    </div>
  )
}

/* ------------------------------------------------------------------ the scenes */

function SignUp({ t }: { t: number }) {
  const email = typed('you@example.com', t, 400, 16)
  const pass = '•'.repeat(Math.min(10, Math.max(0, Math.floor((t - 1700) / 90))))
  return (
    <>
      <H sub="You start on practice money.">Create your account</H>
      <Input label="Email" value={email} caret={t > 300 && t < 1600} />
      <Input label="Password" value={pass} caret={t >= 1600 && t < 2800} />
      <span className="mt-1 mb-4 flex items-start gap-1.5 text-[9.5px] text-ink-2">
        <span className={clsx('mt-px grid size-3.5 shrink-0 place-items-center rounded border', on(t, 3200) ? 'border-brand bg-brand text-white' : 'border-line bg-surface')}>
          {on(t, 3200) && <Check className="size-2.5" strokeWidth={3} />}
        </span>
        I'm 18+ and accept the Terms and Risk Disclosure.
      </span>
      <Btn pressed={tap(t, 4000)} done={on(t, 4400)}>{on(t, 4400) ? <><Check className="size-3.5" /> Account created</> : 'Create account'}</Btn>
      <div className="mt-auto">
        <Alert show={on(t, 4700)} tone="brand" title="Practice account ready">$10,000 of practice money. Nothing real is traded.</Alert>
      </div>
    </>
  )
}

function Telegram({ t }: { t: number }) {
  if (t < 2900) {
    return (
      <>
        <H sub="Use the number of the Telegram account that is in your signal channels.">Connect your Telegram</H>
        <Input label="Phone number" value={typed('+44 7700 900 123', t, 300, 12)} caret={t < 2000} />
        <Btn className="mt-2 bg-tg" pressed={tap(t, 2300)}>Send me a code</Btn>
        <p className="mt-3 text-center text-[10px] text-ink-3">or scan a QR code instead</p>
      </>
    )
  }
  const digits = Math.min(5, Math.max(0, Math.floor((t - 3300) / 280)))
  const linked = on(t, 5200)
  return (
    <>
      <H sub="Telegram sent a login code to your Telegram app.">Check your Telegram app</H>
      <div className="mb-4 flex justify-between gap-1.5">
        {'48291'.split('').map((d, i) => (
          <span key={i} className={clsx('grid h-10 flex-1 place-items-center rounded-xl border text-[16px] font-bold', i < digits ? 'border-brand bg-brand-soft' : 'border-line bg-surface', linked && 'border-up bg-up-soft text-up')}>
            {i < digits ? d : ''}
          </span>
        ))}
      </div>
      {linked && (
        <div className="anim-pop mt-2 flex flex-col items-center text-center">
          <span className="grid size-12 place-items-center rounded-full bg-up text-white"><Check className="size-6" strokeWidth={3} /></span>
          <p className="mt-2 text-[14px] font-bold">Telegram connected</p>
          <p className="text-[10px] text-ink-2">Read-only. PipStream only reads the chats you pick.</p>
        </div>
      )}
    </>
  )
}

function Channels({ t }: { t: number }) {
  const rows: [string, string, number | null][] = [
    ['Gold Hunter VIP', 'channel · 18.2k', 1400],
    ['FX Signal Desk', 'channel · 6.1k', null],
    ['My Test Channel', 'private · only you', 2800],
    ['Family', 'group', null],
  ]
  return (
    <>
      <H sub="These are the channels and groups on your Telegram.">Which chats should we copy?</H>
      <ul className="space-y-1.5">
        {rows.map(([name, sub, at]) => {
          const picked = at != null && on(t, at)
          return (
            <li key={name} className={clsx('flex items-center gap-2 rounded-xl border-2 p-1.5 transition', picked ? 'border-brand bg-brand-soft' : 'border-transparent bg-surface', at != null && tap(t, at) && 'scale-[.97]')}>
              <span className="grid size-7 shrink-0 place-items-center rounded-full bg-surface-2 text-[9px] font-bold text-ink-2">{name.split(' ').map((w) => w[0]).join('').slice(0, 2)}</span>
              <span className="min-w-0 flex-1">
                <span className="block truncate font-semibold">{name}</span>
                <span className={clsx('block text-[9.5px]', name === 'My Test Channel' ? 'font-semibold text-gold-ink' : 'text-ink-3')}>{sub}</span>
              </span>
              <span className={clsx('grid size-4 place-items-center rounded-full border', picked ? 'border-brand bg-brand text-white' : 'border-line')}>{picked && <Check className="size-2.5" strokeWidth={3} />}</span>
            </li>
          )
        })}
      </ul>
      <div className="mt-auto">
        <Btn pressed={tap(t, 4600)} done={on(t, 5000)}>{on(t, 5000) ? <><Check className="size-3.5" /> Watching 2 chats</> : 'Copy 2 chats'}</Btn>
      </div>
    </>
  )
}

function Broker({ t }: { t: number }) {
  const mt5 = on(t, 700)
  const got = on(t, 1900)
  const lines: [string, number][] = [
    ['PipStream EA 1.17 installed', 3600],
    ['Allowed in MetaTrader 5', 4300],
    ['MetaTrader reopened with PipStream on a chart', 5000],
  ]
  const connected = on(t, 6000)
  return (
    <>
      <H sub="Brokers → Connect MetaTrader. One command, about a minute.">Connect MetaTrader</H>
      <div className="mb-2 grid grid-cols-2 gap-1 rounded-lg bg-surface-2 p-0.5 text-center text-[10px] font-semibold">
        <span className="py-1 text-ink-3">MetaTrader 4</span>
        <span className={clsx('rounded-md py-1 transition', mt5 ? 'bg-surface shadow-card' : 'text-ink-3', tap(t, 700) && 'scale-95')}>MetaTrader 5</span>
      </div>
      <Btn pressed={tap(t, 1500)}>{got ? <><Check className="size-3.5" /> Copied</> : 'Get my setup command'}</Btn>
      {got && (
        <div className="anim-rise mt-2 rounded-xl bg-[#0b1220] p-2 font-mono text-[9px] leading-relaxed text-[#d7e0f2]">
          <p><span className="text-[#2fd296]">&gt;</span> {typed('irm pips.stream/ea/install… | iex', t, 2300, 18)}</p>
          {lines.map(([l, at]) => on(t, at) && <p key={l} className="anim-rise text-white/70">✓ {l}</p>)}
        </div>
      )}
      <div className={clsx('mt-auto rounded-xl border p-2 transition', connected ? 'border-up/40 bg-up-soft' : 'border-line bg-surface-2')}>
        {connected ? (
          <p className="anim-rise flex items-start gap-1.5 font-semibold text-up">
            <CheckCircle2 className="mt-px size-3.5 shrink-0" />
            <span>Connected<span className="block text-[9.5px] font-normal text-ink-2">MetaTrader 5 · Demo · 10,000.00 USD</span></span>
          </p>
        ) : (
          <p className="flex items-center gap-1.5 text-[10px] text-ink-2"><Loader2 className="size-3 animate-spin text-brand" /> Waiting for MetaTrader to link…</p>
        )}
      </div>
    </>
  )
}

function Sandbox({ t }: { t: number }) {
  const text = typed('XAUUSD SELL 3772\nSL 3780\nTP 3764 / 3756', t, 500, 20)
  const read = on(t, 3300)
  const rows: [string, string][] = [['Pair', 'XAUUSD'], ['Direction', 'SELL'], ['Entry', '3772'], ['Stop loss', '3780'], ['Take profits', '3764 / 3756']]
  return (
    <>
      <div className="mt-2 mb-2 flex items-center justify-between">
        <p className="text-[17px] font-bold tracking-tight">Sandbox</p>
        <span className="rounded-full bg-up-soft px-2 py-0.5 text-[9px] font-semibold text-up">No real money</span>
      </div>
      <p className="mb-1.5 text-[10px] text-ink-2">Paste a post from any channel.</p>
      <div className={clsx('mb-2 h-[62px] rounded-xl border bg-bg p-2 font-mono text-[10px] whitespace-pre-wrap', read ? 'border-line' : 'border-brand')}>{text}</div>
      <Btn pressed={tap(t, 2900)}>Read this signal</Btn>
      {read && (
        <div className="anim-rise mt-2 rounded-xl bg-up-soft p-2">
          <p className="flex items-center gap-1 text-[10.5px] font-semibold text-up"><CheckCircle2 className="size-3" /> PipStream reads this as</p>
          <p className="mt-0.5 text-[11.5px] font-bold">Sell gold at 3772</p>
          <dl className="mt-1 grid grid-cols-[auto_1fr] gap-x-3 text-[9.5px]">
            {rows.map(([k, v], i) => on(t, 3600 + i * 180) && [<dt key={k} className="text-ink-3">{k}</dt>, <dd key={k + 'v'} className="font-semibold">{v}</dd>])}
          </dl>
          {on(t, 4900) && <p className="anim-rise mt-1.5 flex items-center gap-1 text-[9.5px] text-ink-3"><ShieldCheck className="size-3" /> Nothing was traded</p>}
        </div>
      )}
    </>
  )
}

function Settings({ t }: { t: number }) {
  const fixed = on(t, 1300)
  const more = on(t, 4300)
  const nowOn = on(t, 5200)
  const saved = on(t, 6900)
  const Row = ({ title, isOn, at }: { title: string; isOn: boolean; at?: number }) => (
    <div className="flex items-center gap-2 py-0.5">
      <span className="flex-1 font-semibold">{title}</span>
      <Switch on={isOn} pressed={at != null && tap(t, at)} />
    </div>
  )
  return (
    <>
      <div className="mt-1 mb-1.5 flex items-center gap-2">
        <span className="grid size-6 place-items-center rounded-full bg-gold-soft text-[9px] font-bold text-gold-ink">GH</span>
        <span className="text-[13px] font-bold">Gold Hunter VIP</span>
      </div>
      <p className="mb-1 text-[9.5px] font-semibold text-ink-3">Send trades to</p>
      <div className="mb-1.5 flex gap-1">
        <span className="rounded-full border-2 border-line px-2 py-0.5 text-[9.5px] font-semibold">Practice</span>
        <span className={clsx('rounded-full border-2 px-2 py-0.5 text-[9.5px] font-semibold transition', on(t, 400) ? 'border-brand bg-brand-soft text-brand' : 'border-line', tap(t, 400) && 'scale-95')}>
          MT5 <span className="text-ink-3">Demo</span>
        </span>
      </div>
      <p className="mb-1 text-[9.5px] font-semibold text-ink-3">Trade size</p>
      <div className="mb-1 grid grid-cols-2 gap-1 text-center text-[9px] font-semibold">
        {['A % of my balance', 'Same lots every time'].map((s, i) => (
          <span key={s} className={clsx('rounded-lg border-2 py-1 transition', (i === 1) === fixed ? 'border-brand bg-brand-soft text-brand' : 'border-line', i === 1 && tap(t, 1300) && 'scale-95')}>{s}</span>
        ))}
      </div>
      {fixed && (
        <span className="anim-rise mb-1.5 flex items-center gap-1.5">
          <span className={clsx('flex h-6 flex-1 items-center rounded-lg border bg-surface px-2 font-mono', t < 2600 ? 'border-brand' : 'border-line')}>{typed('0.03', t, 1700, 5) || ' '}</span>
          <span className="text-ink-3">lots for each signal</span>
        </span>
      )}
      <p className="mb-0.5 text-[9.5px] font-semibold text-ink-3">Stop loss and take profit</p>
      <div className="mb-1.5 rounded-xl bg-surface-2 px-2 py-1 text-[10px]">
        <Row title="Only copy signals with a stop loss" isOn />
        <Row title="Protect profit after the first target" isOn={on(t, 3000)} at={3000} />
      </div>
      <p className={clsx('flex items-center justify-between rounded-xl bg-surface-2 px-2 py-1 text-[10px] font-semibold', tap(t, 4300) && 'ring-4 ring-brand/30')}>
        More options <span className="text-ink-3">{more ? '▴' : '▾'}</span>
      </p>
      {more && (
        <div className="anim-rise mt-1 rounded-xl bg-surface-2 px-2 py-1 text-[10px]">
          <Row title={'Trade right away on "BUY NOW"'} isOn={nowOn} at={5200} />
          {nowOn && <p className="anim-rise text-[9px] text-ink-3">Safety stop loss <b className="text-ink">100 pips</b> · Profit to keep <b className="text-ink">10 pips</b></p>}
        </div>
      )}
      <div className="mt-auto">
        <Btn pressed={tap(t, 6500)} done={saved}>{saved ? <><Check className="size-3.5" /> Saved</> : 'Save'}</Btn>
      </div>
    </>
  )
}

const SIGNAL = 'XAUUSD BUY 3758\nSL 3751.5\nTP1 3761.5\nTP2 3765.5\nTP3 open'

function TestSignal({ t }: { t: number }) {
  const text = typed(SIGNAL, t, 300, 20)
  const sent = on(t, 2800)
  return (
    <>
      <p className="my-2 text-center"><span className="rounded-full bg-surface-2 px-2 py-0.5 text-[9px] text-ink-3">Today</span></p>
      <div className="flex flex-col gap-2">
        <Post text={sent ? SIGNAL : text} show={t > 300} typing={!sent} time="16:41" />
        <Alert show={on(t, 3700)} title="Copied in 0.4 s · BUY XAUUSD">
          <ul className="mt-1 space-y-0.5 font-mono text-[9.5px]">
            <li>0.01 @ 3758.6 · TP 3761.5</li>
            <li>0.01 @ 3758.6 · TP 3765.5</li>
            <li>0.01 @ 3758.6 · no TP, rides on</li>
          </ul>
          <span className="mt-1 block">All with SL 3751.5 on your MT5 demo.</span>
        </Alert>
        {on(t, 5600) && (
          <p className="anim-rise flex items-center gap-1 rounded-lg bg-up-soft px-2 py-1 text-[9.5px] font-semibold text-up">
            <CheckCircle2 className="size-3" /> 3 trades open in MetaTrader
          </p>
        )}
      </div>
      <TgComposer active={!sent} />
    </>
  )
}

function TestManage({ t }: { t: number }) {
  return (
    <>
      <div className="mt-1 flex flex-col gap-1">
        <Alert show={on(t, 300)} title="TP1 reached · +2.90 USD" />
        <Alert show={on(t, 1500)} tone="brand" title="Profit protected">Other 2: stop loss at entry + 10 pips.</Alert>
        <Post text="XAUUSD BUY NOW" show={on(t, 3000)} time="16:44" />
        <Alert show={on(t, 3800)} tone="warn" title="Bought 3 × 0.01 now">100 pip safety stop loss for now.</Alert>
        <Post text={'SL 3750.5\nTP1 3762.5\nTP2 3766.5'} show={on(t, 5600)} time="16:44" />
        <Alert show={on(t, 6500)} title="Levels set on the same 3 trades">Nothing new opened.</Alert>
      </div>
    </>
  )
}

function TgComposer({ active }: { active?: boolean }) {
  return (
    <div className="mt-auto flex items-center gap-1.5 pt-2">
      <span className="flex h-7 flex-1 items-center rounded-full border border-line bg-surface px-2.5 text-[10px] text-ink-3">Broadcast</span>
      <span className={clsx('grid size-7 place-items-center rounded-full text-white transition', active ? 'bg-tg' : 'bg-tg/50')}><Send className="size-3.5" /></span>
    </div>
  )
}

function Logs({ t }: { t: number }) {
  const closed = on(t, 1100)
  const history = on(t, 4400)
  if (history) {
    const pages: [string, string][] = [
      ['Posts not copied', 'What we left alone, and why'],
      ['All signals', 'Every signal and what happened to it'],
      ['All trades', 'Entry, exit and profit for each trade'],
      ['Trades by signal', 'Which trades came from which signal'],
      ['Search and download', 'Filter by date or market, save a file'],
    ]
    return (
      <>
        <H sub="Settings → History">History</H>
        <ul className="divide-y divide-line rounded-xl border border-line bg-surface px-2">
          {pages.map(([p, s], i) => (
            <li key={p} className={clsx('flex items-center gap-2 py-1.5 transition duration-300', on(t, 4500 + i * 150) ? 'opacity-100' : 'opacity-0', p === 'All trades' && on(t, 5900) && '-mx-2 rounded-lg bg-brand-soft px-2')}>
              <span className="min-w-0 flex-1"><span className="block font-semibold">{p}</span><span className="block truncate text-[9px] text-ink-3">{s}</span></span>
              <ChevronRight className="size-3 text-ink-3" />
            </li>
          ))}
        </ul>
      </>
    )
  }
  const rows: [string, string, string, string][] = closed
    ? [['BUY 0.01', '3758.6 → 3761.5', 'TP', '+2.90'], ['BUY 0.01', '3758.6 → 3759.6', 'SL', '+1.00'], ['SELL 0.02', '3772.0 → 3780.0', 'SL', '-16.00'], ['BUY 0.01', '3755.1 → 3757.4', 'By hand', '+2.30']]
    : [['BUY 0.01', '@ 3758.6 · SL 3759.6', '', '+1.42'], ['BUY 0.01', '@ 3760.2 · SL 3750.5', '', '+0.84']]
  return (
    <>
      <H>Trades</H>
      <div className="mb-2 grid grid-cols-3 gap-0.5 rounded-lg bg-surface-2 p-0.5 text-center text-[10px] font-semibold">
        {['Open', 'Closed', 'Failed'].map((x) => (
          <span key={x} className={clsx('rounded-md py-1 transition', (x === 'Closed') === closed ? 'bg-surface shadow-card' : 'text-ink-3', x === 'Closed' && tap(t, 1100) && 'scale-95')}>{x}</span>
        ))}
      </div>
      <ul key={String(closed)} className="anim-rise divide-y divide-line rounded-xl border border-line bg-surface px-2">
        {rows.map(([a, b, c, d], i) => (
          <li key={i} className="flex items-center gap-2 py-1.5">
            <span className="min-w-0 flex-1">
              <span className="block font-semibold">XAUUSD <span className={a.startsWith('BUY') ? 'text-up' : 'text-down'}>{a}</span></span>
              <span className="block text-[9px] text-ink-3">{b}{c && <> · <b className="text-ink-2">{c}</b></>}</span>
            </span>
            <span className={clsx('font-bold tabular-nums', d.startsWith('-') ? 'text-down' : 'text-up')}>{d}</span>
          </li>
        ))}
      </ul>
      {closed && on(t, 2400) && <p className="anim-rise mt-2 text-[9.5px] text-ink-3">Closed by TP, stop loss or by hand in MetaTrader: every one shows its profit.</p>}
    </>
  )
}

function Done({ t }: { t: number }) {
  const ask = on(t, 2600) && !on(t, 5200)
  const live = on(t, 5200)
  return (
    <>
      <div className="mt-2 grid grid-cols-2 gap-0.5 rounded-xl bg-surface-2 p-0.5 text-center text-[10px] font-semibold">
        <span className={clsx('rounded-lg py-1', !live ? 'bg-surface shadow-card' : 'text-ink-3')}>Practice<span className="block text-[8.5px] font-normal text-ink-3">Pretend money</span></span>
        <span className={clsx('rounded-lg py-1 transition', live ? 'bg-surface text-up shadow-card' : 'text-ink-3', tap(t, 2200) && 'scale-95 ring-4 ring-brand/30')}>Live<span className="block text-[8.5px] font-normal text-ink-3">Your MetaTrader</span></span>
      </div>
      <div className="mt-2 grid grid-cols-2 gap-1.5">
        {[['Balance', live ? '1,250.00' : '10,000.00'], ['Open trades', live ? '0' : '2'], ['Open profit', live ? '0.00' : '+2.26'], ['Closed today', live ? '0.00' : '+6.20']].map(([l, v], i) => (
          <span key={l} className={clsx('rounded-xl border border-line bg-surface p-1.5 transition duration-500', on(t, 300 + i * 200) ? 'opacity-100' : 'opacity-0')}>
            <span className="block text-[8.5px] text-ink-3">{l}</span>
            <span className={clsx('block text-[12px] font-bold', v.startsWith('+') && 'text-up')}>{v}</span>
          </span>
        ))}
      </div>
      {ask && (
        <div className="anim-rise absolute inset-x-2 bottom-3 rounded-2xl border border-line bg-surface p-3 shadow-card">
          <p className="text-[12px] font-bold">Trade with real money?</p>
          <p className="mt-1 text-[9.5px] text-ink-2">Every new signal will open a real trade. You can lose money.</p>
          <Btn className="mt-2" pressed={tap(t, 4800)}>Yes, trade with real money</Btn>
          <p className="mt-1 text-center text-[10px] font-semibold text-ink-3">Not now</p>
        </div>
      )}
      {live && (
        <div className="anim-rise mt-3 flex items-start gap-2 rounded-xl border border-warn/40 bg-warn-soft p-2">
          <ShieldCheck className="size-4 shrink-0 text-warn" />
          <span className="text-[10px] text-ink-2"><b className="text-warn">Live.</b> Only switch when your tests behave. Pause or go back to Practice any time from Home.</span>
        </div>
      )}
    </>
  )
}

export const SCENES: Scene[] = [
  { id: 'signup', title: 'Create your account', ms: 6200, Screen: SignUp, caption: 'Sign up with your email. You start on practice money, so nothing real is at risk while you learn.' },
  { id: 'telegram', title: 'Connect Telegram', ms: 7000, Screen: Telegram, caption: 'Use the Telegram account that is in your signal channels and type the code Telegram sends you, or scan the QR. PipStream only reads the chats you pick and never posts.' },
  { id: 'channels', title: 'Pick your channels', ms: 6600, Screen: Channels, caption: 'Tick the channels that post signals. Tip: make a private Telegram channel of your own and tick it too. That is where you post test signals safely.' },
  { id: 'broker', title: 'Connect MetaTrader', ms: 7600, Screen: Broker, caption: 'Brokers → Connect MetaTrader. Pick MetaTrader 4 or 5, copy the one-line setup and paste it in PowerShell (Windows) or Terminal (Mac). It installs the PipStream EA 1.17 and links it. Start with a demo account.' },
  { id: 'sandbox', title: 'Try a signal in the Sandbox', ms: 6800, Screen: Sandbox, caption: 'Settings → Sandbox. Paste any post from your channel and tap Read this signal to see exactly how PipStream understands it. Nothing is traded.' },
  { id: 'settings', title: 'Set your copy settings', ms: 8400, Screen: Settings, caption: 'Tap your channel. Send trades to your MT5 demo, choose the same lot size every time (0.03), keep Only copy signals with a stop loss on and turn on Protect profit after the first target. In More options, Trade right away on "BUY NOW" enters at once with a 100 pip safety stop.' },
  { id: 'test', title: 'Post a test signal', ms: 7600, Screen: TestSignal, caption: 'In your private channel, post a signal with a stop loss, two targets and "TP3 open". Within a second, three 0.01 trades open in MetaTrader, all with the stop loss.' },
  { id: 'manage', title: 'Watch it manage the trades', ms: 8400, Screen: TestManage, caption: 'When TP1 is hit, the stop loss on the rest moves past your entry. "BUY NOW" enters at once with the safety stop, and the follow-up post sets the real levels on the same trades.' },
  { id: 'logs', title: 'Check your trades and logs', ms: 7800, Screen: Logs, caption: 'Trades shows what is open, closed and failed, with the profit of every closed trade. Settings → History has every signal, every trade and the posts that were not copied, and why.' },
  { id: 'done', title: 'Go live when ready', ms: 7400, Screen: Done, caption: 'Home shows your balance and profit. When your tests behave, tap Live and confirm: every channel moves to your MetaTrader account. Switch back to Practice any time.' },
]

export const GUIDE_LENGTH = SCENES.reduce((a, s) => a + s.ms, 0)
const STARTS = SCENES.map((_, i) => SCENES.slice(0, i).reduce((a, s) => a + s.ms, 0))

function clock(ms: number) {
  const s = Math.floor(ms / 1000)
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}

/* ------------------------------------------------------------------ the player */

/**
 * Plays like a video: play/pause, a chapter timeline you can click, replay. Starts by itself when it
 * scrolls into view (unless the device asks for reduced motion).
 */
export function GuideVideo({ cta, className, autoplay = true }: { cta?: { to: string; label: string }; className?: string; autoplay?: boolean }) {
  const [time, setTime] = useState(0)
  const [playing, setPlaying] = useState(false)
  const started = useRef(false)
  const box = useRef<HTMLDivElement>(null)
  const ended = time >= GUIDE_LENGTH

  // Autoplay once, the first time it's on screen.
  useEffect(() => {
    if (!autoplay || !box.current || typeof IntersectionObserver === 'undefined') return
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return
    const io = new IntersectionObserver(([e]) => {
      if (e.isIntersecting && !started.current) {
        started.current = true
        setPlaying(true)
      }
    }, { threshold: 0.5 })
    io.observe(box.current)
    return () => io.disconnect()
  }, [autoplay])

  // The clock.
  useEffect(() => {
    if (!playing) return
    let last = performance.now()
    let raf = requestAnimationFrame(function tick(now) {
      const dt = now - last
      last = now
      setTime((v) => {
        const n = Math.min(GUIDE_LENGTH, v + dt)
        if (n >= GUIDE_LENGTH) setPlaying(false)
        return n
      })
      raf = requestAnimationFrame(tick)
    })
    return () => cancelAnimationFrame(raf)
  }, [playing])

  const toggle = useCallback(() => {
    started.current = true
    if (ended) setTime(0)
    setPlaying((p) => (ended ? true : !p))
  }, [ended])

  const seek = (ms: number) => {
    started.current = true
    setTime(Math.max(0, Math.min(GUIDE_LENGTH - 1, ms)))
  }

  let idx = 0
  STARTS.forEach((s, i) => { if (time >= s) idx = i })
  const scene = SCENES[idx]
  const t = ended ? scene.ms : time - STARTS[idx]
  const Screen = scene.Screen

  return (
    <div
      ref={box}
      className={clsx('overflow-hidden rounded-[28px] border border-line bg-surface shadow-card', className)}
      role="region"
      aria-label="PipStream setup guide video"
      tabIndex={0}
      onKeyDown={(e) => {
        if (e.key === ' ' || e.key === 'k') { e.preventDefault(); toggle() }
        if (e.key === 'ArrowRight') seek(STARTS[Math.min(SCENES.length - 1, idx + 1)])
        if (e.key === 'ArrowLeft') seek(STARTS[Math.max(0, t < 1500 ? idx - 1 : idx)])
      }}
    >
      {/* the picture */}
      <div className="relative grid items-center gap-5 bg-[radial-gradient(120%_90%_at_100%_0%,color-mix(in_oklab,var(--brand)_18%,transparent),transparent),radial-gradient(90%_80%_at_0%_100%,color-mix(in_oklab,var(--accent)_14%,transparent),transparent)] px-5 pt-6 pb-5 md:grid-cols-[1fr_auto] md:gap-8 md:px-10 md:py-8">
        <div className="order-2 min-h-[150px] md:order-1 md:min-h-0" aria-live="polite">
          <p className="text-sm font-semibold tracking-wide text-brand uppercase">Step {idx + 1} of {SCENES.length}</p>
          <h3 key={scene.id} className="anim-rise mt-1 text-[24px] leading-tight font-bold tracking-tight md:text-[32px]">{scene.title}</h3>
          <p key={scene.id + 'c'} className="anim-rise mt-2 max-w-[46ch] text-[15px] leading-relaxed text-ink-2 md:text-[17px]">{scene.caption}</p>
        </div>
        <div className="order-1 md:order-2">
          <Phone tg={scene.id === 'test' || scene.id === 'manage' ? 'My Test Channel' : undefined}>
            <Screen t={t} />
          </Phone>
        </div>

        {/* start / end cover */}
        {(!playing && time === 0) || ended ? (
          <div className="absolute inset-0 z-20 flex flex-col items-center justify-center gap-4 bg-bg/70 p-6 text-center backdrop-blur-sm">
            {ended ? (
              <>
                <p className="text-[22px] font-bold tracking-tight md:text-[28px]">That's the whole setup.</p>
                <div className="flex flex-col gap-2 sm:flex-row">
                  {cta && (
                    <Link to={cta.to} className="inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl bg-brand px-6 font-semibold text-brand-ink shadow-card">
                      {cta.label}
                    </Link>
                  )}
                  <button onClick={toggle} className="inline-flex min-h-12 items-center justify-center gap-2 rounded-2xl border border-line bg-surface px-6 font-semibold">
                    <RotateCcw className="size-4" /> Watch again
                  </button>
                </div>
              </>
            ) : (
              <>
                <button onClick={toggle} aria-label="Play the setup guide" className="anim-pulse grid size-20 place-items-center rounded-full bg-brand text-white shadow-card transition hover:scale-105">
                  <Play className="ml-1 size-9" fill="currentColor" />
                </button>
                <p className="font-semibold">Set up PipStream step by step</p>
                <p className="max-w-[40ch] text-sm text-ink-2">Sign up, connect Telegram and MetaTrader, try the Sandbox, choose your settings, test signals and check your trade logs.</p>
              </>
            )}
          </div>
        ) : null}
      </div>

      {/* controls */}
      <div className="flex items-center gap-3 border-t border-line px-4 py-3">
        <button onClick={toggle} aria-label={playing ? 'Pause' : ended ? 'Replay' : 'Play'} className="grid size-9 shrink-0 place-items-center rounded-full bg-brand-soft text-brand">
          {playing ? <Pause className="size-4" fill="currentColor" /> : ended ? <RotateCcw className="size-4" /> : <Play className="ml-0.5 size-4" fill="currentColor" />}
        </button>
        <div className="flex flex-1 gap-1" role="group" aria-label="Chapters">
          {SCENES.map((s, i) => {
            const fill = i < idx || ended ? 1 : i === idx ? t / s.ms : 0
            return (
              <button
                key={s.id}
                onClick={() => seek(STARTS[i])}
                title={`${i + 1}. ${s.title}`}
                aria-label={`Go to step ${i + 1}: ${s.title}`}
                className="group relative h-6 flex-1"
                style={{ flexGrow: s.ms }}
              >
                <span className="absolute inset-x-0 top-1/2 h-1.5 -translate-y-1/2 overflow-hidden rounded-full bg-line transition-all group-hover:h-2.5">
                  <span className="block h-full bg-brand" style={{ width: `${fill * 100}%` }} />
                </span>
              </button>
            )
          })}
        </div>
        <span className="shrink-0 font-mono text-xs text-ink-3 tabular">{clock(time)} / {clock(GUIDE_LENGTH)}</span>
      </div>
    </div>
  )
}
