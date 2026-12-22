import { useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { Check, Cpu, FlaskConical, Lock } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { useNavigate } from 'react-router'
import { EaPair } from '../../components/EaPair'
import { RouteChannels } from '../../components/RouteChannels'
import { Button, ErrorNote, Field, Step } from '../../components/ui'
import { ApiError, post } from '../../lib/api'
import type { Broker as BrokerT } from '../../lib/types'

type Kind = 'metaapi' | 'mt5_bridge'

export function BrokerForm({ kind, onSaved }: { kind: Kind; onSaved: () => void }) {
  const [f, setF] = useState({ login: '', password: '', server: '', platform: 'mt5' as 'mt4' | 'mt5' })
  const [err, setErr] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState(false)
  async function save(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      await post(
        'brokers',
        kind === 'metaapi'
          ? { connector: kind, platform: f.platform, login: f.login.trim(), password: f.password, server: f.server.trim() }
          : { connector: kind, login: f.login, password: f.password, server: f.server },
      )
      setF({ login: '', password: '', server: '', platform: 'mt5' })
      onSaved()
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }
  return (
    <form onSubmit={save} className="anim-rise space-y-3">
      {kind === 'metaapi' ? (
        <>
          <div className="grid grid-cols-2 gap-2 rounded-2xl bg-surface-2 p-1" role="radiogroup" aria-label="Platform">
            {(['mt4', 'mt5'] as const).map((p) => (
              <button
                key={p}
                type="button"
                role="radio"
                aria-checked={f.platform === p}
                onClick={() => setF({ ...f, platform: p })}
                className={clsx('min-h-11 rounded-xl text-sm font-semibold', f.platform === p ? 'bg-surface text-ink shadow-card' : 'text-ink-3')}
              >
                MetaTrader {p === 'mt4' ? '4' : '5'}
              </button>
            ))}
          </div>
          <Field label="Account number" inputMode="numeric" autoComplete="off" value={f.login} onChange={(e) => setF({ ...f, login: e.target.value })} error={err?.field('login')} />
          <Field label="Trading password" type="password" autoComplete="off" value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} error={err?.field('password')} hint="Not the investor (read-only) password." />
          <Field
            label="Server"
            placeholder={f.platform === 'mt4' ? 'e.g. Exness-MT4Trial7' : 'e.g. Exness-MT5Trial8'}
            autoComplete="off"
            value={f.server}
            onChange={(e) => setF({ ...f, server: e.target.value })}
            error={err?.field('server')}
            hint="Exactly as your broker shows it: in MetaTrader under your account, or in your broker's account area."
          />
        </>
      ) : (
        <>
          <Field label="MT5 login number" inputMode="numeric" autoComplete="off" value={f.login} onChange={(e) => setF({ ...f, login: e.target.value })} error={err?.field('login')} />
          <Field label="Trading password" type="password" autoComplete="off" value={f.password} onChange={(e) => setF({ ...f, password: e.target.value })} error={err?.field('password')} hint="Not the investor (read-only) password." />
          <Field label="Server" placeholder="e.g. Exness-MT5Real8" autoComplete="off" value={f.server} onChange={(e) => setF({ ...f, server: e.target.value })} error={err?.field('server')} hint="Shown in MT5 under your account name." />
        </>
      )}
      {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
      <p className="flex gap-2 text-sm text-ink-3">
        <Lock className="size-4 shrink-0" />
        {kind === 'metaapi'
          ? 'Locked the moment you save it and handed once to the hosted MetaTrader terminal. PipStream does not keep your password.'
          : 'Locked the moment you save it. Only the trading engine can open it, not the website or PipStream staff.'}
      </p>
      <Button type="submit" block busy={busy}>
        Connect {kind === 'metaapi' ? `MetaTrader ${f.platform === 'mt4' ? '4' : '5'}` : 'MetaTrader 5'}
      </Button>
    </form>
  )
}

/** MetaTrader first, practice second. Practice stays picked so nobody is stuck without a computer nearby. */
export default function Broker() {
  const nav = useNavigate()
  const qc = useQueryClient()
  const [pick, setPick] = useState<'metatrader' | 'practice'>('practice')
  const [linked, setLinked] = useState<BrokerT | null>(null)
  const option = (id: typeof pick, title: string, blurb: string, icon: ReactNode) => (
    <button className="flex w-full items-start gap-3 text-left" onClick={() => setPick(id)} aria-pressed={pick === id}>
      <span className={clsx('mt-0.5 grid size-6 shrink-0 place-items-center rounded-full border-2', pick === id ? 'border-brand bg-brand text-white' : 'border-line')}>
        {pick === id && <Check className="size-3.5" strokeWidth={3} />}
      </span>
      <span className="flex-1">
        <span className="flex items-center gap-2 font-semibold">{icon}{title}</span>
        <span className="mt-0.5 block text-[15px] text-ink-2">{blurb}</span>
      </span>
    </button>
  )
  const box = (on: boolean) => clsx('rounded-3xl border-2 bg-surface p-4 transition', on ? 'border-brand' : 'border-line')
  return (
    <Step
      step={5}
      title="Where should trades go?"
      subtitle="You can switch between practice and live any time, right on Home."
      action={<Button block onClick={() => nav('/start/style')}>{pick === 'practice' || linked ? 'Continue' : 'Skip for now, use practice money'}</Button>}
    >
      <div className="space-y-2.5">
        <div className={box(pick === 'metatrader')}>
          {option('metatrader', 'My MetaTrader 4 or 5', 'Works with any broker, demo or real. You need MetaTrader open on a computer.', <Cpu className="size-4 text-brand" />)}
          {pick === 'metatrader' && (
            <div className="mt-4 space-y-4 border-t border-line pt-4">
              {linked ? (
                <>
                  <p className="flex items-center gap-2 font-semibold text-up"><Check className="size-5" /> {linked.label} is connected.</p>
                  <RouteChannels broker={linked} onDone={() => qc.invalidateQueries({ queryKey: ['channels'] })} />
                </>
              ) : (
                <EaPair onPaired={(b) => { setLinked(b); for (const key of ['brokers', 'trading', 'me']) qc.invalidateQueries({ queryKey: [key] }) }} />
              )}
            </div>
          )}
        </div>
        <div className={box(pick === 'practice')}>
          {option('practice', 'Practice money', 'A $10,000 practice account. Signals are copied, but nothing real is traded.', <FlaskConical className="size-4 text-brand" />)}
        </div>
      </div>
    </Step>
  )
}
