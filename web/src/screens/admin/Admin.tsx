import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import clsx from 'clsx'
import { Activity, Globe, BarChart3, CalendarDays, Landmark, ArrowLeftRight, CheckCircle2, CircleAlert, CircleX, FlaskConical, Inbox, OctagonX, Play, Radio, ScrollText, Search, Send, Server, Users, Menu, X, ChevronRight, ArrowLeft, Crown, Mail, Award, MessageCircle, Bot, Wallet, Tag, UserCog, CircleUser } from 'lucide-react'
import { Fragment, useEffect, useState, type ReactNode } from 'react'
import { Link, NavLink, Outlet, useLocation, useNavigate, useParams, useSearchParams } from 'react-router'
import { Badge, Button, Card, ErrorNote, Logo, Spinner, Toggle } from '../../components/ui'
import { api, post, put } from '../../lib/api'
import { StatusBadges, ThemeSwitch } from '../../components/Plan'
import { SignOutButton } from '../../components/AppShell'
import { ago } from '../../lib/format'
import { can, useSession, type StaffRole } from '../../lib/session'
import { TwoFactorSetup, TwoFactorVerify } from './Security'
import { MessageCustomer } from './Bot'
import { PingResult, type Ping } from '../../components/BrokerTest'
import type { UserBadge } from '../../lib/types'
import { A } from '../../lib/admin'

type NavItem = { to: string; label: string; icon: typeof Activity; end?: boolean; min?: StaffRole }

/** What each role sees (the server enforces the same: hiding a link is not access control). */
const nav = (): NavItem[] => [
  { to: A, label: 'Overview', icon: Activity, end: true },
  { to: `${A}/channels`, label: 'Channels', icon: Radio },
  { to: `${A}/parser`, label: 'Parser lab', icon: FlaskConical },
  { to: `${A}/review`, label: 'Review', icon: Inbox },
  { to: `${A}/skipped`, label: 'Skipped signals', icon: OctagonX },
  { to: `${A}/users`, label: 'Customers', icon: Users },
  { to: `${A}/members`, label: 'Member activity', icon: CalendarDays, min: 'superadmin' },
  { to: `${A}/support`, label: 'Support', icon: MessageCircle },
  { to: `${A}/feedback`, label: 'Feedback', icon: MessageCircle },
  { to: `${A}/audit`, label: 'Audit log', icon: ScrollText, min: 'superadmin' },
  { to: `${A}/hosting`, label: 'Hosting requests', icon: Server, min: 'superadmin' },
  { to: `${A}/plans`, label: 'Plans & pricing', icon: Tag, min: 'superadmin' },
  { to: `${A}/early-access`, label: 'Early access', icon: Wallet, min: 'superadmin' },
  { to: `${A}/system`, label: 'System', icon: Server },
  { to: `${A}/insights`, label: 'Insights', icon: BarChart3, min: 'superadmin' },
  { to: `${A}/revenue`, label: 'Revenue', icon: Wallet, min: 'superadmin' },
  { to: `${A}/brokers`, label: 'Brokers', icon: Landmark, min: 'superadmin' },
  { to: `${A}/activity`, label: 'Copy activity', icon: ArrowLeftRight, min: 'superadmin' },
  { to: `${A}/visitors`, label: 'Visitors', icon: Globe, min: 'superadmin' },
  { to: `${A}/email`, label: 'Email & sign-in', icon: Mail, min: 'superadmin' },
  { to: `${A}/inbox`, label: 'Inbox messages', icon: Mail, min: 'superadmin' },
  { to: `${A}/bot`, label: 'Telegram bot', icon: Bot, min: 'superadmin' },
  { to: `${A}/team`, label: 'Team', icon: UserCog, min: 'superadmin' },
  { to: `${A}/profile`, label: 'My profile', icon: CircleUser, min: 'superadmin' },
]

const ROLE_LABEL: Record<string, string> = { viewer: 'View only', support: 'Support', admin: 'Admin', superadmin: 'Superadmin' }

export function AdminLayout() {
  const [open, setOpen] = useState(false)
  const loc = useLocation()
  useEffect(() => setOpen(false), [loc.pathname])
  const { user, refresh } = useSession()
  const items = nav().filter((n) => !n.min || can(user, n.min))
  const current = [...items].reverse().find((n) => (n.end ? loc.pathname === n.to : loc.pathname.startsWith(n.to)))
  const links = (
    <>
      {items.map((n) => (
        <NavLink
          key={n.to}
          to={n.to}
          end={n.end}
          className={({ isActive }) => clsx('flex items-center gap-3 rounded-xl px-3 py-2.5 text-[15px] font-semibold md:py-2 md:text-sm', isActive ? 'bg-brand-soft text-brand' : 'text-ink-2 hover:bg-surface-2')}
        >
          <n.icon className="size-5 md:size-4" /> {n.label}
        </NavLink>
      ))}
      <NavLink to="/app" className="mt-2 flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold text-ink-3 hover:bg-surface-2 md:mt-4 md:py-2">
        ← Customer app
      </NavLink>
      <SignOutButton className="md:py-2 md:text-sm" />
      <div className="mt-3 px-1"><ThemeSwitch compact /></div>
    </>
  )
  // the authenticator comes first: no console until it's set up and this browser passed a code
  if (user?.staff_2fa === 'setup') return <TwoFactorSetup onDone={() => refresh()} />
  if (user?.staff_2fa === 'verify') return <TwoFactorVerify onDone={() => refresh()} />
  const role = <Badge tone={user?.role === 'viewer' ? 'neutral' : 'warn'}>{ROLE_LABEL[user?.role ?? ''] ?? 'Admin'}</Badge>
  return (
    <div className="min-h-dvh md:pl-[232px]">
      {/* phones: top bar + slide-down menu */}
      <header className="sticky top-0 z-30 border-b border-line bg-surface/95 backdrop-blur-lg safe-top md:hidden">
        <div className="flex h-14 items-center gap-3 px-4">
          <Logo size={22} />
          <span className="min-w-0 flex-1 truncate text-sm font-semibold text-ink-2">{current?.label ?? 'Admin'}</span>
          {role}
          <button className="-mr-2 grid size-10 place-items-center rounded-xl hover:bg-surface-2" onClick={() => setOpen((o) => !o)} aria-label={open ? 'Close menu' : 'Open menu'} aria-expanded={open}>
            {open ? <X className="size-5" /> : <Menu className="size-5" />}
          </button>
        </div>
        {open && <nav className="flex max-h-[70dvh] flex-col gap-0.5 overflow-y-auto border-t border-line px-3 py-3">{links}</nav>}
      </header>
      {open && <div className="fixed inset-0 z-20 bg-black/40 md:hidden" onClick={() => setOpen(false)} />}
      {/* tablets and up: sidebar */}
      <aside className="fixed inset-y-0 left-0 z-30 hidden w-[232px] flex-col border-r border-line bg-surface md:flex">
        <div className="flex h-16 items-center justify-between px-4">
          <Logo size={20} />
          {role}
        </div>
        <nav className="flex flex-col gap-1 overflow-y-auto px-3 pb-4">{links}</nav>
      </aside>
      <main className="mx-auto w-full max-w-6xl min-w-0 px-4 py-5 md:p-8">
        <Outlet />
      </main>
    </div>
  )
}

export function H({ children, right }: { children: ReactNode; right?: ReactNode }) {
  return (
    <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
      <h1 className="text-2xl font-bold tracking-tight">{children}</h1>
      {right}
    </div>
  )
}

type Overview = {
  global_pause: boolean
  workers: { name: string; last_beat: number | null; healthy: boolean }[]
  counts: Record<string, number>
  latency_ms_p50: number | null
}

