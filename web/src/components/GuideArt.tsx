import clsx from 'clsx'
import { Check, ChevronRight, Folder, Play, Square } from 'lucide-react'
import type { ReactNode } from 'react'
import { Mark } from './ui'

/*
 * Drawn pictures of the MetaTrader 5 and Telegram screens the setup guide talks about. Simplified on
 * purpose: they show where to click, with the important bit highlighted, and work in light and dark.
 */

export function Win({ title, children, className }: { title: string; children: ReactNode; className?: string }) {
  return (
    <figure className={clsx('overflow-hidden rounded-xl border border-line bg-surface text-[12px] shadow-card', className)}>
      <div className="flex items-center gap-1.5 border-b border-line bg-surface-2 px-3 py-1.5">
        <span className="size-2.5 rounded-full bg-down/70" />
        <span className="size-2.5 rounded-full bg-warn/70" />
        <span className="size-2.5 rounded-full bg-up/70" />
        <span className="ml-2 truncate text-[11px] font-semibold text-ink-3">{title}</span>
      </div>
      <div className="p-3">{children}</div>
    </figure>
  )
}

/** The highlighted thing to click or check. */
export function Hi({ children, className }: { children: ReactNode; className?: string }) {
  return <span className={clsx('rounded-md bg-gold-soft px-1 font-semibold text-ink ring-2 ring-gold', className)}>{children}</span>
}

export function Box({ on = true, children }: { on?: boolean; children: ReactNode }) {
  return (
    <span className="flex items-center gap-2">
      <span className={clsx('grid size-3.5 shrink-0 place-items-center rounded-[3px] border', on ? 'border-brand bg-brand text-white' : 'border-line')}>{on && <Check className="size-2.5" strokeWidth={3} />}</span>
      {children}
    </span>
  )
}

/** Telegram → New Channel → Private. */
export function ArtTgChannel() {
  return (
    <Win title="Telegram · New Channel">
      <div className="space-y-2">
        <p className="font-semibold">Channel type</p>
        <span className="flex items-center gap-2"><span className="grid size-3.5 place-items-center rounded-full border-2 border-brand"><span className="size-1.5 rounded-full bg-brand" /></span><Hi>Private channel</Hi></span>
        <span className="flex items-center gap-2 text-ink-3"><span className="size-3.5 rounded-full border-2 border-line" />Public channel</span>
        <p className="pt-1 text-ink-3">Name it <b className="text-ink">My Test Channel</b>. Only you are in it.</p>
      </div>
    </Win>
  )
}

/** PowerShell / Terminal with the one-line command pasted. */
export function ArtTerminal() {
  return (
    <figure className="overflow-hidden rounded-xl border border-line bg-[#0b1220] font-mono text-[11.5px] text-[#d7e0f2] shadow-card">
      <div className="flex items-center gap-1.5 border-b border-white/10 px-3 py-1.5 font-sans text-[11px] font-semibold text-white/60">
        <span className="size-2.5 rounded-full bg-[#ff6b74]" /><span className="size-2.5 rounded-full bg-[#f2b14a]" /><span className="size-2.5 rounded-full bg-[#2fd296]" />
        <span className="ml-2">PowerShell / Terminal</span>
      </div>
      <div className="space-y-1 p-3 leading-relaxed">
        <p><span className="text-[#2fd296]">&gt;</span> <span className="rounded bg-[#ffc940]/20 px-1 text-[#ffd25a]">paste your command here, press Enter</span></p>
        <p className="text-white/60">✓ PipStream EA 1.17 installed in MetaTrader 5</p>
        <p className="text-white/60">✓ PipStream allowed in Expert Advisors</p>
        <p className="text-white/60">✓ MetaTrader 5 reopened with PipStream on a chart</p>
        <p className="text-[#2fd296]">✓ Linked to your PipStream account</p>
      </div>
    </figure>
  )
}

