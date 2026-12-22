import { useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { AlertTriangle, Check, ChevronRight, Cpu, FlaskConical } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { ApiError, post } from '../lib/api'
import { money } from '../lib/format'
import { KIND, useTrading, type Trading, type TradingAccount } from '../lib/trading'
import { Sheet } from './Install'
import { Badge, Button, Card, ErrorNote } from './ui'

type Side = 'practice' | 'live'
const plural = (n: number, w: string) => `${n} ${w}${n === 1 ? '' : 's'}`
const plain = (v: number, cur: string | null) => `${v.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}${cur ? ` ${cur}` : ''}`
const tone = (v: number) => (v > 0 ? 'text-up' : v < 0 ? 'text-down' : 'text-ink')

function KindBadge({ a }: { a: TradingAccount }) {
  const k = KIND[a.kind]
  return k && <Badge tone={k.tone}>{k.label}</Badge>
}

/** Practice on the left, Live on the right, the current one filled in. Tapping the other one opens the switch. */
export function ModeSwitch({ t }: { t: Trading }) {
  const [to, setTo] = useState<Side | null>(null)
  return (
    <>
      <div className="grid grid-cols-2 gap-1 rounded-2xl bg-surface-2 p-1" role="group" aria-label="Practice or live">
        {([['practice', 'Practice', 'Pretend money'], ['live', 'Live', 'Your MetaTrader']] as const).map(([id, title, sub]) => {
          const on = t.mode === id
          return (
            <button key={id} aria-pressed={on} onClick={() => setTo(id)}
              className={clsx('min-h-14 rounded-xl px-3 py-2 text-center', on ? (id === 'live' ? 'bg-up text-white shadow-card' : 'bg-brand text-brand-ink shadow-card') : 'text-ink-2 hover:bg-surface')}>
              <span className="flex items-center justify-center gap-1.5 font-bold">{on && <Check className="size-4" strokeWidth={3} />}{title}</span>
              <span className={clsx('block text-xs', on ? 'opacity-85' : 'text-ink-3')}>{sub}</span>
            </button>
          )
        })}
      </div>
      {to && <SwitchSheet t={t} to={to} onClose={() => setTo(null)} />}
    </>
  )
}

/** Home's main card: practice or live, and how that account is doing right now. */
export function TradingCard() {
  const t = useTrading().data
  if (!t) return null
  const used = t.accounts.filter((a) => a.channels > 0)
  const others = t.accounts.filter((a) => !a.channels && (a.open_trades > 0 || a.closed_today !== 0))
  return (
    <Card className="space-y-4">
      <ModeSwitch t={t} />
      {t.mode === 'mixed' && <p className="text-sm text-ink-2">Your channels copy into {used.length} different accounts. Tap Practice or Live to use one for all.</p>}
      {t.mode === 'none' && (
        <p className="text-sm text-ink-2">{t.watch_only ? 'Your channels are on watch only, so no trades are placed.' : 'No channel is being copied right now.'} <Link to="/app/channels" className="font-semibold text-brand">Open Channels</Link></p>
      )}
      <div className="space-y-4 divide-y divide-line [&>*+*]:pt-4">{used.map((a) => <AccountNumbers key={a.id} a={a} />)}</div>
      {others.map((a) => (
        <p key={a.id} className="border-t border-line pt-3 text-sm text-ink-2">
          <b>{a.label}</b>: {[a.open_trades > 0 && `${plural(a.open_trades, 'trade')} still open`, a.closed_today !== 0 && `${money(a.closed_today, '').trim()} closed today`].filter(Boolean).join(', ')}
        </p>
      ))}
      <Link to="/app/results" className="flex items-center justify-between border-t border-line pt-3 text-sm font-semibold text-brand">See all results <ChevronRight className="size-4" /></Link>
    </Card>
  )
}

function AccountNumbers({ a }: { a: TradingAccount }) {
  return (
    <div>
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <span className={clsx('size-2.5 shrink-0 rounded-full', a.connected ? 'bg-up' : 'bg-down')} aria-hidden />
        <span className="font-semibold">{a.company || a.label}</span>
        {a.kind !== 'practice' && a.login && <span className="text-sm text-ink-3 tabular">{a.login}</span>}
        <KindBadge a={a} />
      </div>
      {!a.connected && <p className="mt-1 text-sm font-semibold text-down">Not connected. {a.balance != null && 'These are the last numbers we saw.'}</p>}
      <div className="mt-2">
        <span className="block text-sm text-ink-3">Balance</span>
        <span className="block text-3xl font-bold tabular">{a.balance != null ? plain(a.balance, a.currency) : '—'}</span>
      </div>
      <dl className="mt-3 grid grid-cols-3 gap-2 text-sm">
        <div className="rounded-xl bg-surface-2 px-2.5 py-2"><dt className="text-xs text-ink-3">Open trades</dt><dd className="font-bold tabular">{a.open_trades}</dd></div>
        <div className="rounded-xl bg-surface-2 px-2.5 py-2"><dt className="text-xs text-ink-3">Open profit</dt><dd className={clsx('font-bold tabular', tone(a.open_profit ?? 0))}>{a.open_profit != null ? money(a.open_profit, '') : a.kind === 'practice' && a.open_trades ? 'At close' : '—'}</dd></div>
        <div className="rounded-xl bg-surface-2 px-2.5 py-2"><dt className="text-xs text-ink-3">Closed today</dt><dd className={clsx('font-bold tabular', tone(a.closed_today))}>{money(a.closed_today, '')}</dd></div>
      </dl>
    </div>
  )
}

/** Choose the account, see what will happen, and say yes. Real money always gets its own question. */
export function SwitchSheet({ t, to, account, onClose, onDone }: { t: Trading; to: Side; account?: string; onClose: () => void; onDone?: () => void }) {
  const qc = useQueryClient()
  const nav = useNavigate()
  const choices = t.accounts.filter((a) => (to === 'practice') === (a.kind === 'practice'))
  const [pick, setPick] = useState(account ?? choices.find((a) => a.channels > 0)?.id ?? choices[0]?.id)
  const [confirm, setConfirm] = useState<string | null>(null)
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)
  const chosen = choices.find((a) => a.id === pick)
  // after a switch the channel's later posts (close, move the stop) go to the new account only
  const leaving = t.accounts.filter((a) => a.id !== pick && a.channels > 0 && a.open_trades > 0)
  const already = t.mode === to && !!chosen && chosen.channels > 0

  async function go(yes: boolean) {
    if (!chosen) return
    setBusy(true)
    setErr(null)
    try {
      await post('channels/account', { broker_account_id: chosen.id, ...(yes ? { confirm_live: true } : {}) })
      for (const key of ['trading', 'channels', 'brokers', 'home', 'health']) qc.invalidateQueries({ queryKey: [key] })
      onDone?.()
      onClose()
    } catch (e) {
      const x = e as ApiError
      if (x.status === 409 && x.data?.needs_live_confirm) setConfirm(chosen.id)
      else setErr(x)
    } finally {
      setBusy(false)
    }
  }

  if (!choices.length) {
    return (
      <Sheet open onClose={onClose} title="Go live with MetaTrader">
        <p className="text-ink-2">Connect your MetaTrader 4 or 5 first. It's free and works with any broker. A demo account from your broker is the best way to begin.</p>
        <Button block className="mt-5" onClick={() => nav('/app/brokers?connect=1')}>Connect MetaTrader</Button>
      </Sheet>
    )
  }

  if (confirm && chosen) {
    return (
      <Sheet open onClose={onClose} title="Trade with real money?">
        <div className="space-y-3">
          <div className="rounded-2xl bg-warn-soft p-4 text-warn">
            <p className="flex items-center gap-2 font-bold"><AlertTriangle className="size-5 shrink-0" /> This account holds real money</p>
            <p className="mt-1 text-sm">{[chosen.company, chosen.login && `account ${chosen.login}`].filter(Boolean).join(', ')}{chosen.balance != null && `. Balance ${plain(chosen.balance, chosen.currency)}`}</p>
          </div>
          <p className="text-ink-2">Every new signal from your channels will open a real trade. You can lose money. You can switch back to Practice at any time.</p>
          {err && <ErrorNote>{err.message}</ErrorNote>}
          <Button block busy={busy} onClick={() => go(true)}>Yes, trade with real money</Button>
          <Button block variant="soft" disabled={busy} onClick={onClose}>Not now</Button>
        </div>
      </Sheet>
    )
  }

  return (
    <Sheet open onClose={onClose} title={to === 'practice' ? 'Practice money' : 'Live in MetaTrader'}>
      <div className="max-h-[65dvh] space-y-3 overflow-y-auto">
        <div className="space-y-2" role="radiogroup" aria-label="Account">
          {choices.map((a) => (
            <button key={a.id} role="radio" aria-checked={pick === a.id} onClick={() => { setPick(a.id); setErr(null) }}
              className={clsx('flex w-full items-center gap-3 rounded-2xl border-2 p-3 text-left', pick === a.id ? 'border-brand bg-brand-soft' : 'border-line')}>
              {a.kind === 'practice' ? <FlaskConical className="size-5 shrink-0 text-brand" /> : <Cpu className="size-5 shrink-0" />}
              <span className="min-w-0 flex-1">
                <span className="flex flex-wrap items-center gap-2 font-semibold">{a.company || a.label} <KindBadge a={a} /></span>
                <span className="block text-sm text-ink-3 tabular">{[a.kind !== 'practice' && a.login, a.balance != null && plain(a.balance, a.currency)].filter(Boolean).join(' · ')}</span>
                {!a.connected && <span className="block text-sm font-semibold text-down">Not connected. Open MetaTrader first.</span>}
              </span>
              {pick === a.id && <Check className="size-5 shrink-0 text-brand" strokeWidth={3} />}
            </button>
          ))}
        </div>
        {already ? (
          <p className="text-ink-2">You're using this now.</p>
        ) : (
          <p className="text-ink-2">
            New signals from all your channels will {to === 'practice' ? 'use pretend money. Nothing real is traded.' : 'open trades in this account.'} Your trade size, stop loss and limits stay the same.
          </p>
        )}
        {leaving.map((a) => (
          <p key={a.id} className="flex gap-2 rounded-2xl bg-warn-soft p-3 text-sm text-warn">
            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
            <span><b>{plural(a.open_trades, 'trade')} will stay open in {a.label}.</b> {a.open_trades === 1 ? 'It keeps its' : 'They keep their'} stop loss and take profit, but PipStream won't follow later posts for {a.open_trades === 1 ? 'it' : 'them'}. {a.kind !== 'practice' && `Close ${a.open_trades === 1 ? 'it' : 'them'} in MetaTrader when you're ready.`}</span>
          </p>
        ))}
        {err && <ErrorNote>{err.message} {err.status === 402 && <Link to="/app/billing" className="font-semibold underline">See plans</Link>}</ErrorNote>}
      </div>
      <Button block className="mt-4" busy={busy} disabled={!chosen || already} onClick={() => go(false)}>
        {already ? 'In use now' : to === 'practice' ? 'Switch to practice' : 'Switch to this account'}
      </Button>
      {to === 'live' && <Link to="/app/brokers?connect=1" className="mt-3 block text-center text-sm font-semibold text-brand">Connect another MetaTrader</Link>}
    </Sheet>
  )
}