export function AdminOverview() {
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['admin', 'overview'], queryFn: () => api<Overview>('admin/overview'), refetchInterval: 5000 })
  const kill = useMutation({
    mutationFn: (on: boolean) => post('admin/kill-switch', { on }),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['admin', 'overview'] }),
  })
  if (!q.data) return <Spinner />
  const o = q.data
  const label: Record<string, string> = {
    users: 'Users', channels: 'Active channels', telegram_linked: 'Telegram readers', signals_24h: 'Signals (24h)',
    rejected_24h: 'Rejected (24h)', orders_24h: 'Orders (24h)', failed_24h: 'Failed (24h)',
  }
  return (
    <>
      <H>Overview</H>
      <Card className={clsx('mb-4 flex flex-wrap items-center gap-4', o.global_pause && 'border-down bg-down-soft')}>
        <span className="min-w-60 flex-1">
          <span className="block text-lg font-bold">{o.global_pause ? 'All copying is stopped' : 'Copying is running'}</span>
          <span className="block text-sm text-ink-2">The kill switch blocks every new trade for every customer within a second. Open positions are left alone.</span>
        </span>
        {o.global_pause ? (
          <Button onClick={() => kill.mutate(false)} busy={kill.isPending}>
            <Play className="size-4" /> Resume copying
          </Button>
        ) : (
          <Button variant="danger" onClick={() => window.confirm('Stop all copying for every customer?') && kill.mutate(true)} busy={kill.isPending}>
            <OctagonX className="size-4" /> Stop all copying
          </Button>
        )}
      </Card>
      <div className="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
        {o.workers.map((w) => (
          <Card key={w.name} className="flex items-center gap-3">
            <span className={clsx('size-3 rounded-full', w.healthy ? 'bg-up' : 'bg-down')} />
            <span className="flex-1">
              <span className="block font-semibold capitalize">{w.name}</span>
              <span className="block text-sm text-ink-3">{w.last_beat ? `beat ${ago(new Date(w.last_beat * 1000).toISOString())}` : 'no heartbeat'}</span>
            </span>
            <Badge tone={w.healthy ? 'up' : 'down'}>{w.healthy ? 'healthy' : 'down'}</Badge>
          </Card>
        ))}
      </div>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        {Object.entries(o.counts).map(([k, v]) => (
          <Card key={k} className="p-3">
            <span className="block text-xs text-ink-3">{label[k] ?? k}</span>
            <span className={clsx('mt-1 block text-2xl font-bold tabular', (k === 'failed_24h' || k === 'rejected_24h') && v > 0 && 'text-warn')}>{v}</span>
          </Card>
        ))}
        <Card className="p-3">
          <span className="block text-xs text-ink-3">Signal → order (p50)</span>
          <span className="mt-1 block text-2xl font-bold tabular">{o.latency_ms_p50 != null ? `${Math.round(o.latency_ms_p50)} ms` : '—'}</span>
        </Card>
      </div>
    </>
  )
}

type AdminChannel = {
  id: string; title: string; username: string | null; tg_chat_id: number; active: boolean; parser_profile_id: string
  followers: number; parsed_7d: number; rejected_7d: number; readers: { account: string; role: string; status: string; phone_hint: string | null }[]
}

export function AdminChannels() {
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['admin', 'channels'], queryFn: () => api<{ channels: AdminChannel[]; profiles: { id: string; name: string }[] }>('admin/channels') })
  const upd = async (id: string, body: object) => {
    await put(`admin/channels/${id}`, body)
    qc.invalidateQueries({ queryKey: ['admin', 'channels'] })
  }
  if (!q.data) return <Spinner />
  return (
    <>
      <H>Channels</H>
      <div className="space-y-2">
        {q.data.channels.map((c) => {
          const rate = c.parsed_7d + c.rejected_7d ? Math.round((100 * c.parsed_7d) / (c.parsed_7d + c.rejected_7d)) : null
          return (
            <Card key={c.id} className="flex flex-wrap items-center gap-x-4 gap-y-2">
              <span className="min-w-48 flex-1">
                <span className="block font-semibold">{c.title}</span>
                <span className="block text-sm text-ink-3">
                  {c.username ? `@${c.username} · ` : ''}
                  {c.followers} copying · {c.parsed_7d} parsed / {c.rejected_7d} rejected this week{rate != null && ` (${rate}%)`}
                </span>
                <span className="mt-1 flex flex-wrap gap-1">
                  {c.readers.map((r) => (
                    <Badge key={r.account} tone={r.role === 'active' ? (r.status === 'active' ? 'up' : 'down') : 'neutral'}>
                      {r.role} reader ···{r.phone_hint}
                    </Badge>
                  ))}
                </span>
              </span>
              <select className="h-10 rounded-xl border border-line bg-surface px-3 text-sm" value={c.parser_profile_id} onChange={(e) => upd(c.id, { parser_profile_id: e.target.value })} aria-label="Parser profile">
                {q.data!.profiles.map((p) => (
                  <option key={p.id} value={p.id}>{p.name}</option>
                ))}
              </select>
              <Toggle on={c.active} onChange={(v) => upd(c.id, { active: v })} label={`Read ${c.title}`} />
            </Card>
          )
        })}
        {!q.data.channels.length && <p className="text-ink-3">No channels yet. They appear when a customer follows one.</p>}
      </div>
    </>
  )
}

function entryRows(sig: any): [string, string | null][] {
  const e = sig.entry
  const entry = !e || e.type === 'market' ? 'market' : e.type === 'range' ? `${e.from} – ${e.to}` : `${e.type} ${e.price}`
  return [
    ['Kind', sig.kind],
    ['Symbol', sig.symbol],
    ['Side', sig.side],
    ['Entry', sig.kind === 'open' ? entry : null],
    ['Stop loss', sig.sl ?? (sig.sl_pips ? `${sig.sl_pips} pips` : null)],
    ['Take profits', sig.tps?.length ? sig.tps.join(' / ') : null],
    ['Template', sig.template],
  ]
}

