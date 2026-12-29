import { ChevronRight, FileCog, Folder, Play } from 'lucide-react'
import type { ReactNode } from 'react'
import { Box, Hi, Win } from './GuideArt'

/*
 * Drawn pictures for the RiskGuard page. Setting names, defaults and the panel's texts and colours are
 * copied from RiskGuard 1.00's source: when the EA changes, change them here too.
 */

/** The data folder with the file in Experts. */
export function ArtFolder() {
  const side = (folder: string, file: string) => (
    <ul className="space-y-1">
      <li className="flex items-center gap-1.5"><ChevronRight className="size-3 rotate-90" /> <Folder className="size-3.5 text-gold" /> {folder}</li>
      <li className="ml-4 flex items-center gap-1.5"><ChevronRight className="size-3 rotate-90" /> <Folder className="size-3.5 text-gold" /> Experts</li>
      <li className="ml-10 flex items-center gap-1.5"><FileCog className="size-3.5 text-brand" /> <Hi>{file}</Hi></li>
    </ul>
  )
  return (
    <Win title="MetaTrader data folder">
      <div className="grid gap-4 sm:grid-cols-2">{side('MQL4', 'RiskGuard.ex4')}{side('MQL5', 'RiskGuard.ex5')}</div>
    </Win>
  )
}

export function ArtRiskNavigator() {
  return (
    <Win title="MetaTrader · Navigator">
      <ul className="space-y-1">
        <li className="flex items-center gap-1.5 text-ink-3"><ChevronRight className="size-3" /> Indicators</li>
        <li className="flex items-center gap-1.5"><ChevronRight className="size-3 rotate-90" /> <Folder className="size-3.5 text-gold" /> Expert Advisors</li>
        <li className="ml-6 flex items-center gap-1.5"><FileCog className="size-3.5 text-brand" /> <Hi>RiskGuard</Hi> <span className="text-ink-3">← drag onto one chart</span></li>
      </ul>
    </Win>
  )
}

export function ArtAllow() {
  return (
    <Win title="RiskGuard · Common tab">
      <div className="space-y-2">
        <Box><span><Hi>Allow Algo Trading</Hi> <span className="text-ink-3">(MT5)</span></span></Box>
        <Box><span><Hi>Allow live trading</Hi> <span className="text-ink-3">(MT4)</span></span></Box>
      </div>
      <p className="mt-3 border-t border-line pt-3 text-ink-3">Then in the toolbar at the top:</p>
      <div className="mt-2 flex flex-wrap items-center gap-2">
        {['Algo Trading', 'AutoTrading'].map((t, i) => (
          <span key={t} className="flex items-center gap-1.5">
            <span className="flex items-center gap-1 rounded-md border border-up/50 bg-up-soft px-2 py-0.5 font-semibold text-up ring-2 ring-gold"><Play className="size-3" fill="currentColor" /> {t}</span>
            <span className="text-ink-3">({i ? 'MT4' : 'MT5'})</span>
          </span>
        ))}
      </div>
    </Win>
  )
}

const INPUTS: { group: string; rows: [name: string, value: string, main?: boolean][] }[] = [
  { group: 'Loss limits', rows: [
    ['When a limit is reached', 'Close all trades and lock', true], ['Limits are in', 'Percent (%)', true], ['Daily loss limit (0 = off)', '3.0', true],
    ['Total loss limit (0 = off)', '8.0', true], ['Starting balance for total limit (0 = balance now)', '0.0', true], ['Warn at this % of a limit (0 = off)', '80'],
  ] },
  { group: 'Trading day', rows: [['Measure daily loss from', 'Balance at day start'], ['Reset hour (broker time, 0-23)', '0', true], ['Reset minute (0-59)', '0', true]] },
  { group: 'Trade rules', rows: [
    ['Max open trades (0 = off, closes newest)', '0', true], ['Max total lots (0 = off, closes newest)', '0.0', true], ['Warn if a trade has no stop loss after 1 min', 'true'],
  ] },
  { group: 'Lot size calculator', rows: [['Risk per trade, % of balance (0 = hide)', '1.0', true], ['Stop loss distance in points', '200', true]] },
]

/** The Inputs tab with the defaults; the settings the page explains are highlighted. */
export function ArtInputs() {
  return (
    <Win title="RiskGuard · Inputs tab">
      <div className="flex justify-between border-b border-line pb-1.5 font-semibold text-ink-3"><span>Variable</span><span>Value</span></div>
      {INPUTS.map((g) => (
        <div key={g.group}>
          <p className="pt-2.5 pb-1 font-bold text-ink">{g.group}</p>
          {g.rows.map(([name, value, main]) => (
            <div key={name} className="flex items-baseline justify-between gap-3 border-b border-line/60 py-1.5">
              <span>{name}</span>
              <span className="shrink-0 text-right">{main ? <Hi>{value}</Hi> : value}</span>
            </div>
          ))}
        </div>
      ))}
    </Win>
  )
}

const LIME = '#32cd32'

function Row({ label, value, bar }: { label: string; value: string; bar?: number }) {
  return (
    <div>
      <div className="flex justify-between gap-3"><span className="text-[#c0c0c0]">{label}</span><span>{value}</span></div>
      {bar !== undefined && (
        <div className="mt-1 h-[5px] bg-[#3c4048]"><div className="h-full" style={{ width: `${Math.min(bar, 100)}%`, background: bar >= 100 ? '#ff0000' : LIME }} /></div>
      )}
    </div>
  )
}

/** RiskGuard's panel on the chart, for an example 10,000 USD account on the default limits. */
export function ArtPanel({ locked }: { locked?: boolean }) {
  const caption: ReactNode = locked ? <>Daily limit hit: <b className="text-ink">LOCKED TODAY</b></> : <>Working: <b className="text-ink">ACTIVE</b></>
  return (
    <figure>
      <div className="space-y-2 bg-[#1c1f26] p-3 font-[Arial,sans-serif] text-[12px] leading-tight text-white shadow-card">
        <div className="flex justify-between"><span className="text-[13px]">RiskGuard</span><span style={{ color: locked ? '#ff0000' : LIME }}>{locked ? 'LOCKED TODAY' : 'ACTIVE'}</span></div>
        <Row label="Daily loss" value={`${locked ? '302.40' : '45.00'} / 300.00 USD`} bar={locked ? 100.8 : 15} />
        <Row label="Total loss" value={`${locked ? '302.40' : '45.00'} / 800.00 USD`} bar={locked ? 37.8 : 5.6} />
        <Row label="Open trades" value={locked ? '0  (0.00 lots)' : '1  (0.50 lots)'} />
        <Row label="Without stop loss" value="0" />
        <Row label="Daily reset in" value="9h 24m" />
        <Row label="Lots for 1.0% risk, 200 pt SL" value={locked ? '0.48' : '0.50'} />
      </div>
      <figcaption className="mt-2 text-sm text-ink-3">{caption}</figcaption>
    </figure>
  )
}
