import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronRight, Plus, SlidersHorizontal, Zap } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { Page } from '../../components/AppShell'
import { ChannelCheck } from '../../components/ChannelCheck'
import { Sheet } from '../../components/Install'
import { Avatar, Badge, Button, Card, ErrorNote, Spinner, Toggle } from '../../components/ui'
import { api, del } from '../../lib/api'
import { saveRule } from '../../lib/rules'
import { ago } from '../../lib/format'
import type { Broker, MyChannel, Rule, Style } from '../../lib/types'
import { StylePicker } from '../onboarding/Style'

const MODE: Record<Rule['mode'], [string, 'brand' | 'warn' | 'up']> = {
  paper: ['Practice', 'brand'],
  shadow: ['Watch only', 'warn'],
  live: ['Live', 'up'],
}

const INPUT = 'h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand'
const num = (v: string) => v.replace(/[^\d.]/g, '')

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="space-y-3 rounded-2xl bg-surface-2 p-3">
      <h3 className="font-semibold">{title}</h3>
      {children}
    </section>
  )
}

function Switch({ title, hint, on, onChange }: { title: string; hint: string; on: boolean; onChange: (v: boolean) => void }) {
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

function NumberField({ title, unit, hint, value, onChange, placeholder }: { title: string; unit: string; hint: string; value: string; onChange: (v: string) => void; placeholder?: string }) {
  return (
    <label className="text-sm">
      <span className="mb-1 block font-medium">{title}</span>
      <span className="flex items-center gap-2">
        <input inputMode="decimal" placeholder={placeholder} className={INPUT} value={value} onChange={(e) => onChange(num(e.target.value))} aria-label={`${title} in ${unit}`} />
        <span className="text-ink-3">{unit}</span>
      </span>
      <span className="mt-1 block text-ink-3">{hint}</span>
    </label>
  )
}

/** A one-line summary of a channel's protection settings, shown in the list so they're never hidden. */
export function protectionSummary(r: Rule | null): string {
  if (!r) return ''
  const l = r.limits ?? {}
  return [
    l.require_sl === false ? 'SL optional' : 'SL required',
    l.be_after_tp1 ? 'BE after TP1' : null,
    l.trail_pips ? `trail ${l.trail_pips} pips` : null,
    l.max_open_trades ? `max ${l.max_open_trades} open` : null,
  ].filter(Boolean).join(' · ')
}

function RuleSheet({ c, onClose, initialTab = 'settings' }: { c: MyChannel; onClose: () => void; initialTab?: 'settings' | 'test' }) {
  const [tab, setTab] = useState(initialTab)
  const qc = useQueryClient()
  const styles = useQuery({ queryKey: ['styles'], queryFn: () => api<{ styles: Style[] }>('styles') })
  const brokers = useQuery({ queryKey: ['brokers'], queryFn: () => api<{ brokers: Broker[] }>('brokers') })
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
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  const selected = brokers.data?.brokers.find((b) => b.id === broker)
  const isPaper = selected?.connector === 'paper'

  async function save() {
    setBusy(true)
    setErr('')
    try {
      const saved = await saveRule(c.id, {
        style: style === 'custom' ? 'balanced' : style, broker_account_id: broker || undefined, live: live && !isPaper, enabled, confirm_first: askFirst,
        enter_on_now: onNow, safety_sl_pips: Number(safety) || 100, be_plus_pips: bePlus === '' ? 10 : Number(bePlus),
        be_after_tp1: beTp1, trail_pips: Number(trail) || null, close_on_delete: onDelete, max_entry_pips: Number(maxDist) || null, ignore_channel_lots: !chanLots,
        require_sl: requireSl, max_open_trades: Math.round(Number(maxOpen)) || null, max_daily_loss: Number(dailyLoss) || null,
        max_lot: Number(maxLot) > 0 ? Number(maxLot) : null,
        ...(style === 'fixed' ? { fixed_lots: Math.max(Number(lots) || 0.01, 0.01) } : {}),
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
              {selected?.money?.kind === 'demo' ? 'Copy into this demo account (demo money only)' : 'Live trading: real orders with real money'}
            </span>
            <Toggle on={live} onChange={setLive} label="Live trading" />
          </div>
        )}

        <Section title="Stop loss and take profit">
          <Switch title="Require a stop loss" hint="Skip signals that come without a stop loss. Recommended." on={requireSl} onChange={setRequireSl} />
          <Switch title="Break-even after TP1" hint="When TP1 is hit, the other trades of that signal move their stop loss to entry plus your BE+ pips." on={beTp1} onChange={setBeTp1} />
          <div className="grid grid-cols-2 gap-3">
            <NumberField title={'"BE+" keeps'} unit="pips" hint="profit kept when moving to break-even" value={bePlus} onChange={setBePlus} />
            <NumberField title="Trailing stop" unit="pips" placeholder="Off" hint="Follows price once in profit. Gold: 50 pips = $5" value={trail} onChange={setTrail} />
          </div>
          <NumberField title="Max distance from entry" unit="pips" placeholder="Any" hint="Skip the signal if price has already moved further than this from its entry" value={maxDist} onChange={setMaxDist} />
        </Section>

        <Section title="Trade size and positions">
          <StylePicker value={style} onChange={setStyle} styles={styles.data?.styles ?? []} />
          {style === 'fixed' && (
            <NumberField title="Lot size per signal" unit="lots" hint="Split across the channel's TPs: 0.03 gives three 0.01 trades (TP1, TP2, runner)." value={lots} onChange={setLots} />
          )}
          <Switch title="Use the lot size the channel posts" hint='When a post says "USE 0.05", trade 0.05 lots, never more than your max lot.' on={chanLots} onChange={setChanLots} />
          <div className="grid grid-cols-2 gap-3">
            <NumberField title="Max lot" unit="lots" placeholder={c.rule?.max_lot ? String(c.rule.max_lot) : 'Style default'} hint="Largest size for one signal" value={maxLot} onChange={setMaxLot} />
            <NumberField title="Max open trades" unit="signals" placeholder={lim.max_open_trades ? String(lim.max_open_trades) : 'Style default'} hint="New signals are skipped until one closes" value={maxOpen} onChange={setMaxOpen} />
          </div>
          <NumberField title="Daily loss limit" unit="account currency" placeholder="Off" hint="Stop opening new trades for the day once today's loss reaches this" value={dailyLoss} onChange={setDailyLoss} />
        </Section>

        <Section title="When the channel">
          <Switch title={'Posts "BUY NOW" / "SELL NOW" first'} hint="Enter straight away with a safety stop loss. The SL/TP post then sets the real levels; if none comes in 3 minutes we tell you." on={onNow} onChange={setOnNow} />
          {onNow && <NumberField title="Safety stop loss" unit="pips" hint="Gold: 100 pips = $10 of price" value={safety} onChange={setSafety} />}
          <Switch title="Deletes a post" hint="Unfilled orders are always cancelled. On: running trades are closed too." on={onDelete} onChange={setOnDelete} />
          <Switch title="Ask me before each trade" hint='The PipStream bot asks "Copy it?" on Telegram. No answer in 5 minutes: skipped.' on={askFirst} onChange={setAskFirst} />
        </Section>
        <ErrorNote>{err}</ErrorNote>
      </div>
      <div className="mt-3 grid grid-cols-[auto_1fr] gap-2">
        <Button
          variant="danger"
          onClick={async () => {
            await del(`channels/${c.id}`)
            qc.invalidateQueries({ queryKey: ['channels'] })
            onClose()
          }}
        >
          Stop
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
                    <span className="flex flex-wrap items-center gap-1.5 text-sm text-ink-3">
                      {c.rule && !c.rule.enabled ? <Badge>Off</Badge> : c.rule && <Badge tone={MODE[c.rule.mode][1]}>{MODE[c.rule.mode][0]}</Badge>}
                      {c.rule && <span className="capitalize">{c.rule.style}</span>}
                      <span>· {c.signals_7d} signals this week</span>
                      {c.last_signal_at && <span>· last {ago(c.last_signal_at)}</span>}
                    </span>
                    {c.rule && <span className="mt-0.5 flex items-center gap-1 text-sm text-ink-2"><SlidersHorizontal className="size-3.5" /> {protectionSummary(c.rule)}</span>}
                  </span>
                  <ChevronRight className="size-5 text-ink-3" />
                </button>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}
      {q.data?.channels.length ? (
        <p className="px-1 text-sm text-ink-3">Tap a channel to set its <b>stop loss, take profit and trade size</b>, or to <b>test</b> that it copies properly.</p>
      ) : q.isLoading ? null : (
        <p className="rounded-3xl bg-surface-2 p-6 text-center text-ink-2">You're not copying any channel yet.</p>
      )}
      {open && <RuleSheet c={open} onClose={() => setOpen(null)} />}
    </Page>
  )
}
