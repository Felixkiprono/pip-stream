import { Check } from 'lucide-react'
import { Page } from '../../components/AppShell'
import { BetaPill } from '../../components/Plan'
import { Badge, Card } from '../../components/ui'
import { RELEASES } from '../../lib/releases'

const day = (d: string) => new Date(`${d}T12:00:00Z`).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' })

/** What changed in PipStream, newest first, in plain words. Entries live in lib/releases.ts. */
export default function WhatsNew() {
  return (
    <Page title="What's new" back="/app/settings" right={<BetaPill className="md:hidden" />}>
      {RELEASES.map((r, i) => (
        <Card key={r.version} className="space-y-3">
          <div>
            <h2 className="flex items-center gap-2 text-lg font-bold tracking-tight">{r.title}{i === 0 && <Badge tone="brand">Latest</Badge>}</h2>
            <p className="text-sm text-ink-3">Beta {r.version} · {day(r.date)}</p>
          </div>
          <ul className="space-y-2 text-[15px] text-ink-2">
            {r.items.map((t) => (
              <li key={t} className="flex gap-2">
                <Check className="mt-0.5 size-4 shrink-0 text-up" aria-hidden />
                <span>{t}</span>
              </li>
            ))}
          </ul>
        </Card>
      ))}
    </Page>
  )
}
