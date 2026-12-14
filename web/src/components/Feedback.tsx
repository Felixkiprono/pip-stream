import { useQuery } from '@tanstack/react-query'
import clsx from 'clsx'
import { CircleCheck, MessageSquarePlus, X } from 'lucide-react'
import { useEffect, useState } from 'react'
import { useLocation } from 'react-router'
import { api, ApiError, post } from '../lib/api'
import { Badge, Button, Card, ErrorNote } from './ui'

const CATEGORIES: [string, string][] = [
  ['onboarding', 'Getting set up'],
  ['signals', 'Channels and signals'],
  ['execution', 'Trades and execution'],
  ['broker', 'Broker or MetaTrader'],
  ['usability', 'Using the app'],
  ['billing', 'Plan and billing'],
  ['other', 'Something else'],
]

type Opts = { category?: string; kind?: 'idea' | 'problem' | 'praise'; signalId?: string; prompt?: string }

/** Open the feedback form from anywhere (the menu, a signal's page, after a first test trade). */
export function openFeedback(opts: Opts = {}) {
  window.dispatchEvent(new CustomEvent('ps:feedback', { detail: opts }))
}

export function FeedbackButton({ className, label = 'Send feedback' }: { className?: string; label?: string }) {
  return (
    <button onClick={() => openFeedback()} className={clsx('flex items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-semibold text-ink-2 hover:bg-surface-2', className)}>
      <MessageSquarePlus className="size-5" /> {label}
    </button>
  )
}

