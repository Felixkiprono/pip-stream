import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronRight, Plus, Zap } from 'lucide-react'
import { useState } from 'react'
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

function RuleSheet({ c, onClose, initialTab = 'settings' }: { c: MyChannel; onClose: () => void; initialTab?: 'settings' | 'test' }) {
  const [tab, setTab] = useState(initialTab)
  const qc = useQueryClient()
  const styles = useQuery({ queryKey: ['styles'], queryFn: () => api<{ styles: Style[] }>('styles') })
  const brokers = useQuery({ queryKey: ['brokers'], queryFn: () => api<{ brokers: Broker[] }>('brokers') })
  const [style, setStyle] = useState<Rule['style']>(c.rule?.style ?? 'balanced')
  const [broker, setBroker] = useState(c.rule?.broker_account_id ?? '')
  const [live, setLive] = useState(c.rule?.mode === 'live')
  const [enabled, setEnabled] = useState(c.rule?.enabled ?? true)
  const [askFirst, setAskFirst] = useState(!!c.rule?.limits?.confirm_first)
  const [onNow, setOnNow] = useState(!!c.rule?.limits?.enter_on_now)
  const [safety, setSafety] = useState(String(c.rule?.limits?.safety_sl_pips ?? 100))
  const [bePlus, setBePlus] = useState(String(c.rule?.limits?.be_plus_pips ?? 10))
  const [lots, setLots] = useState(String(c.rule?.fixed_lots ?? '0.01'))
  const lim = c.rule?.limits ?? {}
  const [beTp1, setBeTp1] = useState(!!lim.be_after_tp1)
  const [trail, setTrail] = useState(lim.trail_pips ? String(lim.trail_pips) : '')
  const [onDelete, setOnDelete] = useState(lim.on_delete === 'close')
  const [chanLots, setChanLots] = useState(!lim.ignore_channel_lots)
  const [maxDist, setMaxDist] = useState(lim.max_entry_pips ? String(lim.max_entry_pips) : '')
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
        <div className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 p-3">
          <span>
            <span className="block font-semibold">Ask me before each trade</span>
            <span className="block text-sm text-ink-3">The PipStream bot asks "Copy it?" on Telegram. No answer in 5 minutes: skipped.</span>
          </span>
          <Toggle on={askFirst} onChange={setAskFirst} label="Ask me before each trade" />
        </div>
        <div className="space-y-3 rounded-2xl bg-surface-2 p-3">
          <div className="flex items-center justify-between gap-3">
            <span>
              <span className="block font-semibold">Enter on "BUY NOW" / "SELL NOW"</span>
              <span className="block text-sm text-ink-3">
                When the channel posts only the direction first, buy or sell straight away with a safety stop loss. Its SL/TP post then sets the real levels.
                If none comes within 3 minutes, the trade keeps the safety stop loss and we tell you.
              </span>
            </span>
            <Toggle on={onNow} onChange={setOnNow} label='Enter on "BUY NOW"' />
          </div>
          {onNow && (
            <div className="grid grid-cols-2 gap-3">
              <label className="text-sm">
                <span className="mb-1 block font-semibold">Safety stop loss</span>
                <span className="flex items-center gap-2">
                  <input inputMode="decimal" className="h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand" value={safety} onChange={(e) => setSafety(e.target.value.replace(/[^\d.]/g, ''))} aria-label="Safety stop loss in pips" />
                  <span className="text-ink-3">pips</span>
                </span>
                <span className="mt-1 block text-ink-3">Gold: 100 pips = $10 of price</span>
              </label>
              <label className="text-sm">
                <span className="mb-1 block font-semibold">"BE+" keeps</span>
                <span className="flex items-center gap-2">
                  <input inputMode="decimal" className="h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand" value={bePlus} onChange={(e) => setBePlus(e.target.value.replace(/[^\d.]/g, ''))} aria-label="BE plus buffer in pips" />
                  <span className="text-ink-3">pips</span>
                </span>
                <span className="mt-1 block text-ink-3">profit when the channel says BE+</span>
              </label>
            </div>
          )}
        </div>
        <div className="space-y-3 rounded-2xl bg-surface-2 p-3">
          <p className="font-semibold">Manage my trades</p>
          <div className="flex items-center justify-between gap-3">
            <span>
              <span className="block font-semibold">Break-even after TP1</span>
              <span className="block text-sm text-ink-3">When TP1 is hit, the other trades of that signal move their stop loss to entry plus your BE+ pips.</span>
            </span>
            <Toggle on={beTp1} onChange={setBeTp1} label="Break-even after TP1" />
          </div>
          <div className="flex items-center justify-between gap-3">
            <span>
              <span className="block font-semibold">Close when the channel deletes the post</span>
              <span className="block text-sm text-ink-3">Unfilled limit orders are always cancelled. On: running trades are closed too.</span>
            </span>
            <Toggle on={onDelete} onChange={setOnDelete} label="Close when the channel deletes the post" />
          </div>
          <div className="grid grid-cols-2 gap-3">
            <label className="text-sm">
              <span className="mb-1 block font-semibold">Trailing stop</span>
              <span className="flex items-center gap-2">
                <input inputMode="decimal" placeholder="Off" className="h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand" value={trail} onChange={(e) => setTrail(e.target.value.replace(/[^\d.]/g, ''))} aria-label="Trailing stop in pips" />
                <span className="text-ink-3">pips</span>
              </span>
              <span className="mt-1 block text-ink-3">Follows price at this distance once in profit. Gold: 50 pips = $5</span>
            </label>
            <label className="text-sm">
              <span className="mb-1 block font-semibold">Max distance from entry</span>
              <span className="flex items-center gap-2">
                <input inputMode="decimal" placeholder="Any" className="h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand" value={maxDist} onChange={(e) => setMaxDist(e.target.value.replace(/[^\d.]/g, ''))} aria-label="Max distance from entry in pips" />
                <span className="text-ink-3">pips</span>
              </span>
              <span className="mt-1 block text-ink-3">Skip the signal if price has already moved further than this from its entry</span>
            </label>
          </div>
        </div>
        <div>
          <p className="mb-2 text-sm font-semibold text-ink-3">Trade size</p>
          <StylePicker value={style} onChange={setStyle} styles={styles.data?.styles ?? []} />
          <div className="mt-3 flex items-center justify-between gap-3 rounded-2xl bg-surface-2 p-3">
            <span>
              <span className="block font-semibold">Use the lot size the channel posts</span>
              <span className="block text-sm text-ink-3">When a post says "USE 0.05", trade 0.05 lots, never more than your max lot.</span>
            </span>
            <Toggle on={chanLots} onChange={setChanLots} label="Use the lot size the channel posts" />
          </div>
          {style === 'fixed' && (
            <label className="mt-3 block text-sm">
              <span className="mb-1 block font-semibold">Lot size per signal</span>
              <span className="flex items-center gap-2">
                <input inputMode="decimal" className="h-11 w-full rounded-xl border border-line bg-surface px-3 text-[16px] outline-none focus:border-brand" value={lots} onChange={(e) => setLots(e.target.value.replace(/[^\d.]/g, ''))} aria-label="Lot size per signal" />
                <span className="text-ink-3">lots</span>
              </span>
              <span className="mt-1 block text-ink-3">Split across the channel's TPs: 0.03 gives three 0.01 trades (TP1, TP2, runner).</span>
            </label>
          )}
        </div>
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
                  </span>
                  <ChevronRight className="size-5 text-ink-3" />
                </button>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}
      {q.data?.channels.length ? (
        <p className="px-1 text-sm text-ink-3">Want to check a channel copies properly? Tap it, then <b>Test this channel</b>.</p>
      ) : q.isLoading ? null : (
        <p className="rounded-3xl bg-surface-2 p-6 text-center text-ink-2">You're not copying any channel yet.</p>
      )}
      {open && <RuleSheet c={open} onClose={() => setOpen(null)} />}
    </Page>
  )
}
