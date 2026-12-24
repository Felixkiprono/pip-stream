import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronDown, ChevronRight, Plus, Zap } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Page } from '../../components/AppShell'
import { ChannelCheck } from '../../components/ChannelCheck'
import { Sheet } from '../../components/Install'
import { Avatar, Badge, Button, Card, ErrorNote, Spinner, Toggle } from '../../components/ui'
import { ago } from '../../lib/format'
import { api, del } from '../../lib/api'
import { saveRule } from '../../lib/rules'
import type { Broker, MyChannel, Rule, Style } from '../../lib/types'
import { TradeSize } from '../../components/TradeSize'
import { useSession } from '../../lib/session'
import { useTrading } from '../../lib/trading'
import { StrategySection } from './Strategy'

const MODE: Record<Rule['mode'], [string, 'brand' | 'warn' | 'up']> = {
  paper: ['Practice', 'brand'],
  shadow: ['Watching only', 'warn'],
  live: ['Live', 'up'],
}

const INPUT = 'h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand'
const num = (v: string) => v.replace(/[^\d.]/g, '')

export function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-3 rounded-2xl bg-surface-2 p-3">
      <h3 className="font-semibold">{title}</h3>
      {children}
    </section>
  )
}

export function Switch({ title, hint, on, onChange }: { title: string; hint: string; on: boolean; onChange: (v: boolean) => void }) {
  return (
    <div className="flex items-center justify-between gap-3">
      <span>
        <span className="block font-medium">{title}</span>
        <span className="block text-sm text-ink-3">{hint}</span>
      </span>
      <Toggle on={on} onChange={onChange} label={title} />
    </div>
  )
}

export function NumberField({ title, unit, hint, value, onChange, placeholder }: { title: string; unit: string; hint: string; value: string; onChange: (v: string) => void; placeholder?: string }) {
  return (
    <label className="block text-sm">
      <span className="mb-1 block font-medium">{title}</span>
      <span className="flex items-center gap-2">
        <input inputMode="decimal" placeholder={placeholder} className={INPUT} value={value} onChange={(e) => onChange(num(e.target.value))} aria-label={`${title} in ${unit}`} />
        <span className="whitespace-nowrap text-ink-3">{unit}</span>
      </span>
      <span className="mt-1 block text-ink-3">{hint}</span>
    </label>
  )
}

const STYLE_NAME: Record<Rule['style'], string> = { careful: 'Careful, risks 0.5%', balanced: 'Balanced, risks 1%', bold: 'Bold, risks 2%', fixed: 'Same lots', custom: 'Custom' }

/** One plain line under a channel: its trade size and its protection, so they're never hidden. */
export function protectionSummary(r: Rule | null): string {
  if (!r) return ''
  const l = r.limits ?? {}
  return [
    r.style === 'fixed' && r.fixed_lots ? `${r.fixed_lots} lots` : STYLE_NAME[r.style],
    l.strategy === 'bank_half' ? 'banks half, protects the rest' : null,
    l.require_sl === false ? 'stop loss not required' : 'stop loss required',
    l.be_after_tp1 ? 'protects profit' : null,
    l.trail_pips ? 'stop follows price' : null,
  ].filter(Boolean).join(' · ')
}

/** Settings most people never touch. Closed by default; the count shows when something in here is on. */
function MoreOptions({ on, children }: { on: number; children: ReactNode }) {
  return (
    <details className="group rounded-2xl bg-surface-2 p-3">
      <summary className="flex cursor-pointer list-none items-center gap-2 font-semibold [&::-webkit-details-marker]:hidden">
        <span className="flex-1">More options</span>
        {on > 0 && <Badge tone="brand">{on} on</Badge>}
        <ChevronDown className="size-5 text-ink-3 transition group-open:rotate-180" />
      </summary>
      <div className="mt-4 space-y-4">{children}</div>
    </details>
  )
}

