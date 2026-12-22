import clsx from 'clsx'
import { AlertTriangle, Check } from 'lucide-react'
import { useState } from 'react'
import type { TradingAccount } from '../lib/trading'
import type { Rule, Style } from '../lib/types'

type Props = {
  value: Rule['style']; onChange: (s: Rule['style']) => void
  styles: Style[]
  lots: string; setLots: (v: string) => void
  /** The account the trades go to, for the money examples. */
  account?: TradingAccount
}

const amount = (v: number, cur: string) => `${v.toLocaleString(undefined, { minimumFractionDigits: Number.isInteger(v) || v >= 10 ? 0 : 2, maximumFractionDigits: v < 10 ? 2 : 0 })} ${cur}`

/**
 * One question first: a part of my balance, or the same lots every time? Then only what belongs to
 * that answer. The percentage is what a signal loses if its stop loss is hit, not the money put in.
 */
export function TradeSize({ value, onChange, styles, lots, setLots, account }: Props) {
  const levels = styles.filter((s) => s.risk_pct != null)
  const fixed = value === 'fixed'
  const [level, setLevel] = useState<Rule['style']>(fixed || value === 'custom' ? 'balanced' : value)
  const known = account?.balance != null && account.balance > 0
  const balance = known ? account.balance! : 1000
  const cur = known ? account.currency ?? 'USD' : 'USD'
  const loses = (pct: number) => amount((balance * pct) / 100, cur)
  const picked = levels.find((s) => s.id === value)
  // the smallest gold trade (0.01 lots) with a $10 stop risks about $10; below that signals are skipped
  const small = known && cur === 'USD' && picked && (balance * picked.risk_pct!) / 100 < 10
  const n = Number(lots)

  const choice = (on: boolean, title: string, sub: string, pick: () => void) => (
    <button type="button" role="radio" aria-checked={on} onClick={pick} className="flex w-full items-start gap-3 text-left">
      <span className={clsx('mt-0.5 grid size-6 shrink-0 place-items-center rounded-full border-2', on ? 'border-brand bg-brand text-white' : 'border-line')}>
        {on && <Check className="size-3.5" strokeWidth={3} />}
      </span>
      <span>
        <span className="block font-semibold">{title}</span>
        <span className="block text-sm text-ink-2">{sub}</span>
      </span>
    </button>
  )
  const box = (on: boolean) => clsx('rounded-2xl border-2 bg-surface p-4', on ? 'border-brand' : 'border-line')

  return (
    <div className="space-y-2.5" role="radiogroup" aria-label="Trade size">
      <div className={box(!fixed)}>
        {choice(!fixed, 'A % of my balance', 'PipStream works out the lots for you. Trades grow and shrink with your account.', () => fixed && onChange(level))}
        {!fixed && (
          <div className="mt-3 border-t border-line pt-3">
            <p className="text-sm font-semibold">If a signal hits its stop loss, you lose about:</p>
            <div className="mt-2 space-y-2" role="radiogroup" aria-label="How much to risk">
              {levels.map((s) => (
                <button key={s.id} type="button" role="radio" aria-checked={value === s.id} onClick={() => { setLevel(s.id); onChange(s.id) }}
                  className={clsx('flex min-h-14 w-full items-center justify-between gap-3 rounded-xl border-2 px-3 py-2 text-left', value === s.id ? 'border-brand bg-brand-soft' : 'border-line')}>
                  <span>
                    <span className="block font-semibold">{s.label}</span>
                    <span className="block text-xs text-ink-3">Up to {s.max_open} signals open at once</span>
                  </span>
                  <span className="text-right">
                    <span className="block font-bold tabular">{loses(s.risk_pct!)}</span>
                    <span className="block text-xs text-ink-3 tabular">{s.risk_pct}% of balance</span>
                  </span>
                </button>
              ))}
            </div>
            <p className="mt-2 text-xs text-ink-3">{known ? `Based on your balance of ${amount(balance, cur)}${account.kind === 'practice' ? ' practice money' : ''}.` : 'Example for a balance of 1,000 USD.'}</p>
            {small && (
              <p className="mt-2 flex gap-2 rounded-xl bg-warn-soft p-3 text-sm text-warn">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                <span>Your balance is small for this choice, so some signals will be skipped. The smallest gold trade often risks about 10 USD.</span>
              </p>
            )}
          </div>
        )}
      </div>

      <div className={box(fixed)}>
        {choice(fixed, 'The same lot size every time', 'You choose the lots. Your balance does not change them.', () => onChange('fixed'))}
        {fixed && (
          <div className="mt-3 border-t border-line pt-3">
            <label className="block text-sm">
              <span className="mb-1 block font-semibold">Total lots for each signal</span>
              <span className="flex items-center gap-2">
                <input inputMode="decimal" value={lots} onChange={(e) => setLots(e.target.value.replace(',', '.').replace(/[^\d.]/g, ''))} aria-label="Total lots for each signal"
                  className="h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand" />
                <span className="text-ink-3">lots</span>
              </span>
            </label>
            {n >= 0.01 && <p className="mt-2 text-sm text-ink-2">On gold, {n} lots loses about <b>{amount(Math.round(n * 100000) / 100, 'USD')}</b> if the price moves $10 against you.</p>}
            <p className="mt-1 text-xs text-ink-3">The smallest is 0.01. Use 0.02 or more if you want to close half and keep half. A signal with several targets shares this total.</p>
          </div>
        )}
      </div>
    </div>
  )
}
