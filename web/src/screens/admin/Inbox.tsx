import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { Eye, Mail, Send } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { Badge, Button, Card, Field, Spinner, Toggle } from '../../components/ui'
import { api, post } from '../../lib/api'
import { ago } from '../../lib/format'
import { H } from './Admin'

type Audience = { id: string; label: string; count: number }
type Campaign = {
  id: number; audience: string; user_email: string | null; title: string; body: string; link_url: string | null; link_label: string | null
  telegram: boolean; total: number; delivered: number; read: number; created_at: string; finished_at: string | null
}

/** Superadmin: write a message into customers' in-app Inbox (one customer, a group, or everyone). */
export default function AdminInbox() {
  const [params] = useSearchParams()
  const q = useQuery({ queryKey: ['admin', 'inbox'], queryFn: () => api<{ audiences: Audience[]; campaigns: Campaign[] }>('admin/inbox'), refetchInterval: 10000 })
  const [audience, setAudience] = useState(params.get('user') ? 'one' : 'all')
  const [user, setUser] = useState(params.get('user') ?? '')
  const [title, setTitle] = useState('')
  const [body, setBody] = useState('')
  const [linkUrl, setLinkUrl] = useState('')
  const [linkLabel, setLinkLabel] = useState('')
  const [telegram, setTelegram] = useState(false)
  const [busy, setBusy] = useState('')
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null)
  const aud = q.data?.audiences.find((a) => a.id === audience)
  const label = (id: string) => (id === 'one' ? 'One customer' : q.data?.audiences.find((a) => a.id === id)?.label ?? id)
  const ready = title.trim().length >= 3 && body.trim().length >= 3 && (audience !== 'one' || user.trim().length > 2)

  async function send(test: boolean) {
    const who = audience === 'one' ? user.trim() : `${aud?.count ?? 0} customers (${aud?.label})`
    if (!test && !confirm(`Put this in the Inbox of ${who}${telegram ? ', and send it on Telegram where connected' : ''}? It can't be taken back.`)) return
    setBusy(test ? 'test' : 'send')
    setMsg(null)
    try {
      await post('admin/inbox', { audience, user: audience === 'one' ? user.trim() : null, title, body, link_url: linkUrl.trim() || null, link_label: linkLabel.trim() || null, telegram, test })
      setMsg({ ok: true, text: test ? 'Preview is in your own Inbox (open the app).' : 'Sent. It shows below with how many have read it.' })
      if (!test) { setTitle(''); setBody(''); setLinkUrl(''); setLinkLabel('') }
      q.refetch()
    } catch (e) {
      setMsg({ ok: false, text: (e as Error).message })
    } finally {
      setBusy('')
    }
  }

  return (
    <>
      <H>Inbox messages</H>
      <Card className="space-y-3">
        <span className="flex items-center gap-2 font-semibold"><Mail className="size-4" /> New message</span>
        <p className="text-sm text-ink-2">Lands in the customer's Inbox in the app with an unread badge. Guides, news, maintenance, a note to one person.</p>
        <div className="flex flex-wrap gap-2">
          <Chip on={audience === 'one'} onClick={() => setAudience('one')}>One customer</Chip>
          {q.data?.audiences.map((a) => (
            <Chip key={a.id} on={audience === a.id} onClick={() => setAudience(a.id)}>
              {a.label} <span className="tabular opacity-70">{a.count}</span>
            </Chip>
          ))}
        </div>
        {audience === 'one' && <Field label="Customer email" value={user} onChange={(e) => setUser(e.target.value)} placeholder="name@example.com" type="email" />}
        <Field label="Title" value={title} onChange={(e) => setTitle(e.target.value)} maxLength={120} placeholder="A simple guide to your first copied trade" />
        <label className="block">
          <span className="mb-1.5 block text-sm font-semibold">Message</span>
          <textarea value={body} rows={6} maxLength={4000} onChange={(e) => setBody(e.target.value)} placeholder="Hi! Here's how to…"
            className="w-full rounded-2xl border border-line bg-surface px-4 py-3 text-[16px] outline-none transition placeholder:text-ink-3 focus:border-brand focus:ring-4 focus:ring-brand/15" />
        </label>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Button link (optional)" value={linkUrl} onChange={(e) => setLinkUrl(e.target.value)} placeholder="/app/guide or https://…" />
          <Field label="Button text" value={linkLabel} onChange={(e) => setLinkLabel(e.target.value)} maxLength={40} placeholder="Open the guide" />
        </div>
        <div className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 px-4 py-3">
          <span className="text-sm"><span className="block font-semibold">Also send on Telegram</span><span className="text-ink-2">Only to customers who connected @pip_stream_bot.</span></span>
          <Toggle on={telegram} onChange={setTelegram} label="Also send on Telegram" />
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button busy={busy === 'send'} disabled={!ready || (audience !== 'one' && !aud?.count)} onClick={() => send(false)}>
            <Send className="size-4" /> {audience === 'one' ? 'Send to this customer' : `Send to ${aud?.count ?? 0}`}
          </Button>
          <Button variant="soft" busy={busy === 'test'} disabled={!ready} onClick={() => send(true)}><Eye className="size-4" /> Preview in my Inbox</Button>
        </div>
        {msg && <p className={msg.ok ? 'text-sm text-up' : 'text-sm text-down'}>{msg.text}</p>}
      </Card>

      <h2 className="mt-6 mb-2 px-1 text-sm font-semibold tracking-wide text-ink-3 uppercase">Sent</h2>
      {q.isLoading ? <Spinner /> : q.data?.campaigns.length ? (
        <Card className="py-1">
          <ul className="divide-y divide-line">
            {q.data.campaigns.map((c) => (
              <li key={c.id} className="py-3 text-sm">
                <span className="flex flex-wrap items-center gap-2">
                  <span className="font-semibold">{c.title}</span>
                  {c.telegram && <Badge tone="brand">+ Telegram</Badge>}
                </span>
                <span className="mt-0.5 line-clamp-2 block text-ink-2">{c.body}</span>
                <span className="mt-1 block text-xs text-ink-3 tabular">
                  {c.audience === 'one' ? c.user_email : label(c.audience)} · {ago(c.created_at)} · {c.finished_at ? `delivered ${c.delivered} of ${c.total}` : `sending… ${c.delivered} of ${c.total}`} · read by {c.read}
                </span>
              </li>
            ))}
          </ul>
        </Card>
      ) : (
        <p className="rounded-3xl bg-surface-2 p-6 text-center text-ink-2">Nothing sent yet.</p>
      )}
    </>
  )
}

function Chip({ on, onClick, children }: { on: boolean; onClick: () => void; children: React.ReactNode }) {
  return (
    <button onClick={onClick} className={clsx('rounded-full border px-3 py-1.5 text-sm font-semibold', on ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2')}>
      {children}
    </button>
  )
}