export function AdminParser() {
  const [params] = useSearchParams()
  const [text, setText] = useState(params.get('text') ?? 'XAUUSD BUY 2348-2350\nSL 2340\nTP 2360 / 2375')
  const [res, setRes] = useState<any>(null)
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  // which channel's wording to parse with (its profile: own words, pip size, non-reply posts)
  const chq = useQuery({ queryKey: ['admin', 'channels'], queryFn: () => api<{ channels: { id: string; title: string }[] }>('admin/channels') })
  const [channel, setChannel] = useState(params.get('channel') ?? '')
  // a picture to read like a photo post (OCR); the text box is then its caption
  const [image, setImage] = useState<{ name: string; b64: string; url: string } | null>(null)
  function pick(f: File | undefined) {
    setErr('')
    if (!f) return
    if (f.size > 5 * 1024 * 1024) return setErr('Pictures up to 5 MB, please.')
    const r = new FileReader()
    r.onload = () => {
      const url = String(r.result)
      setImage({ name: f.name, b64: url.slice(url.indexOf(',') + 1), url })
    }
    r.readAsDataURL(f)
  }
  async function run() {
    setBusy(true)
    setErr('')
    try {
      setRes(await post('admin/parse-preview', { text, channel_id: channel || undefined, image_b64: image?.b64 }))
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  const sig = res?.signal
  return (
    <>
      <H>Parser lab</H>
      <p className="mb-4 text-ink-2">Paste a channel post, or add a picture of one, to see exactly how the rule-based parser reads it. Nothing is stored or traded.</p>
      <EngineStatus />
      <EngineTest />
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <Card className="min-w-0">
          <select className="mb-3 w-full rounded-xl border border-line bg-bg px-3 py-2 text-sm" value={channel} onChange={(e) => setChannel(e.target.value)} aria-label="Channel">
            <option value="">Built-in wording only (no channel)</option>
            {chq.data?.channels.map((c) => <option key={c.id} value={c.id}>As posted in {c.title}</option>)}
          </select>
          <textarea className="h-48 w-full resize-y rounded-2xl border border-line bg-bg p-3 font-mono text-sm outline-none focus:border-brand" value={text} onChange={(e) => setText(e.target.value)} aria-label="Post text" />
          <div className="mt-3 flex flex-wrap items-center gap-3 text-sm">
            <label className="cursor-pointer rounded-xl border border-line bg-surface px-3 py-2 font-semibold">
              {image ? 'Change picture' : 'Add a picture'}
              <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" onChange={(e) => pick(e.target.files?.[0])} />
            </label>
            {image ? (
              <>
                <img src={image.url} alt="" className="h-12 w-12 rounded-lg object-cover" />
                <span className="min-w-0 truncate text-ink-3">{image.name}: the text above is its caption</span>
                <button type="button" className="text-down" onClick={() => setImage(null)}>Remove</button>
              </>
            ) : (
              <span className="text-ink-3">Signals posted as photos are read with OCR</span>
            )}
          </div>
          <Button className="mt-3" block busy={busy} onClick={run}>
            Parse
          </Button>
          <div className="mt-3"><ErrorNote>{err}</ErrorNote></div>
        </Card>
        <Card className="min-w-0">
          {!res ? (
            <p className="py-10 text-center text-ink-3">The result shows here.</p>
          ) : (
            <>
              <div className="mb-3 flex items-center gap-2">
                <Badge tone={res.status === 'parsed' ? 'up' : 'down'}>{res.status}</Badge>
                {(res.confidence ?? sig?.confidence) != null && <span className="text-sm text-ink-3">confidence {Number(res.confidence ?? sig?.confidence).toFixed(2)}</span>}
                {res.reason && <span className="text-sm text-down">{res.reason}</span>}
              </div>
              {res.ocr && (
                <div className="mb-3 rounded-2xl bg-surface-2 p-3 text-sm">
                  <div className="mb-1 flex flex-wrap items-center gap-2">
                    <b>Read from the picture</b>
                    <Badge tone={res.ocr.confidence >= 0.75 ? 'up' : 'warn'}>clarity {Number(res.ocr.confidence).toFixed(2)}</Badge>
                    {res.ocr.issues?.map((i: string) => <span key={i} className="text-warn">{i}</span>)}
                  </div>
                  <pre className="whitespace-pre-wrap font-mono text-xs">{res.ocr.text || '(no text found)'}</pre>
                </div>
              )}
              {sig && (
                <dl className="mb-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                  {entryRows(sig).map(([k, v]) => (
                    <Fragment key={k}>
                      <dt className="text-ink-3">{k}</dt>
                      <dd className="font-semibold tabular">{v ?? '—'}</dd>
                    </Fragment>
                  ))}
                </dl>
              )}
              <pre className="max-h-64 overflow-auto rounded-2xl bg-surface-2 p-3 text-xs">{JSON.stringify(res, null, 2)}</pre>
            </>
          )}
        </Card>
      </div>
      <ProfileWording />
    </>
  )
}

/** The engine is its own service: is it up, are its workers up, and does it run this website's code? */
function EngineStatus() {
  const q = useQuery({ queryKey: ['admin', 'system'], queryFn: () => api<SystemInfo>('admin/system'), refetchInterval: 10000 })
  const e = q.data?.engine
  if (!e) return null
  const down = Object.entries(e.workers).filter(([, w]) => !w.ok).map(([n]) => n)
  const [tone, text] = !e.reachable
    ? ['bg-down-soft text-down', `Engine not reachable. Its container is stopped, still starting or crashing: check the engine service's logs in NanoDeploi.`]
    : down.length
      ? ['bg-down-soft text-down', `Engine answers, but ${down.join(', ')} ${down.length === 1 ? 'is' : 'are'} down. It restarts workers on its own; if this stays, check the engine logs.`]
      : e.same_code === false
        ? ['bg-warn-soft text-warn', `Engine is up but runs older code (${e.code}) than this website (${e.site_code}). Redeploy the engine service.`]
        : ['bg-up-soft text-up', `Engine is up: intake, risk and executor running${e.code ? ` · code ${e.code}` : ''}.`]
  return (
    <div className={clsx('mb-4 flex items-start gap-2 rounded-2xl p-3 text-sm font-medium', tone)}>
      {e.ok && e.same_code !== false ? <CheckCircle2 className="mt-0.5 size-4 shrink-0" /> : <CircleAlert className="mt-0.5 size-4 shrink-0" />}
      <span className="flex-1">{text} <Link to={`${A}/system`} className="underline">System</Link></span>
    </div>
  )
}

type EngineTestResult = {
  ok: boolean
  summary: string
  steps: { name: string; state: 'ok' | 'warn' | 'fail' | 'skip'; detail: string }[]
  last_error: { worker: string; code: number; ago: string | null; tail: string[] } | null
}