/** Tools → Options → Expert Advisors. */
export function ArtOptions({ url }: { url: string }) {
  return (
    <Win title="MetaTrader 5 · Tools → Options">
      <div className="mb-2 flex gap-3 border-b border-line pb-1.5 text-[11px] text-ink-3">
        <span>Server</span><span>Charts</span><span>Trade</span><span className="border-b-2 border-brand font-semibold text-ink">Expert Advisors</span>
      </div>
      <div className="space-y-1.5">
        <Box><Hi>Allow algorithmic trading</Hi></Box>
        <Box on={false}><span className="text-ink-3">Disable algorithmic trading when the account has been changed</span></Box>
        <Box><Hi>Allow WebRequest for listed URL:</Hi></Box>
        <div className="ml-5 rounded-md border border-line bg-bg px-2 py-1 font-mono text-[11px]"><Hi className="font-mono">{url}</Hi></div>
      </div>
      <div className="mt-3 flex justify-end gap-2 text-[11px]"><span className="rounded-md bg-brand px-3 py-1 font-semibold text-white">OK</span><span className="rounded-md border border-line px-3 py-1">Cancel</span></div>
    </Win>
  )
}

/** Navigator → Expert Advisors → PipStream, dragged onto a chart. */
export function ArtNavigator() {
  return (
    <Win title="MetaTrader 5 · Navigator">
      <ul className="space-y-1">
        <li className="flex items-center gap-1.5 text-ink-3"><ChevronRight className="size-3" /> Accounts</li>
        <li className="flex items-center gap-1.5 text-ink-3"><ChevronRight className="size-3" /> Indicators</li>
        <li className="flex items-center gap-1.5"><ChevronRight className="size-3 rotate-90" /> <Folder className="size-3.5 text-gold" /> Expert Advisors</li>
        <li className="ml-6 flex items-center gap-1.5"><Mark size={14} /> <Hi>PipStream</Hi> <span className="text-ink-3">← drag onto a chart</span></li>
        <li className="ml-6 text-ink-3">Examples</li>
      </ul>
      <p className="mt-2 border-t border-line pt-2 text-[11px] text-ink-3">Not listed? Right-click <b className="text-ink">Expert Advisors → Refresh</b>.</p>
    </Win>
  )
}

/** The chart once PipStream is running: Algo Trading on, the code in gold, version top left. */
export function ArtChart({ code = '739 214', version = '1.17' }: { code?: string; version?: string }) {
  return (
    <Win title="MetaTrader 5 · XAUUSD, H1">
      <div className="mb-2 flex items-center gap-2 text-[11px]">
        <span className="flex items-center gap-1 rounded-md border border-up/50 bg-up-soft px-2 py-0.5 font-semibold text-up ring-2 ring-gold"><Play className="size-3" fill="currentColor" /> Algo Trading</span>
        <span className="text-ink-3">← must be green</span>
      </div>
      <div className="relative h-36 overflow-hidden rounded-lg bg-bg">
        <span className="absolute top-1.5 left-2 font-mono text-[10.5px]"><Hi className="font-mono">PipStream {version}</Hi> <span className="text-ink-3">· waiting for pairing</span></span>
        <svg viewBox="0 0 300 100" preserveAspectRatio="none" className="absolute inset-x-0 bottom-0 h-24 w-full opacity-60" aria-hidden>
          {[12, 30, 22, 40, 34, 52, 46, 60, 55, 70, 64, 78, 72, 84].map((y, i) => (
            <g key={i}>
              <line x1={10 + i * 20} x2={10 + i * 20} y1={100 - y - 14} y2={100 - y + 6} stroke="var(--ink-3)" strokeWidth="1" />
              <rect x={5 + i * 20} y={100 - y - 8} width="10" height="10" fill={i % 3 === 1 ? 'var(--down)' : 'var(--up)'} />
            </g>
          ))}
        </svg>
        <span className="absolute inset-0 grid place-items-center">
          <span className="rounded-lg bg-bg/80 px-3 py-1 text-center">
            <span className="block text-[10px] text-ink-3">PipStream pairing code</span>
            <span className="block font-mono text-[26px] font-black tracking-widest text-gold">{code}</span>
          </span>
        </span>
      </div>
    </Win>
  )
}

/** PipStream's Brokers page once linked. */
export function ArtConnected() {
  return (
    <Win title="PipStream · Brokers">
      <div className="flex items-center gap-2 rounded-lg border border-up/40 bg-up-soft p-2">
        <Square className="size-3.5 fill-up text-up" />
        <span className="flex-1">
          <span className="block font-semibold text-up">Connected</span>
          <span className="block text-[11px] text-ink-2">MetaTrader 5 · Demo · 10,000.00 USD</span>
        </span>
      </div>
    </Win>
  )
}
