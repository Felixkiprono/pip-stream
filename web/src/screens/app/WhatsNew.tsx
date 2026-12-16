import { Check } from 'lucide-react'
import { Page } from '../../components/AppShell'
import { Badge, Card } from '../../components/ui'
import { RELEASES } from '../../lib/releases'

const day = (d: string) => new Date(`${d}T12:00:00Z`).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' })

/** What changed in PipStream, newest first, in plain words. Entries live in lib/releases.ts. */
export default function WhatsNew() {
  return (
    <Page title="What's new">
      <p className="px-1 text-[15px] text-ink-2">The latest improvements to PipStream, newest first.</p>
      {RELEASES.map((r, i) => (
        <Card key={r.version} className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <Badge tone={i === 0 ? 'brand' : 'neutral'}>Version {r.version}</Badge>
            {i === 0 && <Badge tone="up">Latest</Badge>}
            <span className="text-sm text-ink-3">{day(r.date)}</span>
          </div>
          <h2 className="text-lg font-bold tracking-tight">{r.title}</h2>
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