/** "Test engine": runs every check now and shows the exact error, or that it works. */
function EngineTest() {
  const [res, setRes] = useState<EngineTestResult | null>(null)
  const [hours, setHours] = useState('3')
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  async function run() {
    setBusy(true)
    setErr('')
    try {
      setRes(await post<EngineTestResult>('admin/system/engine-test', {}))
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  const icon = (st: string) =>
    st === 'ok' ? <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-up" /> : st === 'warn' ? <CircleAlert className="mt-0.5 size-4 shrink-0 text-warn" />
      : st === 'fail' ? <CircleX className="mt-0.5 size-4 shrink-0 text-down" /> : <ChevronRight className="mt-0.5 size-4 shrink-0 text-ink-3" />
  return (
    <Card className="mb-6 p-4">
      <div className="flex flex-wrap items-center gap-3">
        <div className="flex-1">
          <div className="font-semibold">Test engine</div>
          <div className="text-sm text-ink-2">Finds the engine, asks each worker, parses a test signal, and shows the last crash it logged.</div>
        </div>
        <Button onClick={run} busy={busy}><Play className="size-4" /> Test engine</Button>
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-line pt-3 text-sm">
        <span className="flex-1 text-ink-2">Test report: every post, how it parsed, what was traded or skipped, SL/TP changes and alerts.</span>
        <select className="rounded-xl border border-line bg-bg px-2 py-1.5" value={hours} onChange={(e) => setHours(e.target.value)} aria-label="Report period">
          {['1', '3', '6', '12', '24', '72'].map((h) => <option key={h} value={h}>last {h} h</option>)}
        </select>
        <a className="rounded-xl bg-brand-soft px-3 py-1.5 font-semibold text-brand" href={`/api/v1/${A.slice(1)}/system/test-report?hours=${hours}`} download>Download report</a>
      </div>
      {err && <div className="mt-3"><ErrorNote>{err}</ErrorNote></div>}
      {res && (
        <div className="mt-4 space-y-3">
          <div className={clsx('rounded-xl p-3 text-sm font-semibold', res.ok ? 'bg-up-soft text-up' : 'bg-down-soft text-down')}>
            {res.ok ? '✅ ' : '❌ '}{res.summary}
          </div>
          <ul className="space-y-1.5 text-sm">
            {res.steps.map((st, i) => (
              <li key={i} className="flex items-start gap-2">{icon(st.state)}<span><b>{st.name}</b> <span className="text-ink-2">{st.detail}</span></span></li>
            ))}
          </ul>
          {res.last_error && (
            <div>
              <div className="mb-1 text-sm font-semibold">
                Last crash: {res.last_error.worker} worker exited with code {res.last_error.code}{res.last_error.ago ? `, ${res.last_error.ago} ago` : ''}
              </div>
              <pre className="max-h-72 overflow-auto rounded-xl bg-black/80 p-3 text-xs leading-relaxed text-white">{res.last_error.tail.join('\n') || '(no output)'}</pre>
            </div>
          )}
        </div>
      )}
    </Card>
  )
}

type Profile = { id: string; name: string; version: number; config: Record<string, any> | null }
const lines = (v: unknown) => (Array.isArray(v) ? v.join('\n') : '')
const toList = (s: string) => s.split('\n').map((x) => x.trim()).filter(Boolean)

/** A parser profile's channel wording: profit-taking words, pip size, trusting non-reply posts. */
function ProfileWording() {
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['admin', 'channels'], queryFn: () => api<{ profiles: Profile[]; channels: { title: string; parser_profile_id: string }[] }>('admin/channels') })
  const [id, setId] = useState('')
  const p = q.data?.profiles.find((x) => x.id === id) ?? q.data?.profiles[0]
  const [form, setForm] = useState({ trust: false, photos: true, partial: '', be: '', close: '', pips: '' })
  const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null)
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    if (!p) return
    const c = p.config ?? {}
    setForm({
      trust: !!c.followups_without_reply, photos: c.read_photos !== false, partial: lines(c.partial_words), be: lines(c.breakeven_words), close: lines(c.close_words),
      pips: Object.entries(c.pip_sizes ?? {}).map(([k, v]) => `${k}=${v}`).join('\n'),
    })
    setMsg(null)
  }, [p?.id, p?.version])
  if (!q.data) return null
  if (!p) return null
  const used = q.data.channels.filter((c) => c.parser_profile_id === p.id).map((c) => c.title)
  async function save() {
    setBusy(true)
    setMsg(null)
    try {
      const pip_sizes: Record<string, number> = {}
      for (const l of toList(form.pips)) {
        const [k, v] = l.split('=').map((x) => x.trim())
        if (!k || !Number(v)) throw new Error(`"${l}" should look like XAUUSD=1`)
        pip_sizes[k.toUpperCase()] = Number(v)
      }
      await put(`admin/parser-profiles/${p!.id}`, {
        followups_without_reply: form.trust, read_photos: form.photos, partial_words: toList(form.partial), breakeven_words: toList(form.be),
        close_words: toList(form.close), pip_sizes,
      })
      qc.invalidateQueries({ queryKey: ['admin', 'channels'] })
      setMsg({ ok: true, text: 'Saved. The engine uses it from the next post.' })
    } catch (e) {
      setMsg({ ok: false, text: (e as Error).message })
    } finally {
      setBusy(false)
    }
  }
  const area = (label: string, hint: string, key: 'partial' | 'be' | 'close' | 'pips', ph: string) => (
    <label className="block text-sm">
      <span className="block font-semibold">{label}</span>
      <span className="mb-1 block text-ink-3">{hint}</span>
      <textarea rows={3} className="w-full rounded-2xl border border-line bg-bg p-3 text-[16px] outline-none focus:border-brand" placeholder={ph}
        value={form[key]} onChange={(e) => setForm({ ...form, [key]: e.target.value })} />
    </label>
  )
  return (
    <Card className="mt-4 space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <span>
          <span className="block font-semibold">Channel wording</span>
          <span className="block text-sm text-ink-3">Words this profile's channels use to take profit, on top of the built-in ones (close half, take 50%, lock in half, BE, BE+, risk free, close all).</span>
        </span>
        <select className="h-10 rounded-xl border border-line bg-surface px-3 text-sm" value={p.id} onChange={(e) => setId(e.target.value)} aria-label="Parser profile">
          {q.data.profiles.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
        </select>
      </div>
      {used.length > 0 && <p className="text-sm text-ink-3">Used by {used.join(', ')}.</p>}
      <div className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 p-3">
        <span>
          <span className="block font-semibold">Follow management posts that aren't replies</span>
          <span className="block text-sm text-ink-3">For channels that post "lock in half, shift to BE+" on its own. It applies to the channel's latest open trade.</span>
        </span>
        <Toggle on={form.trust} onChange={(v) => setForm({ ...form, trust: v })} label="Follow management posts that aren't replies" />
      </div>
      <div className="flex items-center justify-between gap-3 rounded-2xl bg-surface-2 p-3">
        <span>
          <span className="block font-semibold">Read signals posted as photos</span>
          <span className="block text-sm text-ink-3">Screenshots and charts with the levels written on them. Only a complete new trade (side, SL and a TP) that reads clearly is copied; anything else waits in Review.</span>
        </span>
        <Toggle on={form.photos} onChange={(v) => setForm({ ...form, photos: v })} label="Read signals posted as photos" />
      </div>
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        {area('Close half', 'One phrase per line', 'partial', 'pay yourself\nbank some')}
        {area('Stop loss to entry', 'One phrase per line', 'be', 'protect the trade')}
        {area('Close everything', 'One phrase per line', 'close', "we're out")}
        {area('Pip size', 'SYMBOL=size, only when the channel counts differently (gold is 0.1 normally)', 'pips', 'XAUUSD=1')}
      </div>
      <div className="flex flex-wrap items-center gap-3">
        <Button busy={busy} onClick={save}>Save wording</Button>
        {msg && <span className={msg.ok ? 'text-sm text-up' : 'text-sm text-down'}>{msg.text}</span>}
      </div>
    </Card>
  )
}

export function AdminReview() {
  const nav = useNavigate()
  const q = useQuery({ queryKey: ['admin', 'review'], queryFn: () => api<{ rejected: any[] }>('admin/review') })
  if (!q.data) return <Spinner />
  return (
    <>
      <H>Review queue</H>
      <p className="mb-4 text-ink-2">Posts the parser could not read, and photo signals held because the picture was unclear or incomplete (the text shown is what was read from it). Open one in the lab to see why, then tune that channel's parser profile.</p>
      <div className="space-y-2">
        {q.data.rejected.map((s) => (
          <Card key={s.id}>
            <div className="mb-2 flex flex-wrap items-center gap-2 text-sm">
              <b>{s.channel}</b>
              <Badge tone="down">{s.reason}</Badge>
              {s.photo && <Badge tone="warn">photo{s.ocr_confidence != null ? ` · clarity ${Number(s.ocr_confidence).toFixed(2)}` : ''}</Badge>}
              <span className="text-ink-3">{ago(s.at)}</span>
            </div>
            <pre className="mb-3 rounded-2xl bg-surface-2 p-3 text-sm whitespace-pre-wrap">{s.text}</pre>
            <Button variant="soft" className="min-h-10" onClick={() => nav(`${A}/parser?text=${encodeURIComponent(s.text)}&channel=${s.channel_id}`)}>
              Open in parser lab
            </Button>
          </Card>
        ))}
        {!q.data.rejected.length && <p className="text-ink-3">Nothing to review.</p>}
      </div>
    </>
  )
}

type AdminUserRow = {
  id: string; name: string | null; email: string; role: string; status: string; paused: boolean; plan: string | null
  founding?: number | null; billing: string | null; channels: number; open_trades: number; telegram: boolean; joined: string
  brokers?: number; last_seen?: string | null; access?: string; until?: string | null; review?: string | null; badges?: UserBadge[]
}

/** Plan access in words (App\Pipstream\Billing\Entitlements states). */
const ACCESS: Record<string, string> = { trial: 'Trial', active: 'Paid', canceling: 'Cancelled, paid through', grace: 'Payment failed (grace)', expired: 'Ended', lifetime: 'Lifetime', none: 'No plan' }
const until = (d?: string | null) => (d ? new Date(d).toLocaleDateString() : null)

