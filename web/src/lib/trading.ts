import { useQuery } from '@tanstack/react-query'
import { api } from './api'

export type TradingAccount = {
  id: string; label: string; connected: boolean; metatrader: boolean
  kind: 'practice' | 'demo' | 'real' | 'unknown'
  detail: string | null; login: string | null; company: string | null
  balance: number | null; currency: string | null; open_profit: number | null
  channels: number; open_trades: number; closed_today: number
}
export type Trading = { mode: 'practice' | 'live' | 'mixed' | 'none'; watch_only: number; accounts: TradingAccount[] }

/** Practice or live, and each account's live numbers. MetaTrader reports about once a second. */
export const useTrading = () => useQuery({ queryKey: ['trading'], queryFn: () => api<Trading>('trading'), refetchInterval: 5_000 })

/** Shown next to an account's name, everywhere the same. */
export const KIND: Record<TradingAccount['kind'], { label: string; tone: 'brand' | 'warn' | 'neutral' } | null> = {
  practice: { label: 'Practice money', tone: 'brand' },
  demo: { label: 'Demo money', tone: 'brand' },
  real: { label: 'Real money', tone: 'warn' },
  unknown: null,
}
