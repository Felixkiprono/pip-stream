import { useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { CheckCircle2, Clock, Server } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Page, Section } from '../../components/AppShell'
import { Badge, Button, Card, ErrorNote, Spinner } from '../../components/ui'
import { api, post } from '../../lib/api'

type HostingRequest = {
  id: string; platform: 'mt4' | 'mt5' | 'either' | null; broker: string | null; note: string | null
  status: 'pending' | 'waitlist' | 'contacted' | 'invited' | 'declined' | 'withdrawn'
  terms_version: string; terms_accepted_at: string; created_at: string; updated_at: string
}

const OPEN = ['pending', 'waitlist', 'contacted', 'invited']

const STATUS: Record<HostingRequest['status'], [string, string, 'neutral' | 'up' | 'down' | 'warn' | 'brand']> = {
  pending: ['Received', 'We have your request. Nothing else happens for now.', 'brand'],
  waitlist: ['On the waiting list', "You're on the list. Hosting isn't available yet, and we'll email you before anything changes.", 'brand'],
  contacted: ['We have been in touch', 'Check your email for our message.', 'warn'],
  invited: ['Invited', "Hosting is ready for you. Check your email: you'll read the full terms and confirm again before anything is set up.", 'up'],
  declined: ['Not offered', "We can't offer hosting for this request. You can ask again later.", 'neutral'],
  withdrawn: ['Withdrawn', 'You took your request back. You can ask again at any time.', 'neutral'],
}