/** Mounted once in the app shell. */
export function FeedbackHost() {
  const loc = useLocation()
  const [opts, setOpts] = useState<Opts | null>(null)
  const [f, setF] = useState({ category: 'other', kind: 'idea', message: '', include_diagnostics: false })
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState<ApiError | null>(null)
  const [done, setDone] = useState<{ reference: string; message: string } | null>(null)

  useEffect(() => {
    const on = (e: Event) => {
      const o = (e as CustomEvent<Opts>).detail ?? {}
      setOpts(o)
      setF({ category: o.category ?? 'other', kind: o.kind ?? 'idea', message: '', include_diagnostics: !!o.signalId })
      setDone(null)
      setErr(null)
    }
    window.addEventListener('ps:feedback', on)
    return () => window.removeEventListener('ps:feedback', on)
  }, [])

  if (!opts) return null
  const close = () => setOpts(null)

  async function submit(e: React.FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErr(null)
    try {
      setDone(await post('feedback', { ...f, page: loc.pathname, signal_id: opts?.signalId }))
    } catch (e) {
      setErr(e as ApiError)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-0 md:items-center md:p-6" role="dialog" aria-modal="true" aria-labelledby="fb-title" onClick={close}>
      <div className="max-h-[92dvh] w-full max-w-lg overflow-y-auto rounded-t-3xl bg-surface p-5 shadow-card md:rounded-3xl" onClick={(e) => e.stopPropagation()}>
        <div className="mb-3 flex items-center justify-between">
          <h2 id="fb-title" className="text-xl font-bold">{done ? 'Thank you' : 'Send feedback'}</h2>
          <button aria-label="Close" className="grid size-9 place-items-center rounded-full hover:bg-surface-2" onClick={close}><X className="size-5" /></button>
        </div>
        {done ? (
          <div className="space-y-3">
            <p className="flex items-center gap-2 font-semibold text-up"><CircleCheck className="size-5" /> Received · {done.reference}</p>
            <p className="text-[15px] text-ink-2">{done.message}</p>
            <Button block onClick={close}>Done</Button>
          </div>
        ) : (
          <form onSubmit={submit} className="space-y-4">
            {opts.prompt && <p className="text-[15px] text-ink-2">{opts.prompt}</p>}
            <fieldset>
              <legend className="mb-1.5 text-sm font-semibold">What is it?</legend>
              <div className="flex flex-wrap gap-2">
                {([['problem', 'Something is wrong'], ['idea', 'An idea'], ['praise', 'Something I like']] as const).map(([k, l]) => (
                  <button type="button" key={k} onClick={() => setF({ ...f, kind: k })}
                    className={clsx('rounded-full border px-3.5 py-1.5 text-sm font-semibold', f.kind === k ? 'border-brand bg-brand-soft text-brand' : 'border-line text-ink-2')}>{l}</button>
                ))}
              </div>
            </fieldset>
            <label className="block">
              <span className="mb-1.5 block text-sm font-semibold">About</span>
              <select className="h-12 w-full rounded-2xl border border-line bg-surface px-3" value={f.category} onChange={(e) => setF({ ...f, category: e.target.value })}>
                {CATEGORIES.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
              </select>
            </label>
            <label className="block">
              <span className="mb-1.5 block text-sm font-semibold">Tell us</span>
              <textarea required minLength={3} maxLength={4000} rows={5} className="w-full rounded-2xl border border-line bg-surface p-3 text-[15px]"
                placeholder={f.kind === 'problem' ? 'What did you expect, and what happened instead?' : 'What would make PipStream better for you?'}
                value={f.message} onChange={(e) => setF({ ...f, message: e.target.value })} />
              {err?.field('message') && <span className="text-sm text-down">{err.field('message')}</span>}
            </label>
            <label className="flex items-start gap-3 text-sm text-ink-2">
              <input type="checkbox" className="mt-0.5 size-5 accent-[var(--brand)]" checked={f.include_diagnostics} onChange={(e) => setF({ ...f, include_diagnostics: e.target.checked })} />
              <span>Include technical details to help us look into it: your setup progress, which kinds of broker accounts you use, your browser{opts.signalId ? ' and this signal\'s trace id' : ''}. Never passwords or keys.</span>
            </label>
            {err && !Object.keys(err.errors).length && <ErrorNote>{err.message}</ErrorNote>}
            <Button type="submit" block busy={busy}>Send</Button>
            <p className="text-xs text-ink-3">A person reads every message. Feedback is never a condition of your plan or founding membership.</p>
          </form>
        )}
      </div>
    </div>
  )
}

type Fb = { id: string; reference: string; category: string; kind: string; message: string; status: string; reply: string | null; created_at: string }
const STATUS: Record<string, [string, 'neutral' | 'brand' | 'warn' | 'up']> = {
  new: ['Received', 'neutral'], triaged: ['Read', 'brand'], in_progress: ['Being worked on', 'warn'], resolved: ['Resolved', 'up'], closed: ['Closed', 'neutral'],
}

/** "Your feedback": what the customer sent and where each one stands. */
export function MyFeedback() {
  const q = useQuery({ queryKey: ['feedback'], queryFn: () => api<{ feedback: Fb[] }>('feedback') })
  const items = q.data?.feedback ?? []
  return (
    <Card className="py-1">
      {!items.length ? (
        <div className="flex items-center gap-3 py-3">
          <span className="flex-1 text-sm text-ink-3">Nothing sent yet. Tell us what's confusing or what you'd like next.</span>
          <FeedbackButton className="shrink-0 text-brand" label="Write" />
        </div>
      ) : (
        <ul className="divide-y divide-line">
          {items.map((f) => (
            <li key={f.id} className="py-3 text-sm">
              <div className="flex items-center gap-2">
                <span className="font-semibold">{f.reference}</span>
                <Badge tone={STATUS[f.status]?.[1] ?? 'neutral'}>{STATUS[f.status]?.[0] ?? f.status}</Badge>
                <span className="ml-auto text-xs text-ink-3">{new Date(f.created_at).toLocaleDateString()}</span>
              </div>
              <p className="mt-1 line-clamp-2 text-ink-2">{f.message}</p>
              {f.reply && <p className="mt-1.5 rounded-xl bg-surface-2 p-2.5 text-ink-2"><b>PipStream:</b> {f.reply}</p>}
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}
