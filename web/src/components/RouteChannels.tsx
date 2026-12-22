import { ArrowRightLeft } from 'lucide-react'
import { useState } from 'react'
import { useTrading } from '../lib/trading'
import type { Broker } from '../lib/types'
import { SwitchSheet } from './TradingSwitch'
import { Button } from './ui'

/** Right after linking MetaTrader: channels still copy into Practice, so offer the switch there and then. */
export function RouteChannels({ broker, onDone }: { broker: Broker; onDone: () => void }) {
  const t = useTrading().data
  const [open, setOpen] = useState(false)
  const elsewhere = t?.accounts.filter((a) => a.id !== broker.id).reduce((n, a) => n + a.channels, 0) ?? 0
  if (!t || !elsewhere) return null
  return (
    <div className="space-y-3 rounded-2xl border-2 border-brand bg-brand-soft/40 p-4">
      <div className="flex items-start gap-3">
        <ArrowRightLeft className="mt-0.5 size-5 shrink-0 text-brand" />
        <div className="min-w-0 flex-1">
          <h3 className="font-semibold">Start copying into {broker.label}?</h3>
          <p className="text-sm text-ink-2">Your channels still copy into {t.mode === 'practice' ? 'practice money' : 'another account'}.</p>
        </div>
      </div>
      <div className="flex gap-2">
        <Button onClick={() => setOpen(true)}>Switch to this account</Button>
        <Button variant="soft" onClick={onDone}>Not now</Button>
      </div>
      {open && <SwitchSheet t={t} to="live" account={broker.id} onClose={() => setOpen(false)} onDone={onDone} />}
    </div>
  )
}
