import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { CheckCircle2, CircleAlert, FlaskConical, ShieldCheck } from 'lucide-react'
import { Fragment, useEffect, useState, type ReactNode } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Page, Section } from '../../components/AppShell'
import { openFeedback } from '../../components/Feedback'
import { Badge, Button, Card, ErrorNote } from '../../components/ui'
import { api, post } from '../../lib/api'
import { useSession } from '../../lib/session'
import type { Broker, MyChannel } from '../../lib/types'

type Decoded =
  | { status: 'parsed'; line: string; signal: Record<string, any>; confidence: number | null }
  | { status: 'rejected'; reason: string; title?: string; why?: string; tip?: string | null; confidence: number | null }

const EXAMPLES: [string, string][] = [
  ['Gold buy', 'XAUUSD BUY 2348-2350\nSL 2340\nTP 2360 / 2375'],
  ['EURUSD sell limit', 'EURUSD SELL LIMIT 1.0950\nSL 1.0990\nTP1 1.0910\nTP2 1.0870'],
  ['Move SL to entry', 'Move SL to entry on gold'],
  ['Close half', 'Close 50% XAUUSD, take some profit'],
]

/** Sandbox: try how PipStream reads signals, then practice with a channel of your own. Never places a real trade. */
export default function Sandbox() {
  return (
    <Page title="Sandbox" right={<Badge tone="up">No real money</Badge>}>
      <div className="flex items-start gap-3 rounded-2xl border border-brand/30 bg-brand-soft p-4 text-[15px] text-ink-2">
        <FlaskConical className="mt-0.5 size-5 shrink-0 text-brand" />
        <p>Try PipStream safely. Paste a signal to see how it's read, or post signals in a Telegram channel of your own and copy them to a practice or demo account. <b className="text-ink">Nothing on this page places a trade.</b></p>
      </div>
      <TrySignal />
      <OwnChannel />
    </Page>
  )
}

