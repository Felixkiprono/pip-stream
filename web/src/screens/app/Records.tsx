import { ChevronRight, CircleSlash, Download, Layers, RadioTower, ScrollText } from 'lucide-react'
import { Link } from 'react-router'
import { Page } from '../../components/AppShell'
import { Card } from '../../components/ui'

const PAGES = [
  { to: '/app/parsing-log', icon: CircleSlash, title: 'Posts not copied', sub: 'What we left alone, and why' },
  { to: '/app/signal-log', icon: RadioTower, title: 'All signals', sub: 'Every signal and what happened to it' },
  { to: '/app/trade-log', icon: ScrollText, title: 'All trades', sub: 'Entry, exit and profit for each trade' },
  { to: '/app/position-log', icon: Layers, title: 'Trades by signal', sub: 'Which trades came from which signal' },
  { to: '/app/activity', icon: Download, title: 'Search and download', sub: 'Filter by date or market, save a file' },
]

/** The detailed records in one place, for the few times someone needs them. */
export default function Records() {
  return (
    <Page title="History" back="/app/settings">
      <Card className="py-0">
        <ul className="divide-y divide-line">
          {PAGES.map(({ to, icon: Icon, title, sub }) => (
            <li key={to}>
              <Link to={to} className="flex items-center gap-3 py-3">
                <span className="grid size-10 shrink-0 place-items-center rounded-2xl bg-surface-2 text-ink-2"><Icon className="size-5" /></span>
                <span className="min-w-0 flex-1"><span className="block font-semibold">{title}</span><span className="block text-sm text-ink-3">{sub}</span></span>
                <ChevronRight className="size-5 text-ink-3" />
              </Link>
            </li>
          ))}
        </ul>
      </Card>
    </Page>
  )
}
