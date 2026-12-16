import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { CheckCheck, ChevronLeft, ChevronRight, CircleAlert, CircleCheck, CircleSlash, Copy, Info, Mail, Megaphone, Plug, PlugZap } from 'lucide-react'
import { Link, useSearchParams } from 'react-router'
import { useEffect } from 'react'
import { Page } from '../../components/AppShell'
import { Button, Card, Spinner } from '../../components/ui'
import { api, post } from '../../lib/api'
import { ago } from '../../lib/format'
import type { Alert } from '../../lib/types'

const ICON: Record<string, [any, string]> = {
  trade_opened: [CircleCheck, 'text-up bg-up-soft'],
  trade_modified: [CircleCheck, 'text-brand bg-brand-soft'],
  trade_closed: [CircleCheck, 'text-brand bg-brand-soft'],
  position_closed: [CircleCheck, 'text-brand bg-brand-soft'],
  trade_failed: [CircleAlert, 'text-down bg-down-soft'],
  signal_skipped: [CircleSlash, 'text-warn bg-warn-soft'],
  levels_missing: [CircleAlert, 'text-warn bg-warn-soft'],
  stops_missing: [CircleAlert, 'text-down bg-down-soft'],
  signal_duplicate: [Copy, 'text-ink-2 bg-surface-2'],
  ea_offline: [Plug, 'text-down bg-down-soft'],
  ea_online: [PlugZap, 'text-up bg-up-soft'],
  message: [Megaphone, 'text-brand bg-brand-soft'],
  notice: [Mail, 'text-brand bg-brand-soft'],
}
const MESSAGE_KINDS = ['message', 'notice']
type Filter = 'all' | 'messages' | 'problems' | 'trades'
const FILTERS: [Filter, string][] = [['all', 'All'], ['messages', 'Messages'], ['problems', 'Problems'], ['trades', 'Trades']]
type Resp = { alerts: Alert[]; page: number; pages: number; total: number; unread: number; unread_by: Record<Exclude<Filter, 'all'>, number> }

/**
 * The Inbox: messages from the PipStream team and system notices, with every trade alert,
 * failed or skipped signal and MetaTrader notice. Messages stay unread until opened; trade
 * alerts count as read once the list is seen.
 */
export default function Alerts() {
  const qc = useQueryClient()
  // the page and filter live in the address (?page=2&filter=messages), so coming back from an item lands in the same place
  const [params, setParams] = useSearchParams()
  const page = Math.max(1, Number(params.get('page')) || 1)
  const filter = (FILTERS.find(([f]) => f === params.get('filter'))?.[0] ?? 'all') as Filter
  const q = useQuery({
    queryKey: ['alerts', filter, page],
    queryFn: () => api<Resp>(`alerts?page=${page}${filter !== 'all' ? `&filter=${filter}` : ''}`),
    placeholderData: keepPreviousData,
  })
  const refresh = () => Promise.all([qc.invalidateQueries({ queryKey: ['home'] }), qc.invalidateQueries({ queryKey: ['alerts'] })])
  const unreadAlerts = q.data ? q.data.unread - q.data.unread_by.messages : 0
  useEffect(() => {
    if (unreadAlerts > 0) post('alerts/read', { scope: 'alerts' }).then(() => qc.invalidateQueries({ queryKey: ['home'] }))
  }, [unreadAlerts, qc])
  const go = (p: number, f: Filter = filter) => {
    const next: Record<string, string> = {}
    if (p > 1) next.page = String(p)
    if (f !== 'all') next.filter = f
    setParams(next)
    window.scrollTo({ top: 0 })
  }
  const pages = q.data?.pages ?? 1
  const unreadMessages = q.data?.unread_by.messages ?? 0
  return (
    <Page
      title="Inbox"
      right={unreadMessages > 0 && (
        <Button variant="soft" onClick={() => post('alerts/read', { scope: 'all' }).then(refresh)}>
          <CheckCheck className="size-4" /> Mark all read
        </Button>
      )}
    >
      <div className="-mx-4 flex gap-2 overflow-x-auto px-4 md:mx-0 md:px-0" role="tablist" aria-label="Show">
        {FILTERS.map(([f, label]) => {
          const n = f === 'messages' ? unreadMessages : 0
          return (
            <button key={f} role="tab" aria-selected={filter === f} onClick={() => go(1, f)}
              className={clsx('flex shrink-0 items-center gap-1.5 rounded-full border px-3.5 py-1.5 text-sm font-semibold', filter === f ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2')}>
              {label}
              {n > 0 && <span className="min-w-4 rounded-full bg-down px-1 text-center text-[10px] leading-4 text-white tabular">{n > 9 ? '9+' : n}</span>}
            </button>
          )
        })}
      </div>
      {q.isLoading ? (
        <Spinner />
      ) : q.data?.alerts.length ? (
        <Card className="py-1">
          <ul className="divide-y divide-line">
            {q.data.alerts.map((a) => {
              const [Icon, tone] = ICON[a.kind] ?? [Info, 'text-ink-2 bg-surface-2']
              const isMsg = MESSAGE_KINDS.includes(a.kind)
              return (
                <li key={a.id}>
                  <Link to={`/app/alerts/${a.id}`} className="-mx-2 flex items-center gap-3 rounded-2xl px-2 py-3 hover:bg-surface-2 active:bg-surface-2">
                  <span className={clsx('relative grid size-10 shrink-0 place-items-center rounded-2xl', tone)}>
                    <Icon className="size-5" />
                    {!a.read && isMsg && <span className="absolute -top-0.5 -right-0.5 size-3 rounded-full border-2 border-surface bg-down" aria-label="Unread" />}
                  </span>
                  <span className="min-w-0 flex-1">
                    <span className="flex items-baseline justify-between gap-2">
                      <span className={clsx('font-semibold', !a.read && 'text-brand')}>{a.title}</span>
                      <span className="shrink-0 text-xs text-ink-3">{ago(a.at)}</span>
                    </span>
                    {isMsg && <span className="block text-xs font-semibold text-ink-3">From {a.from ?? 'PipStream'}</span>}
                    <span className={clsx('block text-sm text-ink-2 tabular', isMsg && 'line-clamp-2')}>{a.body}</span>
                  </span>
                  <ChevronRight className="size-5 shrink-0 text-ink-3" />
                  </Link>
                </li>
              )
            })}
          </ul>
          {pages > 1 && (
            <nav aria-label="Inbox pages" className="flex items-center justify-between gap-2 border-t border-line py-3">
              <Button variant="soft" disabled={page <= 1 || q.isFetching} onClick={() => go(page - 1)}>
                <ChevronLeft className="size-4" /> Newer
              </Button>
              <span className="text-sm text-ink-3 tabular">Page {q.data?.page ?? page} of {pages}</span>
              <Button variant="soft" disabled={page >= pages || q.isFetching} onClick={() => go(page + 1)}>
                Older <ChevronRight className="size-4" />
              </Button>
            </nav>
          )}
        </Card>
      ) : (
        <p className="rounded-3xl bg-surface-2 p-6 text-center text-ink-2">
          {filter === 'messages' ? 'Messages and guides from the PipStream team show up here.'
            : filter === 'problems' ? 'No problems. Failed or skipped signals and MetaTrader going offline would show up here.'
            : 'Messages from the team, every copied trade, close and skipped signal show up here.'}
        </p>
      )}
    </Page>
  )
}