/** Shown to the customer and accepted with each request. Bump pipstream.hosting_terms_version when this changes. */
function Terms({ version }: { version: string }) {
  const items: [string, ReactNode][] = [
    ['This is a waiting list, not a service', <>Hosted MetaTrader is <b>not available yet</b>. Joining the list does not reserve a place, start a trial or charge you anything, and we can't promise a date or that it will launch.</>],
    ['What hosting would be', 'We would run a MetaTrader 4 or 5 terminal for you on our servers, logged in to your broker account. PipStream would place your copied trades through it, so your computer could be off.'],
    ['Your MetaTrader login would be held on our servers', <>To do that we would have to keep your MetaTrader account number, server and trading password on our servers, encrypted. Whoever holds that login can trade the account. We suggest a separate account used only for PipStream. <b>We are not asking for your login now</b>, and we will never ask for it by email, Telegram or chat: only inside the PipStream app, once hosting is ready.</>],
    ['You confirm again before anything starts', 'If we offer you hosting, we will send you the full hosting terms and the price first. Nothing is set up until you read them and agree again in the app.'],
    ['Trading risk stays with you', <>Our <Link className="font-semibold text-brand underline" to="/risk-disclosure" target="_blank" rel="noopener">Risk Disclosure</Link> and <Link className="font-semibold text-brand underline" to="/terms" target="_blank" rel="noopener">Terms</Link> apply. Servers, networks and broker connections can fail, and trades can be missed or late. You stay responsible for your account and can stop copying at any time.</>],
    ['What we keep now', 'Your request, your note, and that you accepted these terms: their version, the time and your IP address. You can withdraw your request at any time.'],
  ]
  return (
    <Card className="space-y-3 text-[15px] text-ink-2">
      <ol className="space-y-3">
        {items.map(([title, body], i) => (
          <li key={title} className="flex gap-3">
            <span className="grid size-6 shrink-0 place-items-center rounded-full bg-brand-soft text-xs font-semibold text-brand">{i + 1}</span>
            <span><b className="block text-ink">{title}</b>{body}</span>
          </li>
        ))}
      </ol>
      <p className="text-xs text-ink-3">Hosted MetaTrader waiting list terms, version {version}</p>
    </Card>
  )
}

/** Hosted MetaTrader: a waiting list only. Nothing here connects or hosts an account. */
export default function Hosting() {
  const q = useQuery({ queryKey: ['hosting'], queryFn: () => api<{ terms_version: string; request: HostingRequest | null }>('hosting') })
  const r = q.data?.request
  const open = !!r && OPEN.includes(r.status)
  return (
    <Page title="Hosted MetaTrader" right={<Badge tone="warn">Waiting list</Badge>}>
      <div className="flex items-start gap-3 rounded-2xl border border-brand/30 bg-brand-soft p-4 text-[15px] text-ink-2">
        <Server className="mt-0.5 size-5 shrink-0 text-brand" />
        <p>We're planning to run MetaTrader 4 and 5 for you on our servers, so copying keeps going when your computer is off. <b className="text-ink">It isn't available yet.</b> Join the waiting list and we'll email you if and when it's ready. Until then, the <Link className="font-semibold text-brand underline" to="/app/brokers">free PipStream EA</Link> copies trades into MetaTrader on your own computer or VPS.</p>
      </div>
      {q.isLoading || !q.data ? <Spinner /> : (
        <>
          {r && <Status r={r} />}
          {!open && (
            <>
              <Section title="Waiting list terms"><Terms version={q.data.terms_version} /></Section>
              <RequestForm version={q.data.terms_version} again={!!r} />
            </>
          )}
        </>
      )}
    </Page>
  )
}

function Status({ r }: { r: HostingRequest }) {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(false)
  const [label, text, tone] = STATUS[r.status]
  const open = OPEN.includes(r.status)
  return (
    <Section title="Your request">
      <Card className="space-y-2 text-[15px]">
        <div className="flex flex-wrap items-center gap-2">
          {open ? <Clock className="size-5 text-brand" /> : <CheckCircle2 className="size-5 text-ink-3" />}
          <b>{label}</b><Badge tone={tone}>{new Date(r.created_at).toLocaleDateString()}</Badge>
        </div>
        <p className="text-ink-2">{text}</p>
        <p className="text-sm text-ink-3">
          {r.platform ? (r.platform === 'either' ? 'MetaTrader 4 or 5' : `MetaTrader ${r.platform === 'mt4' ? '4' : '5'}`) : 'MetaTrader'}
          {r.broker ? ` · ${r.broker}` : ''} · terms version {r.terms_version}, accepted {new Date(r.terms_accepted_at).toLocaleString()}
        </p>
        {r.note && <p className="whitespace-pre-wrap rounded-xl bg-surface-2 p-3 text-sm text-ink-2">{r.note}</p>}
        {open && (
          <Button variant="ghost" busy={busy} onClick={async () => {
            if (!window.confirm('Take your request off the waiting list?')) return
            setBusy(true)
            try { await post('hosting/withdraw'); await qc.invalidateQueries({ queryKey: ['hosting'] }) } finally { setBusy(false) }
          }}>Withdraw my request</Button>
        )}
      </Card>
    </Section>
  )
}

function RequestForm({ version, again }: { version: string; again: boolean }) {
  const qc = useQueryClient()
  const [platform, setPlatform] = useState<'mt4' | 'mt5' | 'either'>('mt5')
  const [broker, setBroker] = useState('')
  const [note, setNote] = useState('')
  const [ok, setOk] = useState(false)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  async function submit() {
    setBusy(true)
    setErr('')
    try {
      await post('hosting', { accept_terms: ok, terms_version: version, platform, broker: broker || null, note: note || null })
      await qc.invalidateQueries({ queryKey: ['hosting'] })
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <Section title={again ? 'Ask again' : 'Join the waiting list'}>
      <Card className="space-y-3">
        <div className="grid grid-cols-3 gap-2 rounded-2xl bg-surface-2 p-1" role="radiogroup" aria-label="Platform">
          {([['mt5', 'MetaTrader 5'], ['mt4', 'MetaTrader 4'], ['either', 'Not sure']] as const).map(([v, l]) => (
            <button key={v} type="button" role="radio" aria-checked={platform === v} onClick={() => setPlatform(v)}
              className={clsx('min-h-11 rounded-xl text-sm font-semibold', platform === v ? 'bg-surface text-ink shadow-card' : 'text-ink-3')}>{l}</button>
          ))}
        </div>
        <label className="block text-sm font-semibold text-ink-2">Broker (optional)
          <input className="mt-1 h-11 w-full rounded-xl border border-line bg-bg px-3 text-[15px] font-normal text-ink outline-none focus:border-brand"
            value={broker} onChange={(e) => setBroker(e.target.value)} maxLength={80} placeholder="e.g. Exness, IC Markets" />
        </label>
        <label className="block text-sm font-semibold text-ink-2">Note (optional)
          <textarea rows={3} className="mt-1 w-full rounded-xl border border-line bg-bg p-3 text-[15px] font-normal text-ink outline-none focus:border-brand"
            value={note} onChange={(e) => setNote(e.target.value)} maxLength={2000} placeholder="Anything we should know, e.g. how many accounts. Never write a password here." />
        </label>
        <label className="flex items-start gap-2 text-[15px] text-ink-2">
          <input type="checkbox" className="mt-0.5 size-5 accent-[var(--brand)]" checked={ok} onChange={(e) => setOk(e.target.checked)} />
          <span>I have read the waiting list terms above and accept them. I understand hosted MetaTrader isn't available yet and there is no promised date.</span>
        </label>
        <ErrorNote>{err}</ErrorNote>
        <Button block busy={busy} disabled={!ok} onClick={submit}>Join the waiting list</Button>
      </Card>
    </Section>
  )
}