function UserBadges({ u }: { u: { role: string; status: string; paused: boolean; plan?: string | null; founding?: number | null; badges?: UserBadge[] } }) {
  return (
    <>
      {u.badges ? <StatusBadges badges={u.badges} number={u.founding} /> : u.founding ? <Badge tone="warn"><Award className="mr-0.5 inline size-3" />founding #{u.founding}</Badge> : null}
      {!u.badges && (u.plan === 'lifetime' || u.plan === 'pro' || u.plan === 'max') && (
        <Crown className="size-4 fill-current text-warn" aria-label={`${u.plan} member`} />
      )}
      {u.role === 'admin' && <Badge tone="warn">admin</Badge>}
      {u.role === 'superadmin' && <Badge tone="brand">superadmin</Badge>}
      {u.status === 'suspended' && <Badge tone="down">suspended</Badge>}
      {u.paused && <Badge tone="warn">paused</Badge>}
    </>
  )
}

export function AdminUsers() {
  const nav = useNavigate()
  const [params, setParams] = useSearchParams()
  const [text, setText] = useState(params.get('q') ?? '')
  const filter = params.get('status') ?? ''
  const billing = params.get('billing') ?? ''
  const qs = new URLSearchParams({ ...(params.get('q') ? { q: params.get('q')! } : {}), ...(filter ? { status: filter } : {}), ...(billing ? { billing } : {}) }).toString()
  const q = useQuery({ queryKey: ['admin', 'users', qs], queryFn: () => api<{ users: AdminUserRow[] }>(`admin/users${qs ? `?${qs}` : ''}`) })
  useEffect(() => {
    const t = setTimeout(() => {
      const next = new URLSearchParams(params)
      text.trim() ? next.set('q', text.trim()) : next.delete('q')
      if (next.toString() !== params.toString()) setParams(next, { replace: true })
    }, 300)
    return () => clearTimeout(t)
  }, [text]) // eslint-disable-line react-hooks/exhaustive-deps
  const setFilter = (v: string, key = 'status') => {
    const next = new URLSearchParams(params)
    v ? next.set(key, v) : next.delete(key)
    setParams(next, { replace: true })
  }
  const users = q.data?.users
  return (
    <>
      <H>Customers</H>
      <div className="mb-4 flex flex-col gap-2 sm:flex-row">
        <label className="relative flex-1">
          <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-3" />
          <input className="h-11 w-full rounded-xl border border-line bg-surface pr-3 pl-9 text-[16px] outline-none focus:border-brand sm:text-sm" placeholder="Search name, email or ID" value={text} onChange={(e) => setText(e.target.value)} aria-label="Search customers" />
        </label>
        <div className="grid grid-cols-3 rounded-xl bg-surface-2 p-1 text-sm font-semibold sm:w-72">
          {[['', 'All'], ['active', 'Active'], ['suspended', 'Suspended']].map(([v, l]) => (
            <button key={v} onClick={() => setFilter(v)} className={clsx('rounded-lg px-2 py-1.5', filter === v ? 'bg-surface text-ink shadow-sm' : 'text-ink-3')}>{l}</button>
          ))}
        </div>
        <div className="grid grid-cols-4 rounded-xl bg-surface-2 p-1 text-sm font-semibold sm:w-80">
          {[['', 'Any plan'], ['trialing', 'Trial'], ['active', 'Paid'], ['expired', 'Ended']].map(([v, l]) => (
            <button key={v} onClick={() => setFilter(v, 'billing')} className={clsx('rounded-lg px-2 py-1.5', billing === v ? 'bg-surface text-ink shadow-sm' : 'text-ink-3')}>{l}</button>
          ))}
        </div>
      </div>
      {!users ? (
        <Spinner />
      ) : !users.length ? (
        <p className="text-ink-3">No customers match.</p>
      ) : (
        <>
          {/* phones: cards */}
          <ul className="space-y-2 md:hidden">
            {users.map((u) => (
              <li key={u.id}>
                <Link to={`${A}/users/${u.id}`} className="flex items-center gap-3 rounded-2xl border border-line bg-surface p-3 active:bg-surface-2">
                  <span className="min-w-0 flex-1">
                    <span className="flex flex-wrap items-center gap-1.5 font-semibold">{u.name || '—'} <UserBadges u={u} /></span>
                    <span className="block truncate text-sm text-ink-2">{u.email}</span>
                    <span className="mt-1 block text-xs text-ink-3">
                      {u.plan ?? 'no plan'}{u.access ? ` · ${ACCESS[u.access] ?? u.access}` : ''}{until(u.until) ? ` until ${until(u.until)}` : ''} · {u.telegram ? 'Telegram linked' : 'no Telegram'} · {u.channels} ch · {u.brokers ?? 0} broker · {u.open_trades} open{u.last_seen ? ` · seen ${ago(u.last_seen)}` : ''}
                    </span>
                  </span>
                  <ChevronRight className="size-5 shrink-0 text-ink-3" />
                </Link>
              </li>
            ))}
          </ul>
          {/* tablets and up: table */}
          <Card className="hidden overflow-x-auto p-0 md:block">
            <table className="w-full text-left text-sm">
              <thead className="text-ink-3">
                <tr className="border-b border-line">{['Customer', 'Plan', 'Telegram', 'Channels', 'Brokers', 'Open', 'Last seen', 'Joined'].map((h) => <th key={h} className="px-4 py-3 font-semibold">{h}</th>)}</tr>
              </thead>
              <tbody className="divide-y divide-line">
                {users.map((u) => (
                  <tr key={u.id} className="cursor-pointer hover:bg-surface-2" onClick={() => nav(`${A}/users/${u.id}`)}>
                    <td className="px-4 py-3">
                      <Link to={`${A}/users/${u.id}`} className="flex flex-wrap items-center gap-1.5 font-semibold" onClick={(e) => e.stopPropagation()}>{u.name || '—'} <UserBadges u={u} /></Link>
                      <span className="block text-ink-2">{u.email}</span>
                    </td>
                    <td className="px-4 py-3">{u.plan ?? '—'} <span className="block text-ink-3">{u.access ? ACCESS[u.access] ?? u.access : u.billing}{until(u.until) ? ` · until ${until(u.until)}` : ''}</span>{u.review && <Badge tone="warn">review: {u.review}</Badge>}</td>
                    <td className="px-4 py-3">{u.telegram ? <Badge tone="up">linked</Badge> : <Badge>no</Badge>}</td>
                    <td className="px-4 py-3 tabular">{u.channels}</td>
                    <td className="px-4 py-3 tabular">{u.brokers ?? 0}</td>
                    <td className="px-4 py-3 tabular">{u.open_trades}</td>
                    <td className="px-4 py-3 text-ink-3">{u.last_seen ? ago(u.last_seen) : '—'}</td>
                    <td className="px-4 py-3 text-ink-3">{ago(u.joined)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </Card>
        </>
      )}
    </>
  )
}

type UserDetail = {
  user: { id: string; name: string | null; email: string; role: string; founding?: number | null; status: string; paused: boolean; algorithm?: boolean; joined: string; last_seen?: string | null }
  billing: { plan: string; status: string; period_end: string | null; provider: string | null; cancel_at_period_end?: boolean; grace_until?: string | null; review?: string | null } | null
  access?: { state: string; entitled: boolean; limits: { brokers: number; channels: number | null; live: boolean; hosted_mt: boolean; live_accounts?: number | null; demo_accounts?: number | null; orders_month?: number | null } }
  badges?: UserBadge[]
  telegram: { id: string; status: string; linked: boolean; phone_hint: string | null; last_error: string | null; since: string }[]
  channels: { id: string; title: string; username: string | null; active: boolean; mode: string | null; enabled: boolean | null; sizing_mode: string | null }[]
  brokers: { id: string; connector: string; label: string | null; enabled: boolean; since: string }[]
  trades: { id: string; symbol: string; side: string | null; volume: number | null; open_price: number | null; close_price: number | null; status: string; profit: number | null; channel: string | null; opened_at: string }[]
  stats: { open: number; orders_30d: number; failed_30d: number; profit_30d: number }
  audit: { uid: string; action: string; actor: string; actor_type?: string; outcome?: string; reason?: string | null; entity: string | null; at?: string }[]
  security?: { two_factor: boolean; two_factor_since: string | null
    sessions: { id: string; ip: string | null; browser: string | null; os: string | null; place: string | null; last_seen_at: string | null; created_at: string }[]
    history: { outcome: string; at: string; ip: string | null; browser: string | null; os: string | null; place: string | null }[] }
}

function Row({ k, children }: { k: string; children: ReactNode }) {
  return (
    <div className="flex items-start justify-between gap-4 py-2 text-sm">
      <span className="text-ink-3">{k}</span>
      <span className="min-w-0 text-right font-semibold break-words">{children}</span>
    </div>
  )
}

/** One customer, everything support needs, plus the actions an admin takes. */
export function AdminUser() {
  const { id } = useParams()
  const { user } = useSession()
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['admin', 'user', id], queryFn: () => api<UserDetail>(`admin/users/${id}`) })
  const [err, setErr] = useState('')
  const [pings, setPings] = useState<Ping[] | null>(null)
  const ping = useMutation({
    mutationFn: () => post<{ pings: Ping[] }>(`admin/users/${id}/ping`, {}),
    onSuccess: (r) => setPings(r.pings),
    onError: (e) => setErr((e as Error).message),
  })
  const act = useMutation({
    mutationFn: ({ path, body }: { path: string; body: object }) => post(`admin/users/${id}/${path}`, body),
    onSuccess: () => {
      setErr('')
      qc.invalidateQueries({ queryKey: ['admin', 'user', id] })
      qc.invalidateQueries({ queryKey: ['admin', 'users'] })
    },
    onError: (e) => setErr((e as Error).message),
  })
  if (!q.data) return <Spinner />
  const d = q.data
  const u = d.user
  const run = (path: string, body: object, confirm?: string) => (!confirm || window.confirm(confirm)) && act.mutate({ path, body })
  return (
    <>
      <Link to={`${A}/users`} className="mb-3 inline-flex items-center gap-1 text-sm font-semibold text-ink-3 hover:text-ink"><ArrowLeft className="size-4" /> Customers</Link>
      <div className="mb-5">
        <h1 className="flex flex-wrap items-center gap-2 text-2xl font-bold tracking-tight">{u.name || u.email} <UserBadges u={{ ...u, plan: d.billing?.plan, badges: d.badges }} /></h1>
        <p className="text-ink-2 break-all">{u.email} · joined {ago(u.joined)}{u.last_seen ? ` · seen ${ago(u.last_seen)}` : ''}{user?.role === 'superadmin' && u.role === 'customer' && <> · <Link to={`${A}/members/${u.id}`} className="font-semibold text-brand">activity report</Link></>}{user?.role === 'superadmin' && <> · <Link to={`${A}/activity?user=${u.id}`} className="font-semibold text-brand">all copy activity</Link></>}</p>
      </div>

      <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        {[['Open trades', d.stats.open], ['Orders (30d)', d.stats.orders_30d], ['Failed (30d)', d.stats.failed_30d], ['P/L (30d)', d.stats.profit_30d.toFixed(2)]].map(([k, v]) => (
          <Card key={k} className="p-3">
            <span className="block text-xs text-ink-3">{k}</span>
            <span className={clsx('mt-1 block text-2xl font-bold tabular', k === 'Failed (30d)' && Number(v) > 0 && 'text-warn')}>{v}</span>
          </Card>
        ))}
      </div>

      {can(user, 'support') && <Card className="mb-4">
        <span className="mb-3 block font-semibold">Actions</span>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
          {u.paused ? (
            <Button variant="soft" busy={act.isPending} onClick={() => run('pause', { on: false })}><Play className="size-4" /> Resume copying</Button>
          ) : (
            <Button variant="soft" busy={act.isPending} onClick={() => run('pause', { on: true }, 'Pause copying for this customer? Open trades are left alone.')}><OctagonX className="size-4" /> Pause copying</Button>
          )}
          {!can(user, 'admin') ? null : u.status === 'active' ? (
            <Button variant="danger" busy={act.isPending} onClick={() => run('status', { status: 'suspended' }, 'Suspend this customer? They are signed out and no new trades are copied.')}>Suspend account</Button>
          ) : (
            <Button busy={act.isPending} onClick={() => run('status', { status: 'active' })}>Reactivate account</Button>
          )}
          {user?.role === 'superadmin' && u.role !== 'superadmin' && (
            <Button variant="soft" busy={act.isPending} onClick={() => run('algorithm', { on: !u.algorithm }, u.algorithm
              ? 'Turn the algorithm off for this customer? Their channels are copied as posted from the next signal. Open trades are left alone.'
              : 'Let this customer use the algorithm? They turn it on themselves in a channel\'s settings.')}>
              {u.algorithm ? 'Turn algorithm off' : 'Allow the algorithm'}
            </Button>
          )}
          {user?.role === 'superadmin' && u.role !== 'superadmin' && (
            <Link to={`${A}/team`} className="inline-flex min-h-12 items-center justify-center rounded-2xl bg-brand-soft px-5 text-[15px] font-semibold text-brand">
              {u.role === 'customer' ? 'Add to team' : 'Manage in Team'}
            </Link>
          )}
        </div>
        <div className="mt-2"><ErrorNote>{err}</ErrorNote></div>
      </Card>}

      {can(user, 'admin') && d.billing?.plan !== 'lifetime' && <TrialAccess state={d.access?.state ?? 'none'} until={d.billing?.period_end ?? null}
        onRun={(body, confirm) => run('trial', body, confirm)} busy={act.isPending} />}

      <MessageCustomer userId={u.id} />

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <span className="mb-1 block font-semibold">Plan</span>
          {d.billing ? (
            <div className="divide-y divide-line">
              <Row k="Plan">{d.billing.plan}</Row>
              <Row k="Status">{d.billing.status}</Row>
              <Row k="Current period ends">{d.billing.period_end ? new Date(d.billing.period_end).toLocaleDateString() : '—'}</Row>
              <Row k="Paid via">{d.billing.provider ?? '—'}</Row>
              {d.access && <Row k="Access now">{ACCESS[d.access.state] ?? d.access.state}{d.billing.grace_until ? ` until ${until(d.billing.grace_until)}` : ''}</Row>}
              {d.access && <Row k="Limits">{d.access.limits.channels ?? 'any'} channels · {d.access.limits.demo_accounts ?? '?'} demo + {d.access.limits.live_accounts ?? 0} live accounts · {d.access.limits.orders_month?.toLocaleString() ?? 'no'} orders/mo · live {d.access.limits.live ? 'on' : 'off'} · hosted MT {d.access.limits.hosted_mt ? 'on' : 'off'}</Row>}
              {d.billing.review && <Row k="Needs review">{d.billing.review}</Row>}
            </div>
          ) : <p className="text-sm text-ink-3">No plan yet.</p>}
        </Card>
        <Card>
          <span className="mb-1 block font-semibold">Telegram</span>
          {d.telegram.length ? (
            <div className="divide-y divide-line">
              {d.telegram.map((t) => (
                <Row key={t.id} k={`···${t.phone_hint ?? '—'}`}>
                  <Badge tone={t.linked ? 'up' : t.status === 'revoked' ? 'neutral' : 'down'}>{t.linked ? 'linked' : t.status}</Badge>
                  {t.last_error && <span className="block text-xs font-normal text-down">{t.last_error}</span>}
                </Row>
              ))}
            </div>
          ) : <p className="text-sm text-ink-3">Never connected.</p>}
        </Card>
        <Card>
          <span className="mb-1 block font-semibold">Channels ({d.channels.length})</span>
          {d.channels.length ? (
            <div className="divide-y divide-line">
              {d.channels.map((c) => (
                <Row key={c.id} k={c.title}>
                  <span className="text-ink-2">{c.mode ?? 'no rule'}{c.sizing_mode ? ` · ${c.sizing_mode}` : ''}</span>
                  {c.enabled === false && <Badge>off</Badge>}
                  {!c.active && <Badge tone="down">not read</Badge>}
                </Row>
              ))}
            </div>
          ) : <p className="text-sm text-ink-3">Follows no channels.</p>}
        </Card>
        <Card>
          <span className="mb-1 block font-semibold">Brokers</span>
          {d.brokers.length ? (
            <div className="divide-y divide-line">
              {d.brokers.map((b) => (
                <Row key={b.id} k={b.label || b.connector}>{b.connector} {!b.enabled && <Badge>off</Badge>}</Row>
              ))}
            </div>
          ) : <p className="text-sm text-ink-3">No broker yet.</p>}
          {d.brokers.some((b) => b.enabled && b.connector === 'ea_bridge') && (
            <div className="mt-2 space-y-2">
              <Button variant="soft" busy={ping.isPending} onClick={() => ping.mutate()}>
                <Radio className="size-4" /> Ping MetaTrader
              </Button>
              {pings?.map((p) => <PingResult key={p.broker_id} ping={p} />)}
            </div>
          )}
        </Card>
      </div>

      <h2 className="mt-6 mb-2 text-lg font-bold">Recent trades</h2>
      {d.trades.length ? (
        <Card className="p-0">
          <ul className="divide-y divide-line text-sm">
            {d.trades.map((t) => (
              <li key={t.id} className="flex flex-wrap items-center gap-x-3 gap-y-0.5 px-4 py-3">
                <span className="font-semibold">{t.side?.toUpperCase()} {t.symbol}</span>
                <span className="text-ink-2 tabular">{t.volume} @ {t.open_price}</span>
                <Badge tone={t.status === 'open' ? 'brand' : (t.profit ?? 0) >= 0 ? 'up' : 'down'}>{t.status === 'open' ? 'open' : (t.profit ?? 0).toFixed(2)}</Badge>
                <span className="ml-auto text-ink-3">{t.channel ?? ''} · {ago(t.opened_at)}</span>
              </li>
            ))}
          </ul>
        </Card>
      ) : <p className="text-sm text-ink-3">No trades yet.</p>}

      {d.security && (
        <>
          <h2 className="mt-6 mb-2 flex items-center gap-2 text-lg font-bold">Sign-in security {d.security.two_factor ? <Badge tone="up">2-step on</Badge> : <Badge>2-step off</Badge>}</h2>
          <Card className="space-y-3 text-sm">
            <p className="text-ink-3">Viewing this customer is recorded in the audit log. Locations are approximate, from the IP address.</p>
            <div>
              <p className="mb-1 font-semibold">Signed in now ({d.security.sessions.length})</p>
              <ul className="divide-y divide-line">
                {d.security.sessions.map((s) => <li key={s.id} className="py-1.5">{s.browser} · {s.os} · {s.place ?? 'unknown place'} · IP {s.ip} · active {ago(s.last_seen_at ?? s.created_at)}</li>)}
              </ul>
            </div>
            <div>
              <p className="mb-1 font-semibold">Recent sign-ins</p>
              <ul className="divide-y divide-line">
                {d.security.history.map((h, i) => <li key={i} className="flex gap-2 py-1.5"><Badge tone={h.outcome === 'success' ? 'up' : h.outcome === 'challenged' ? 'neutral' : 'down'}>{h.outcome}</Badge><span className="min-w-0 flex-1 truncate">{h.browser} · {h.os} · {h.place ?? '—'} · {h.ip}</span><span className="text-ink-3">{ago(h.at)}</span></li>)}
              </ul>
            </div>
            <div className="flex flex-wrap gap-2">
              <Button variant="ghost" onClick={() => { const reason = window.prompt('Reason for signing this customer out everywhere (kept in the audit log):'); if (reason) act.mutate({ path: 'sign-out', body: { reason } }) }}>Sign out everywhere</Button>
              {user?.role === 'superadmin' && d.security.two_factor && (
                <Button variant="ghost" onClick={() => { const reason = window.prompt('Turn off 2-step sign-in only after verifying identity. Reason / ticket:'); if (reason) act.mutate({ path: 'two-factor-reset', body: { reason } }) }}>Reset 2-step sign-in</Button>
              )}
            </div>
          </Card>
        </>
      )}

      <h2 className="mt-6 mb-2 text-lg font-bold">Activity</h2>
      {d.audit.length ? (
        <Card className="p-0">
          <ul className="divide-y divide-line text-sm">
            {d.audit.map((e) => (
              <li key={e.uid} className="flex flex-wrap gap-x-3 px-4 py-2.5">
                <span className="font-semibold">{e.action}</span>
                {e.outcome && e.outcome !== 'success' && <Badge tone="down">{e.outcome}</Badge>}
                <span className="text-ink-3">{e.actor === u.id ? 'by customer' : `by ${e.actor_type ?? ''} ${e.actor}`}</span>
                {e.reason && <span className="text-ink-2">“{e.reason}”</span>}
                <span className="ml-auto text-ink-3">{ago(e.at ?? '')}</span>
              </li>
            ))}
          </ul>
        </Card>
      ) : <p className="text-sm text-ink-3">Nothing logged.</p>}
    </>
  )
}

type Check = { group: string; name: string; state: 'ok' | 'warn' | 'fail'; detail: string }
type Incident = { id: number; key: string; severity: 'error' | 'warn'; title: string; detail: string | null; started_at: string; resolved_at: string | null }
type EngineInfo = { reachable: boolean; ok: boolean; code: string | null; site_code: string | null; same_code: boolean | null; workers: Record<string, { ok: boolean; seconds_ago: number | null }>; error: string | null }
type SystemInfo = {
  engine?: EngineInfo
  checks: Check[]
  alerts: Incident[]
  workers: { name: string; healthy: boolean; status: Record<string, unknown> | null }[]
  my_telegram: { linked: boolean; status: string; phone_hint: string | null; last_error: string | null } | null
}
type TgTest = { status: string; request_id?: string; error?: string | null; info?: { name?: string; username?: string | null; live?: boolean } | null }

const STATE_ICON = { ok: CheckCircle2, warn: CircleAlert, fail: CircleX }
const STATE_TONE = { ok: 'text-up', warn: 'text-warn', fail: 'text-down' }

/** Is everything running and configured, plus one-click tests. Values of secrets are never shown. */
export function AdminSystem() {
  const q = useQuery({ queryKey: ['admin', 'system'], queryFn: () => api<SystemInfo>('admin/system'), refetchInterval: 5000 })
  const [tg, setTg] = useState<TgTest | null>(null)
  const [tgErr, setTgErr] = useState('')
  const [tgBusy, setTgBusy] = useState(false)
  const [parse, setParse] = useState<any>(null)
  const [parseErr, setParseErr] = useState('')

  async function testTelegram() {
    setTgBusy(true)
    setTgErr('')
    setTg(null)
    try {
      let r = await post<TgTest>('admin/system/telegram-test', {})
      for (let i = 0; r.status === 'pending' && r.request_id && i < 10; i++) {
        await new Promise((ok) => setTimeout(ok, 1500))
        r = await api<TgTest>(`telegram/requests/${r.request_id}`)
      }
      setTg(r)
    } catch (e) {
      setTgErr((e as Error).message)
    } finally {
      setTgBusy(false)
    }
  }
  async function testParse() {
    setParseErr('')
    try {
      setParse(await post('admin/parse-preview', { text: 'XAUUSD BUY 2348-2350\nSL 2340\nTP 2360 / 2375' }))
    } catch (e) {
      setParseErr((e as Error).message)
    }
  }

  if (!q.data) return <Spinner />
  const groups = [...new Set(q.data.checks.map((c) => c.group))]
  const fails = q.data.checks.filter((c) => c.state === 'fail').length
  const warns = q.data.checks.filter((c) => c.state === 'warn').length
  const me = q.data.my_telegram
  return (
    <>
      <H right={<Badge tone={fails ? 'down' : warns ? 'warn' : 'up'}>{fails ? `${fails} failing` : warns ? `${warns} to check` : 'all good'}</Badge>}>System</H>
      <p className="mb-4 text-ink-2">What is running and how it is configured. Secrets show only as set or missing, never their values. Refreshes every 5 seconds.</p>
      <EngineTest />

      <h2 className="mb-2 text-lg font-bold">Incidents</h2>
      <Card className="mb-6 p-0">
        {q.data.alerts.length === 0 ? (
          <p className="px-4 py-3 text-sm text-ink-2">Nothing has gone down. The watchdog checks every minute and emails you when a worker, the engine or a customer's MetaTrader stops, or errors spike.</p>
        ) : (
          <ul className="divide-y divide-line text-sm">
            {q.data.alerts.map((a) => (
              <li key={a.id} className="flex items-start gap-3 px-4 py-3">
                {a.resolved_at ? (
                  <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-up" aria-label="resolved" />
                ) : (
                  <CircleX className={clsx('mt-0.5 size-4 shrink-0', a.severity === 'warn' ? 'text-warn' : 'text-down')} aria-label="open" />
                )}
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                  <span className="font-semibold">
                    {a.title} {!a.resolved_at && <Badge tone={a.severity === 'warn' ? 'warn' : 'down'}>open</Badge>}
                  </span>
                  {a.detail && <span className="min-w-0 break-words text-ink-2">{a.detail}</span>}
                  <span className="text-xs text-ink-3">
                    started {ago(a.started_at)}{a.resolved_at ? `, recovered ${ago(a.resolved_at)}` : ''}
                  </span>
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <h2 className="mb-2 text-lg font-bold">Tests</h2>
      <div className="mb-6 grid grid-cols-1 gap-3 md:grid-cols-2">
        <Card className="min-w-0">
          <span className="block font-semibold">Telegram connection</span>
          <span className="mb-3 block text-sm text-ink-2">
            Sends a test note to <b>your own</b> Telegram Saved Messages through the engine. Proves the API keys, your session and the reader all work.
          </span>
          {me?.linked ? (
            <Button busy={tgBusy} onClick={testTelegram}>
              <Send className="size-4" /> Send test to my Saved Messages
            </Button>
          ) : (
            <p className="text-sm">
              Your admin account has no Telegram linked yet. <Link className="font-semibold text-brand" to="/start/telegram">Connect Telegram</Link>, then come back.
            </p>
          )}
          {tg && (
            <div className="mt-3 text-sm">
              {tg.status === 'test_ok' ? (
                <span className="text-up">
                  ✓ Sent to {tg.info?.name || 'your account'}{tg.info?.username ? ` (@${tg.info.username})` : ''}'s Saved Messages
                  {tg.info?.live ? ', through the live reader.' : '. The reader is not connected in this engine, so a one-off session was used.'}
                </span>
              ) : tg.status === 'pending' ? (
                <span className="text-warn">No answer from the engine yet. Check that the intake worker and the event consumer are running (see below).</span>
              ) : (
                <span className="text-down">{tg.error || tg.status}</span>
              )}
            </div>
          )}
          <div className="mt-2"><ErrorNote>{tgErr}</ErrorNote></div>
        </Card>
        <Card className="min-w-0">
          <span className="block font-semibold">Signal parser</span>
          <span className="mb-3 block text-sm text-ink-2">Parses a sample gold signal through the engine. Nothing is stored or traded.</span>
          <Button variant="soft" onClick={testParse}>
            <FlaskConical className="size-4" /> Parse a sample signal
          </Button>
          {parse && (
            <p className="mt-3 text-sm">
              <Badge tone={parse.status === 'parsed' ? 'up' : 'down'}>{parse.status}</Badge>{' '}
              {parse.signal ? `${parse.signal.kind} ${parse.signal.side} ${parse.signal.symbol}, SL ${parse.signal.sl}, TP ${parse.signal.tps?.join(' / ')}` : parse.reason}{' '}
              <Link className="font-semibold text-brand" to={`${A}/parser`}>Open parser lab</Link>
            </p>
          )}
          <div className="mt-2"><ErrorNote>{parseErr}</ErrorNote></div>
        </Card>
      </div>

      {groups.map((g) => (
        <section key={g} className="mb-5">
          <h2 className="mb-2 text-lg font-bold">{g}</h2>
          <Card className="p-0">
            <ul className="divide-y divide-line text-sm">
              {q.data!.checks.filter((c) => c.group === g).map((c) => {
                const Icon = STATE_ICON[c.state]
                return (
                  <li key={c.name} className="flex items-start gap-3 px-4 py-3">
                    <Icon className={clsx('mt-0.5 size-4 shrink-0', STATE_TONE[c.state])} aria-label={c.state} />
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:gap-4">
                      <span className="font-semibold sm:w-64 sm:shrink-0">{c.name}</span>
                      <span className="min-w-0 break-words text-ink-2">{c.detail}</span>
                    </span>
                  </li>
                )
              })}
            </ul>
          </Card>
        </section>
      ))}
    </>
  )
}

/** Grant, extend or revoke trial access. Every change is in the audit log with the reason. */
function TrialAccess({ state, until: end, onRun, busy }: { state: string; until: string | null; busy: boolean; onRun: (body: object, confirm?: string) => void }) {
  const [days, setDays] = useState('7')
  const [reason, setReason] = useState('')
  const n = Math.max(1, Math.min(90, Number(days) || 7))
  const canGrant = !['trial', 'active', 'canceling', 'grace'].includes(state)
  return (
    <Card className="mb-4">
      <span className="block font-semibold">Trial access</span>
      <p className="mt-1 text-sm text-ink-2">Now: {ACCESS[state] ?? state}{end ? ` · period ends ${until(end)}` : ''}. Revoking stops new copies only: open trades, stop losses and take profits are left as they are.</p>
      <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-[100px_1fr]">
        <label className="text-sm font-semibold text-ink-2">Days<input className="mt-1 w-full rounded-xl border border-line bg-surface-2 px-3 py-2" inputMode="numeric" value={days} onChange={(e) => setDays(e.target.value)} /></label>
        <label className="text-sm font-semibold text-ink-2">Reason (required to revoke)<input className="mt-1 w-full rounded-xl border border-line bg-surface-2 px-3 py-2" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={300} /></label>
      </div>
      <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
        <Button variant="soft" busy={busy} disabled={!canGrant} onClick={() => onRun({ action: 'grant', days: n, reason: reason || null }, `Start a ${n}-day trial for this customer?`)}>Grant trial</Button>
        <Button variant="soft" busy={busy} disabled={state === 'none'} onClick={() => onRun({ action: 'extend', days: n, reason: reason || null }, `Add ${n} days to this customer's current period?`)}>Extend by {n} days</Button>
        <Button variant="danger" busy={busy} disabled={state !== 'trial' || reason.trim().length < 3} onClick={() => onRun({ action: 'revoke', reason }, 'End this trial now? Open trades are not closed.')}>Revoke trial</Button>
      </div>
    </Card>
  )
}