function TrySignal() {
  // opened from the Parsing log: ?text=<the post>&channel=<its channel>
  const [params] = useSearchParams()
  const [text, setText] = useState(params.get('text') || EXAMPLES[0][1])
  const [channel, setChannel] = useState(params.get('channel') ?? '')
  const [res, setRes] = useState<Decoded | null>(null)
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  const chq = useQuery({ queryKey: ['channels'], queryFn: () => api<{ channels: MyChannel[] }>('channels') })
  // a post opened from the Parsing log is read straight away
  useEffect(() => { if (params.get('text')) run() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  async function run() {
    if (!text.trim()) return
    setBusy(true)
    setErr('')
    try {
      setRes(await post<Decoded>('sandbox/decode', { text, channel_id: channel || undefined }))
      try { localStorage.setItem('ps.sandbox.tried', '1') } catch {}
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Section title="1 · Try a signal">
      <Card className="space-y-3">
        <p className="text-sm text-ink-2">Paste a post from any channel, or pick an example.</p>
        <div className="flex flex-wrap gap-2">
          {EXAMPLES.map(([label, t]) => (
            <button key={label} type="button" onClick={() => { setText(t); setRes(null) }}
              className={clsx('rounded-full border px-3 py-1.5 text-sm font-semibold', text === t ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2 hover:bg-surface-2')}>
              {label}
            </button>
          ))}
        </div>
        <textarea className="h-32 w-full resize-y rounded-2xl border border-line bg-bg p-3 font-mono text-sm outline-none focus:border-brand"
          value={text} onChange={(e) => setText(e.target.value)} maxLength={2000} aria-label="Signal text" placeholder="e.g. XAUUSD BUY NOW SL 2340 TP 2360" />
        {!!chq.data?.channels.length && (
          <select className="w-full rounded-xl border border-line bg-bg px-3 py-2 text-sm" value={channel} onChange={(e) => setChannel(e.target.value)} aria-label="Read it as posted in">
            <option value="">Read with standard wording</option>
            {chq.data.channels.map((c) => <option key={c.id} value={c.id}>Read it like {c.title}</option>)}
          </select>
        )}
        <Button block busy={busy} onClick={run} disabled={!text.trim()}>Decode</Button>
        <ErrorNote>{err}</ErrorNote>
        {res && <Result res={res} />}
      </Card>
    </Section>
  )
}

function Result({ res }: { res: Decoded }) {
  const sure = res.confidence != null ? `${Math.round(res.confidence * 100)}% sure` : null
  if (res.status === 'rejected') {
    return (
      <div className="rounded-2xl bg-surface-2 p-4 text-sm">
        <div className="flex items-center gap-2 font-semibold"><CircleAlert className="size-4 text-warn" /> Not copied: {res.title ?? res.reason}</div>
        {res.why && <p className="mt-1 text-ink-2">{res.why}</p>}
        {res.tip && !res.tip.includes('Report') && <p className="mt-1 text-ink-2">{res.tip}</p>}
        <p className="mt-1 text-ink-3">If it is a signal, <button className="font-semibold text-brand" onClick={() => openFeedback({ category: 'signals', kind: 'problem', prompt: 'This post was not read as a signal. Paste it here and tell us what it should do.' })}>tell us</button> and we'll teach PipStream to read it.</p>
      </div>
    )
  }
  const rows = details(res.signal)
  return (
    <div className="rounded-2xl bg-up-soft p-4 text-sm">
      <div className="flex items-center gap-2 font-semibold text-up"><CheckCircle2 className="size-4" /> PipStream reads this as</div>
      <p className="mt-1 text-base font-bold text-ink">{res.line}</p>
      {rows.length > 0 && (
        <dl className="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
          {rows.map(([k, v]) => (
            <Fragment key={k}>
              <dt className="text-ink-3">{k}</dt>
              <dd className="font-semibold tabular">{v}</dd>
            </Fragment>
          ))}
        </dl>
      )}
      <p className="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-ink-3">
        <span className="inline-flex items-center gap-1"><ShieldCheck className="size-4" /> Decoded only, nothing was traded</span>
        {sure && <span>{sure}</span>}
        <button className="font-semibold text-brand" onClick={() => openFeedback({ category: 'signals', kind: 'problem', prompt: 'This post was read wrong. Paste it here and tell us what it should do.' })}>Read wrong?</button>
      </p>
    </div>
  )
}

function details(s: Record<string, any>): [string, string][] {
  if ((s.kind ?? 'open') !== 'open') return []
  const e = s.entry
  const entry = !e || e.type === 'market' ? 'At market price' : e.from != null ? `${e.from} – ${e.to}` : `${e.price}${e.type === 'limit' || e.type === 'stop' ? ` (${e.type} order)` : ''}`
  const out: [string, string | null][] = [
    ['Pair', s.symbol ?? null],
    ['Direction', s.side ? String(s.side).toUpperCase() : null],
    ['Entry', entry],
    ['Stop loss', s.sl ?? (s.sl_pips ? `${s.sl_pips} pips` : null)],
    ['Take profits', s.tps?.length ? s.tps.join(' / ') : null],
  ]
  return out.filter((r): r is [string, string] => r[1] != null && r[1] !== '').map(([k, v]) => [k, String(v)])
}

function OwnChannel() {
  const { user } = useSession()
  const ob = user?.onboarding
  const bq = useQuery({ queryKey: ['brokers'], queryFn: () => api<{ brokers: Broker[] }>('brokers') })
  const brokers = bq.data?.brokers ?? []
  const demo = brokers.find((b) => b.connector !== 'paper' && b.money?.kind === 'demo')
  const practice = brokers.find((b) => b.connector === 'paper')
  const tg = !!ob?.steps.telegram
  const following = (ob?.channels ?? 0) > 0

  return (
    <Section title="2 · Practice with your own channel">
      <Card>
        <ol className="space-y-4">
          <Item n={1} done={false} title="Create a Telegram channel of your own">
            In Telegram tap <b>New Channel</b>, name it something like <i>My test signals</i> and keep it private. Only you will post there.
          </Item>
          <Item n={2} done={tg && following} title="Follow it in PipStream"
            action={!tg ? <Go to="/start/telegram">Link Telegram</Go> : <Go to="/app/channels">Channels</Go>}>
            {!tg ? 'Link your Telegram first, then pick your new channel from the list.' : following ? `You follow ${ob!.channels} channel${ob!.channels === 1 ? '' : 's'}. Make sure your test channel is one of them.` : 'Open Channels and add your new channel.'}
          </Item>
          <Item n={3} done={!!demo || !!practice} title="Copy to Practice or a MetaTrader demo"
            action={<Go to="/app/brokers">Brokers</Go>}>
            {demo ? <><b>{demo.label}</b> (demo) is connected. </> : practice ? <>Your <b>Practice</b> account is ready (pretend money, no broker needed). </> : null}
            {!demo && <>For the real feel, add a free MT4 or MT5 <b>demo</b> account from your broker.</>}
          </Item>
          <Item n={4} done={false} title="Post a signal and watch what happens"
            action={<Go to="/app/activity">Activity</Go>}>
            Post one of the examples above in your channel. Within seconds it shows in <b>Activity</b> with how it was read and what was placed on your practice or demo account.
          </Item>
        </ol>
        {ob?.real_broker && (
          <p className="mt-4 flex items-start gap-2 rounded-2xl bg-warn-soft p-3 text-sm text-warn">
            <CircleAlert className="mt-0.5 size-4 shrink-0" />
            <span>You have a real-money account connected. Set your test channel to copy to Practice or a demo account: <b>Channels → your channel → Copy settings</b>.</span>
          </p>
        )}
      </Card>
    </Section>
  )
}

function Item({ n, done, title, action, children }: { n: number; done: boolean; title: string; action?: ReactNode; children: ReactNode }) {
  return (
    <li className="flex items-start gap-3">
      <span className={clsx('grid size-7 shrink-0 place-items-center rounded-full text-sm font-bold', done ? 'bg-up text-white' : 'bg-surface-2 text-ink-2')}>
        {done ? <CheckCircle2 className="size-4" /> : n}
      </span>
      <div className="min-w-0 flex-1">
        <div className="font-semibold">{title}</div>
        <p className="mt-0.5 text-sm text-ink-2">{children}</p>
      </div>
      {action}
    </li>
  )
}

function Go({ to, children }: { to: string; children: ReactNode }) {
  return <Link to={to} className="shrink-0 rounded-xl bg-brand-soft px-3 py-1.5 text-sm font-semibold text-brand">{children}</Link>
}