function RuleSheet({ c, onClose, initialTab = 'settings' }: { c: MyChannel; onClose: () => void; initialTab?: 'settings' | 'test' }) {
  const [tab, setTab] = useState(initialTab)
  const qc = useQueryClient()
  const styles = useQuery({ queryKey: ['styles'], queryFn: () => api<{ styles: Style[] }>('styles') })
  const brokers = useQuery({ queryKey: ['brokers'], queryFn: () => api<{ brokers: Broker[] }>('brokers') })
  const trading = useTrading().data
  const algorithm = !!useSession().user?.algorithm   // locked to the owner's accounts while it is tested
  const lim = c.rule?.limits ?? {}
  const [style, setStyle] = useState<Rule['style']>(c.rule?.style ?? 'balanced')
  const [broker, setBroker] = useState(c.rule?.broker_account_id ?? '')
  const [live, setLive] = useState(c.rule?.mode === 'live')
  const [enabled, setEnabled] = useState(c.rule?.enabled ?? true)
  const [askFirst, setAskFirst] = useState(!!lim.confirm_first)
  const [onNow, setOnNow] = useState(!!lim.enter_on_now)
  const [safety, setSafety] = useState(String(lim.safety_sl_pips ?? 100))
  const [bePlus, setBePlus] = useState(String(lim.be_plus_pips ?? 10))
  const [lots, setLots] = useState(String(c.rule?.fixed_lots ?? '0.01'))
  const [requireSl, setRequireSl] = useState(lim.require_sl !== false)
  const [beTp1, setBeTp1] = useState(!!lim.be_after_tp1)
  const [trail, setTrail] = useState(lim.trail_pips ? String(lim.trail_pips) : '')
  const [onDelete, setOnDelete] = useState(lim.on_delete === 'close')
  const [chanLots, setChanLots] = useState(!lim.ignore_channel_lots)
  const [maxDist, setMaxDist] = useState(lim.max_entry_pips ? String(lim.max_entry_pips) : '')
  const [maxLot, setMaxLot] = useState(lim.max_lot_custom ? String(lim.max_lot_custom) : '')
  const [maxOpen, setMaxOpen] = useState(lim.max_open_trades_custom ? String(lim.max_open_trades_custom) : '')
  const [dailyLoss, setDailyLoss] = useState(lim.max_daily_loss ? String(lim.max_daily_loss) : '')
  const [bankHalf, setBankHalf] = useState(algorithm && lim.strategy === 'bank_half')
  const [useTps, setUseTps] = useState(!!lim.use_tps)
  const [hold, setHold] = useState(String(lim.hold_hours ?? 4))
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  const selected = brokers.data?.brokers.find((b) => b.id === broker)
  const account = trading?.accounts.find((a) => a.id === broker)
  const isPaper = selected?.connector === 'paper'

  async function save() {
    setBusy(true)
    setErr('')
    try {
      const saved = await saveRule(c.id, {
        style: bankHalf ? 'fixed' : style === 'custom' ? 'balanced' : style, broker_account_id: broker || undefined, live: live && !isPaper, enabled, confirm_first: askFirst,
        enter_on_now: onNow, safety_sl_pips: Number(safety) || 100, be_plus_pips: bePlus === '' ? 10 : Number(bePlus),
        be_after_tp1: beTp1, trail_pips: Number(trail) || null, close_on_delete: onDelete, max_entry_pips: Number(maxDist) || null, ignore_channel_lots: !chanLots,
        require_sl: requireSl, max_open_trades: Math.round(Number(maxOpen)) || null, max_daily_loss: Number(dailyLoss) || null,
        max_lot: Number(maxLot) > 0 ? Number(maxLot) : null,
        strategy: bankHalf ? 'bank_half' : null, use_tps: useTps, hold_hours: Number(hold) || 0,
        ...(bankHalf ? { fixed_lots: Number(lots) || 0.02 } : style === 'fixed' ? { fixed_lots: Math.max(Number(lots) || 0.01, 0.01) } : {}),
      })
      qc.invalidateQueries({ queryKey: ['channels'] })
      qc.invalidateQueries({ queryKey: ['brokers'] })
      if (saved) onClose()
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <Sheet open onClose={onClose} title={c.title}>
      <div className="mb-3 grid grid-cols-2 gap-1 rounded-2xl bg-surface-2 p-1" role="tablist">
        {(['settings', 'test'] as const).map((t) => (
          <button key={t} role="tab" aria-selected={tab === t} onClick={() => setTab(t)} className={`rounded-xl py-2 text-sm font-semibold ${tab === t ? 'bg-surface shadow-card' : 'text-ink-3'}`}>
            {t === 'settings' ? 'Copy settings' : 'Test this channel'}
          </button>
        ))}
      </div>
      {tab === 'test' ? (
        <div className="max-h-[70dvh] overflow-y-auto pb-2">
          <ChannelCheck c={c} />
        </div>
      ) : (
      <>
      <div className="max-h-[70dvh] space-y-4 overflow-y-auto pb-2">
        <div className="flex items-center justify-between rounded-2xl bg-surface-2 p-3">
          <span className="font-semibold">Copy this channel</span>
          <Toggle on={enabled} onChange={setEnabled} label="Copy this channel" />
        </div>
        <div>
          <p className="mb-2 text-sm font-semibold text-ink-3">Send trades to</p>
          <div className="flex flex-wrap gap-2">
            {brokers.data?.brokers.map((b) => (
              <button key={b.id} onClick={() => setBroker(b.id)} className={`rounded-full border-2 px-4 py-2 text-sm font-semibold ${broker === b.id ? 'border-brand bg-brand-soft text-brand' : 'border-line'}`}>
                {b.label}
                {b.money?.kind === 'real' && <span className="ml-1.5 text-xs text-warn">Real money</span>}
                {b.money?.kind === 'demo' && <span className="ml-1.5 text-xs text-ink-3">Demo</span>}
              </button>
            ))}
            <Link to="/app/brokers" className="rounded-full border-2 border-dashed border-line px-4 py-2 text-sm font-semibold text-ink-3">
              + Broker
            </Link>
          </div>
        </div>
        {!isPaper && broker && (
          <div className="flex items-center gap-3 rounded-2xl bg-warn-soft p-3 text-warn">
            <Zap className="size-5 shrink-0" />
            <span className="flex-1 text-sm font-semibold">
              {selected?.money?.kind === 'demo' ? 'Place trades in this demo account' : 'Place real trades with real money'}
            </span>
            <Toggle on={live} onChange={setLive} label="Live trading" />
          </div>
        )}

        {algorithm && <StrategySection
          on={bankHalf}
          onChange={(v) => {
            setBankHalf(v)
            if (v && !(Number(lots) >= 0.02)) setLots('0.02')
            if (v) {
              setStyle('fixed')
              setOnNow(true)
            }
          }}
          lots={Number(lots) || 0} onNow={onNow} setOnNow={setOnNow} useTps={useTps} setUseTps={setUseTps} hold={hold} setHold={setHold}
        />}

        <Section title="Trade size">
          {bankHalf ? (
            <NumberField title="Total lots for each signal" unit="lots" hint="At least 0.02, which can be halved once. 0.04 can be halved twice, 0.08 three times." value={lots} onChange={setLots} />
          ) : (
            <TradeSize value={style} onChange={setStyle} styles={styles.data?.styles ?? []} lots={lots} setLots={setLots} account={account} />
          )}
        </Section>

        <Section title="Stop loss and take profit">
          <Switch title="Only copy signals with a stop loss" hint="Recommended. Signals without one are skipped." on={requireSl} onChange={setRequireSl} />
          {(!bankHalf || useTps) && <Switch title="Protect profit after the first target" hint={`When TP1 is hit, the stop loss on the rest moves to your entry price${Number(bePlus) > 0 ? ` plus ${bePlus} pips` : ''}.`} on={beTp1} onChange={setBeTp1} />}
          {!bankHalf && <NumberField title="Stop loss follows the price" unit="pips" placeholder="Off" hint="Stays this far behind while you're in profit. On gold, 50 pips is $5." value={trail} onChange={setTrail} />}
        </Section>

        <Section title="Limits">
          <div className="grid grid-cols-2 gap-3">
            <NumberField title="Most open at once" unit="signals" placeholder={lim.max_open_trades ? String(lim.max_open_trades) : 'Auto'} hint="New signals are skipped until one closes" value={maxOpen} onChange={setMaxOpen} />
            <NumberField title="Stop after losing" unit="a day" placeholder="Off" hint="In your account's money" value={dailyLoss} onChange={setDailyLoss} />
          </div>
        </Section>

        <MoreOptions on={[askFirst, onNow && !bankHalf, onDelete, !!Number(maxDist), !!Number(maxLot)].filter(Boolean).length}>
          <Switch title="Ask me before each trade" hint="We ask on Telegram. No answer in 5 minutes means no trade." on={askFirst} onChange={setAskFirst} />
          {!bankHalf && <Switch title={'Trade right away on "BUY NOW"'} hint="Enters with a safety stop loss, then uses the channel's own levels when they are posted." on={onNow} onChange={setOnNow} />}
          {!bankHalf && onNow && <NumberField title="Safety stop loss" unit="pips" hint="On gold, 100 pips is $10" value={safety} onChange={setSafety} />}
          <Switch title="Close my trade if the post is deleted" hint="Orders that haven't opened yet are always cancelled." on={onDelete} onChange={setOnDelete} />
          {!bankHalf && <Switch title="Use the lot size the channel posts" hint='For posts like "USE 0.05". Never more than your largest size.' on={chanLots} onChange={setChanLots} />}
          <NumberField title="Largest size for one signal" unit="lots" placeholder={c.rule?.max_lot ? String(c.rule.max_lot) : 'Auto'} hint="No signal goes above this" value={maxLot} onChange={setMaxLot} />
          <NumberField title="Skip if the price has moved" unit="pips" placeholder="Any" hint="Skips the signal when price is already further than this from its entry" value={maxDist} onChange={setMaxDist} />
          <NumberField title="Profit to keep when protecting" unit="pips" hint={'How far past your entry the stop loss goes after the first target, or when a post says "BE+"'} value={bePlus} onChange={setBePlus} />
        </MoreOptions>
        <ErrorNote>{err}</ErrorNote>
      </div>
      <div className="mt-3 grid grid-cols-[auto_1fr] gap-2">
        <Button
          variant="danger"
          onClick={async () => {
            if (!window.confirm(`Stop following ${c.title}? No new trades will be copied from it.`)) return
            await del(`channels/${c.id}`)
            qc.invalidateQueries({ queryKey: ['channels'] })
            onClose()
          }}
        >
          Remove
        </Button>
        <Button busy={busy} onClick={save}>
          Save
        </Button>
      </div>
      </>
      )}
    </Sheet>
  )
}

export default function Channels() {
  const q = useQuery({ queryKey: ['channels'], queryFn: () => api<{ channels: MyChannel[] }>('channels') })
  const [open, setOpen] = useState<MyChannel | null>(null)
  return (
    <Page
      title="Channels"
      right={
        <Link to="/start/channels?from=app" className="flex h-10 items-center gap-1 rounded-full bg-brand-soft px-4 text-sm font-semibold text-brand">
          <Plus className="size-4" /> Add
        </Link>
      }
    >
      {q.isLoading ? (
        <Spinner />
      ) : q.data?.channels.length ? (
        <Card className="py-1">
          <ul className="divide-y divide-line">
            {q.data.channels.map((c) => (
              <li key={c.id}>
                <button onClick={() => setOpen(c)} className="flex w-full items-center gap-3 py-3 text-left">
                  <Avatar title={c.title} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate font-semibold">{c.title}</span>
                    <span className="mt-0.5 flex flex-wrap items-center gap-1.5 text-sm text-ink-3">
                      {c.rule && !c.rule.enabled ? <Badge>Off</Badge> : c.rule && <Badge tone={MODE[c.rule.mode][1]}>{MODE[c.rule.mode][0]}</Badge>}
                      <span>{c.signals_7d ? `${c.signals_7d} signal${c.signals_7d === 1 ? '' : 's'} this week` : 'No signals this week'}{c.last_signal_at && `, last ${ago(c.last_signal_at)}`}</span>
                    </span>
                    {c.rule && <span className="mt-0.5 block text-sm text-ink-2">{protectionSummary(c.rule)}</span>}
                  </span>
                  <ChevronRight className="size-5 text-ink-3" />
                </button>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}
      {q.data?.channels.length ? (
        <p className="px-1 text-sm text-ink-3">Tap a channel to change its <b>trade size, stop loss and take profit</b>, or to test it.</p>
      ) : q.isLoading ? null : (
        <p className="rounded-3xl bg-surface-2 p-6 text-center text-ink-2">You're not copying any channel yet.</p>
      )}
      {open && <RuleSheet c={open} onClose={() => setOpen(null)} />}
    </Page>
  )
}
