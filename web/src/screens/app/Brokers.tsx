import { useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { AlertTriangle, CheckCircle2, Cpu, FlaskConical, KeyRound, Loader2, Plus, Wallet, X } from 'lucide-react'
import { useEffect, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router'
import { useSession } from '../../lib/session'
import { Page } from '../../components/AppShell'
import { openFeedback } from '../../components/Feedback'
import { BrokerTest } from '../../components/BrokerTest'
import { ModeSwitch } from '../../components/TradingSwitch'
import { RouteChannels } from '../../components/RouteChannels'
import { EaPair } from '../../components/EaPair'
import { EaSetup } from '../../components/EaSetup'
import { Badge, Button, Card, ErrorNote, Spinner } from '../../components/ui'
import { api, ApiError, del, post } from '../../lib/api'
import { useTrading } from '../../lib/trading'
import type { Broker, BrokerStatus } from '../../lib/types'
import { BrokerForm } from '../onboarding/Broker'

type Adding = null | 'ea_bridge' | 'metaapi'

export default function Brokers() {
  const qc = useQueryClient()
  const { user } = useSession()
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const trading = useTrading().data
  const q = useQuery({
    queryKey: ['brokers'],
    queryFn: () => api<{ brokers: Broker[] }>('brokers'),
    // while a MetaTrader account is starting up or offline, keep its status fresh
    refetchInterval: (query) => (query.state.data?.brokers.some((b) => b.status && b.status.state !== 'connected') ? 3000 : 15000),
  })
  const [adding, setAdding] = useState<Adding>(null)
  // "Connect MetaTrader" links land here with the form already open
  useEffect(() => { if (params.has('connect')) setAdding('ea_bridge') }, [params])
  const [guide, setGuide] = useState<{
    broker: Broker
    key?: string | null
  } | null>(null)
  const [testing, setTesting] = useState<string | null>(null)
  const [justPaired, setJustPaired] = useState<string | null>(null)
  const [useKey, setUseKey] = useState(false)
  const refresh = () => qc.invalidateQueries({ queryKey: ['brokers'] })

  return (
    <Page title="Brokers">
      {trading && trading.mode !== 'none' && <ModeSwitch t={trading} />}
      {q.isLoading ? (
        <Spinner />
      ) : (
        <Card className="py-1">
          <ul className="divide-y divide-line">
            {q.data?.brokers.map((b) => (
              <li key={b.id} className="flex flex-wrap items-center gap-3 py-3">
                <span className="grid size-10 shrink-0 place-items-center rounded-2xl bg-surface-2">
                  {b.connector === 'paper' ? (
                    <FlaskConical className="size-5 text-brand" />
                  ) : b.connector === 'ea_bridge' ? (
                    <Cpu className="size-5" />
                  ) : (
                    <Wallet className="size-5" />
                  )}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="flex flex-wrap items-center gap-1.5 font-semibold">
                    {b.label}
                    {b.money?.kind === 'real' && <Badge tone="warn">Real money</Badge>}
                    {b.money?.kind === 'demo' && <Badge tone="brand">Demo</Badge>}
                  </span>
                  <span className="block text-sm text-ink-3">{subline(b)}</span>
                  {b.status && <StatusLine s={b.status} />}
                </span>
                {b.connector === 'paper' ? (
                  <Badge tone="brand">Practice</Badge>
                ) : (
                  <span className="flex w-full items-center gap-5 pl-13 sm:w-auto sm:gap-3 sm:pl-0">
                    <button className="text-sm font-semibold text-brand" onClick={() => setTesting(testing === b.id ? null : b.id)}>
                      Test
                    </button>
                    {b.connector === 'ea_bridge' && (
                      <button className="text-sm font-semibold text-brand" onClick={() => setGuide({ broker: b })}>
                        Set up
                      </button>
                    )}
                    <button
                      className="text-sm font-semibold text-down"
                      onClick={async () => {
                        if (!window.confirm(`Remove ${b.label}? ${b.connector === 'ea_bridge' ? 'Its EA key stops working.' : 'Its saved login is wiped.'}`))
                          return
                        await del(`brokers/${b.id}`)
                        refresh()
                      }}
                    >
                      Remove
                    </button>
                  </span>
                )}
                {b.money?.needs_confirm && <LiveConfirm broker={b} onDone={refresh} />}
                {testing === b.id && (
                  <div className="w-full space-y-3 pl-13">
                    <BrokerTest broker={b} auto={justPaired === b.id} />
                    {justPaired === b.id && b.status?.state === 'connected' && <RouteChannels broker={b} onDone={() => setJustPaired(null)} />}
                  </div>
                )}
              </li>
            ))}
          </ul>
        </Card>
      )}

      {guide && (
        <Card>
          <div className="mb-4 flex items-start justify-between gap-3">
            <div>
              <h2 className="font-semibold">Set up {guide.broker.label}</h2>
              <p className="text-sm text-ink-3">PipStream runs inside your MetaTrader and places the trades there.</p>
            </div>
            <button aria-label="Close" className="text-ink-3" onClick={() => setGuide(null)}>
              <X className="size-5" />
            </button>
          </div>
          <EaSetup
            broker={guide.broker}
            eaKey={guide.key}
            onLinked={(broker) => {
              setGuide(null)
              setTesting(broker.id)
              setJustPaired(broker.id)
              refresh()
            }}
          />
          {!guide.key && (
            <Button
              variant="soft"
              className="mt-4"
              onClick={async () => {
                if (!window.confirm('Make a new key? The EA keeps working only after you paste the new key into it.')) return
                const r = await post<{
                  broker: Broker
                  ea_key: string
                }>(`brokers/${guide.broker.id}/ea-key`)
                setGuide({ broker: r.broker, key: r.ea_key })
              }}
            >
              <KeyRound className="size-4" /> Make a new key
            </Button>
          )}
        </Card>
      )}

      {adding === 'ea_bridge' ? (
        <Card>
          <div className="mb-4 flex items-start justify-between gap-3">
            <div>
              <h2 className="font-semibold">Connect MetaTrader</h2>
              <p className="text-sm text-ink-3">Free, works with any broker. We never see your MetaTrader password.</p>
            </div>
            <button aria-label="Close" className="text-ink-3" onClick={() => setAdding(null)}>
              <X className="size-5" />
            </button>
          </div>
          {useKey ? (
            <EaAddForm
              onCancel={() => setUseKey(false)}
              onCreated={(broker, key) => {
                setAdding(null)
                setUseKey(false)
                setGuide({ broker, key })
                refresh()
              }}
            />
          ) : (
            <>
              <EaPair
                onPaired={(broker) => {
                  setAdding(null)
                  setTesting(broker.id)
                  setJustPaired(broker.id)
                  refresh()
                }}
              />
              <button className="mt-4 text-sm font-semibold text-ink-3 underline" onClick={() => setUseKey(true)}>
                Use a key instead of a code
              </button>
            </>
          )}
        </Card>
      ) : adding ? (
        <Card>
          <div className="mb-3 flex items-center justify-between">
            <h2 className="font-semibold">Connect MetaTrader with your login</h2>
            <button aria-label="Close" className="text-ink-3" onClick={() => setAdding(null)}>
              <X className="size-5" />
            </button>
          </div>
          {user?.plan?.tier !== 'premium' ? (
            <div className="space-y-3">
              <p className="text-sm text-ink-2">
                Hosted MetaTrader runs your account on our servers: nothing to install, and your computer can be off. It's part of <b>Pro</b>. The MetaTrader EA
                above is free and does the same copying.
              </p>
              <div className="flex gap-2">
                <Button onClick={() => navigate('/app/billing')}>See Pro</Button>
                <Button variant="soft" onClick={() => setAdding('ea_bridge')}>
                  Use the free EA
                </Button>
              </div>
            </div>
          ) : (
            <BrokerForm
              kind={adding}
              onSaved={() => {
                setAdding(null)
                refresh()
              }}
            />
          )}
        </Card>
      ) : (
        !guide && (
          <div className="space-y-2">
            <button
              onClick={() => setAdding('ea_bridge')}
              className="flex w-full items-center gap-3 rounded-3xl border-2 border-brand bg-surface p-4 text-left"
            >
              <span className="grid size-10 shrink-0 place-items-center rounded-2xl bg-brand-soft text-brand">
                <Cpu className="size-5" />
              </span>
              <span className="min-w-0 flex-1">
                <span className="flex flex-wrap items-center gap-2 font-semibold">
                  Connect MetaTrader 4 or 5 <Badge tone="up">Free</Badge>
                </span>
                <span className="block text-sm text-ink-2">Works with Exness, IC Markets, XM, HFM and more. You need MetaTrader open on a computer.</span>
              </span>
              <Plus className="size-5 text-brand" />
            </button>
            <div className="flex flex-wrap gap-x-5 gap-y-1 px-1 pt-1 text-sm font-semibold text-brand">
              <button className="min-h-10" onClick={() => navigate('/app/hosting')}>No computer? Join the waiting list</button>
              {user?.plan?.tier === 'premium' && <button className="min-h-10" onClick={() => setAdding('metaapi')}>Connect with my account login</button>}
            </div>
          </div>
        )
      )}
      <Integrations />
    </Page>
  )
}

function subline(b: Broker) {
  if (b.connector === 'paper') return '$10,000 practice money'
  if (b.connector === 'ea_bridge') {
    const a = b.status?.account
    return a?.login ? `${a.company ? a.company + ' · ' : ''}${a.login} · ${a.balance?.toLocaleString()} ${a.currency ?? ''}` : 'Runs in your MetaTrader'
  }
  return `Login ${b.login_hint ?? ''}`
}

function EaAddForm({ onCreated, onCancel }: { onCreated: (b: Broker, key: string) => void; onCancel: () => void }) {
  const [platform, setPlatform] = useState<'mt4' | 'mt5'>('mt5')
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<ApiError | null>(null)
  return (
    <div className="space-y-3">
      <div className="grid grid-cols-2 gap-2 rounded-2xl bg-surface-2 p-1" role="radiogroup" aria-label="Platform">
        {(['mt4', 'mt5'] as const).map((p) => (
          <button
            key={p}
            type="button"
            role="radio"
            aria-checked={platform === p}
            onClick={() => setPlatform(p)}
            className={clsx('min-h-11 rounded-xl text-sm font-semibold', platform === p ? 'bg-surface text-ink shadow-card' : 'text-ink-3')}
          >
            MetaTrader {p === 'mt4' ? '4' : '5'}
          </button>
        ))}
      </div>
      {err && <ErrorNote>{err.message}</ErrorNote>}
      <div className="flex gap-2">
        <Button variant="soft" onClick={onCancel}>
          Cancel
        </Button>
        <Button
          block
          busy={busy}
          onClick={async () => {
            setBusy(true)
            setErr(null)
            try {
              const r = await post<{
                broker: Broker
                ea_key: string
              }>('brokers', { connector: 'ea_bridge', platform })
              onCreated(r.broker, r.ea_key)
            } catch (e) {
              setErr(e as ApiError)
            } finally {
              setBusy(false)
            }
          }}
        >
          Get my key and the EA
        </Button>
      </div>
    </div>
  )
}

/** A channel copies here live, but this real-money login was never confirmed: the EA opens nothing until it is. */
function LiveConfirm({ broker, onDone }: { broker: Broker; onDone: () => void }) {
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')
  const a = broker.status?.account
  async function confirm() {
    const who = [a?.company, a?.login && `account ${a.login}`].filter(Boolean).join(' ')
    if (!window.confirm(`Copy signals into ${who || broker.label} with real money?\n\nEvery copied signal opens a real order. Losses are real. Continue?`)) return
    setBusy(true)
    setErr('')
    try {
      await post(`brokers/${broker.id}/live-confirm`)
      onDone()
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="w-full space-y-2 rounded-2xl bg-warn-soft p-3 text-sm text-warn">
      <p className="flex items-start gap-2 font-semibold">
        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
        This is a real-money account{a?.login ? ` (${a.login})` : ''}. A channel copies here live, but PipStream opens no new trades in it until you confirm.
      </p>
      <Button busy={busy} onClick={confirm}>
        Confirm real-money copying
      </Button>
      {err && <ErrorNote>{err}</ErrorNote>}
    </div>
  )
}

function StatusLine({ s }: { s: BrokerStatus }) {
  if (s.state === 'connected')
    return (
      <span className="mt-1 flex flex-wrap items-center gap-x-1.5 text-sm font-semibold text-up">
        <CheckCircle2 className="size-4" /> Connected
        {s.update && <span className="font-normal text-warn">New version ready: tap Set up and install it again</span>}
      </span>
    )
  if (s.state === 'error')
    return (
      <span className="mt-1 flex items-start gap-1.5 text-sm font-semibold text-down">
        <AlertTriangle className="mt-0.5 size-4 shrink-0" /> {s.detail || 'Could not connect'}
      </span>
    )
  return (
    <span className="mt-1 flex items-center gap-1.5 text-sm text-ink-2">
      <Loader2 className="size-4 animate-spin text-brand" /> {s.detail || 'Connecting'}
    </span>
  )
}

const ROADMAP: { name: string; status: 'Available' | 'In development' | 'Planned' | 'Under consideration'; note: string }[] = [
  { name: 'MetaTrader 4 and 5 (PipStream EA)', status: 'Available', note: 'Needs MetaTrader open on a Windows/Mac computer or VPS with the EA attached and AutoTrading on. Demo or live; live needs your confirmation per account.' },
  { name: 'MetaTrader 4 and 5 (cloud, MetaApi)', status: 'Available', note: 'Runs through MetaApi, a third-party service; your login is sealed so only the trading engine can use it.' },
  { name: 'PipStream Practice account', status: 'Available', note: 'Simulated money inside PipStream. No broker needed.' },
  { name: 'Hosted MetaTrader terminals run by PipStream', status: 'Under consideration', note: 'Being assessed for security and running cost. No date.' },
  { name: 'cTrader, DXtrade, Match-Trader, TradingView alerts', status: 'Under consideration', note: 'Depends on each platform\'s API, permissions and terms. Tell us which you need.' },
]
const TONE = { Available: 'up', 'In development': 'brand', Planned: 'warn', 'Under consideration': 'neutral' } as const

/** What PipStream connects to today, and what is only being looked at. Nothing unbuilt is offered as available. */
function Integrations() {
  return (
    <details className="group rounded-3xl border border-line bg-surface p-4">
      <summary className="cursor-pointer text-[15px] font-semibold text-ink-2">Which brokers and apps work with PipStream?</summary>
      <ul className="mt-2 divide-y divide-line">
        {ROADMAP.map((r) => (
          <li key={r.name} className="flex items-start gap-3 py-3 text-sm">
            <span className="min-w-0 flex-1"><span className="block font-semibold">{r.name}</span><span className="block text-ink-3">{r.note}</span></span>
            <Badge tone={TONE[r.status]}>{r.status}</Badge>
          </li>
        ))}
      </ul>
      <p className="mt-2 text-sm text-ink-3">PipStream doesn't connect to broker phone apps, but your MT4 or MT5 phone app will show the trades it places.</p>
      <button className="mt-3 text-sm font-semibold text-brand" onClick={() => openFeedback({ category: 'broker', kind: 'idea', prompt: 'Which broker or platform should PipStream support next, and why?' })}>Ask for another one</button>
    </details>
  )
}
