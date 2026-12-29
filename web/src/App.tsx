import { useQuery } from '@tanstack/react-query'
import { lazy, Suspense, type ReactNode } from 'react'
import { Navigate, Route, Routes, useLocation } from 'react-router'
import { AppShell } from './components/AppShell'
import { CookieConsent } from './components/CookieConsent'
import { ErrorNote, Spinner } from './components/ui'
import { api } from './lib/api'
import { isAdmin, useSession } from './lib/session'
import { A, adminKnown } from './lib/admin'
import type { Home } from './lib/types'
import Auth from './screens/onboarding/Auth'
import Broker from './screens/onboarding/Broker'
import Channels from './screens/onboarding/Channels'
import Done from './screens/onboarding/Done'
import Plan from './screens/onboarding/Plan'
import Style from './screens/onboarding/Style'
import TestChannel from './screens/onboarding/TestChannel'
import { TgCode, TgLinked, TgPassword, TgPhone, TgQr } from './screens/onboarding/Telegram'
import Welcome from './screens/onboarding/Welcome'
import { ForgotPassword, ResetPassword, VerifyEmail } from './screens/onboarding/Password'
import Landing from './screens/Landing'
import Legal from './screens/Legal'
import GuidePage, { AppGuide } from './screens/Guide'
import RiskManagerPage from './screens/RiskManager'
import StatusPage from './screens/Status'
import AlertsScreen from './screens/app/Alerts'
import BillingScreen from './screens/app/Billing'
import BrokersScreen from './screens/app/Brokers'
import ChannelsScreen from './screens/app/Channels'
import HomeScreen from './screens/app/Home'
import SettingsScreen from './screens/app/Settings'
import TradesScreen from './screens/app/Trades'
import DetailScreen from './screens/app/Detail'
import HistoryScreen, { HistoryDetail } from './screens/app/History'
import SecurityScreen from './screens/app/Security'
import SandboxScreen from './screens/app/Sandbox'
import HostingScreen from './screens/app/Hosting'
import ResultsScreen from './screens/app/Results'
import RecordsScreen from './screens/app/Records'
import WhatsNewScreen from './screens/app/WhatsNew'
import { ParsingLog, PositionLog, SignalLog, TradeLog } from './screens/app/Logs'

// The admin console is only for staff: keep it out of the customer download.
const Admin = {
  Layout: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminLayout }))),
  Overview: lazy(() => import('./screens/admin/Overview')),
  Channels: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminChannels }))),
  Parser: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminParser }))),
  Review: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminReview }))),
  Skipped: lazy(() => import('./screens/admin/Skipped')),
  Users: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminUsers }))),
  Audit: lazy(() => import('./screens/admin/Audit')),
  Feedback: lazy(() => import('./screens/admin/Feedback')),
  Hosting: lazy(() => import('./screens/admin/Hosting')),
  EarlyAccess: lazy(() => import('./screens/admin/EarlyAccess')),
  Plans: lazy(() => import('./screens/admin/Plans')),
  Members: lazy(() => import('./screens/admin/Members')),
  Member: lazy(() => import('./screens/admin/Members').then((m) => ({ default: m.AdminMember }))),
  User: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminUser }))),
  System: lazy(() => import('./screens/admin/Admin').then((m) => ({ default: m.AdminSystem }))),
  Email: lazy(() => import('./screens/admin/Email')),
  Bot: lazy(() => import('./screens/admin/Bot')),
  Inbox: lazy(() => import('./screens/admin/Inbox')),
  Support: lazy(() => import('./screens/admin/Bot').then((m) => ({ default: m.AdminSupport }))),
  SupportChat: lazy(() => import('./screens/admin/Bot').then((m) => ({ default: m.AdminSupportChat }))),
  Insights: lazy(() => import('./screens/admin/Insights')),
  Brokers: lazy(() => import('./screens/admin/Insights').then((m) => ({ default: m.AdminBrokers }))),
  Activity: lazy(() => import('./screens/admin/Insights').then((m) => ({ default: m.AdminActivity }))),
  Visitors: lazy(() => import('./screens/admin/Insights').then((m) => ({ default: m.AdminVisitors }))),
  Revenue: lazy(() => import('./screens/admin/Insights').then((m) => ({ default: m.AdminRevenue }))),
  Login: lazy(() => import('./screens/admin/Security').then((m) => ({ default: m.AdminLogin }))),
  Team: lazy(() => import('./screens/admin/Team')),
  Profile: lazy(() => import('./screens/admin/Profile')),
}

function RequireUser({ admin, children }: { admin?: boolean; children: ReactNode }) {
  const { user, loading, error, refresh } = useSession()
  const loc = useLocation()
  if (loading) return <Spinner />
  // the sign-in check itself failed: say so, rather than sending a signed-in person to /login
  if (!user && error) {
    return (
      <div className="mx-auto max-w-md space-y-3 px-5 py-16 text-center">
        <ErrorNote>We couldn't check your sign-in: {error.message}</ErrorNote>
        <button type="button" className="font-semibold text-brand" onClick={() => refresh()}>Try again</button>
      </div>
    )
  }
  if (!user) return <Navigate to={admin ? `${A}/login` : '/login'} replace state={{ from: loc.pathname }} />
  if (admin && !isAdmin(user)) return <Navigate to="/app" replace />
  return <>{children}</>
}

function Shell() {
  const unread = useQuery({ queryKey: ['home'], queryFn: () => api<Home>('home'), select: (h) => h.unread })
  return <AppShell badge={unread.data} />
}

export default function App() {
  useSession() // re-render once auth/me answers: it tells staff where the console is
  return (
    <Suspense fallback={<Spinner />}>
      <Routes>
        <Route path="/" element={<Landing />} />
        <Route path="/terms" element={<Legal doc="terms" />} />
        <Route path="/privacy" element={<Legal doc="privacy" />} />
        <Route path="/risk" element={<Navigate to="/risk-disclosure" replace />} />
        <Route path="/risk-disclosure" element={<Legal doc="risk" />} />
        <Route path="/what-we-do" element={<Navigate to="/how-it-works" replace />} />
        <Route path="/software-licence" element={<Navigate to="/terms#licence" replace />} />
        <Route path="/founding-terms" element={<Legal doc="founding" />} />
        <Route path="/acceptable-use" element={<Navigate to="/terms#acceptable-use" replace />} />
        <Route path="/cookies" element={<Legal doc="cookies" />} />
        <Route path="/how-it-works" element={<Legal doc="how" />} />
        <Route path="/guide" element={<GuidePage />} />
        <Route path="/riskmanager" element={<RiskManagerPage />} />
        <Route path="/status" element={<StatusPage />} />
        <Route path="/welcome" element={<Welcome />} />
        <Route path="/signup" element={<Auth mode="signup" />} />
        <Route path="/login" element={<Auth mode="login" />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />
        <Route path="/reset-password" element={<ResetPassword />} />
        <Route path="/verify-email" element={<VerifyEmail />} />

        <Route path="/start/telegram" element={<RequireUser><TgPhone /></RequireUser>} />
        <Route path="/start/code" element={<RequireUser><TgCode /></RequireUser>} />
        <Route path="/start/password" element={<RequireUser><TgPassword /></RequireUser>} />
        <Route path="/start/qr" element={<RequireUser><TgQr /></RequireUser>} />
        <Route path="/start/linked" element={<RequireUser><TgLinked /></RequireUser>} />
        <Route path="/start/channels" element={<RequireUser><Channels /></RequireUser>} />
        <Route path="/start/test" element={<RequireUser><TestChannel /></RequireUser>} />
        <Route path="/start/broker" element={<RequireUser><Broker /></RequireUser>} />
        <Route path="/start/style" element={<RequireUser><Style /></RequireUser>} />
        <Route path="/start/plan" element={<RequireUser><Plan /></RequireUser>} />
        <Route path="/start/done" element={<RequireUser><Done /></RequireUser>} />

        <Route path="/app" element={<RequireUser><Shell /></RequireUser>}>
          <Route index element={<HomeScreen />} />
          <Route path="trades" element={<TradesScreen />} />
          <Route path="channels" element={<ChannelsScreen />} />
          <Route path="alerts" element={<AlertsScreen />} />
          <Route path="inbox" element={<Navigate to="/app/alerts" replace />} />
          <Route path="alerts/:id" element={<DetailScreen kind="alerts" />} />
          <Route path="trades/:id" element={<DetailScreen kind="trades" />} />
          <Route path="signals/:id" element={<DetailScreen kind="signals" />} />
          <Route path="settings" element={<SettingsScreen />} />
          <Route path="billing" element={<BillingScreen />} />
          <Route path="brokers" element={<BrokersScreen />} />
          <Route path="guide" element={<AppGuide />} />
          <Route path="results" element={<ResultsScreen />} />
          <Route path="history" element={<RecordsScreen />} />
          <Route path="signal-log" element={<SignalLog />} />
          <Route path="trade-log" element={<TradeLog />} />
          <Route path="position-log" element={<PositionLog />} />
          <Route path="parsing-log" element={<ParsingLog />} />
          <Route path="activity" element={<HistoryScreen />} />
          <Route path="activity/:id" element={<HistoryDetail />} />
          <Route path="security" element={<SecurityScreen />} />
          <Route path="sandbox" element={<SandboxScreen />} />
          <Route path="hosting" element={<HostingScreen />} />
          <Route path="whats-new" element={<WhatsNewScreen />} />
        </Route>

        {/* the admin console: only at its hidden path, which customers' browsers never learn */}
        {adminKnown() && <Route path={`${A}/login`} element={<Admin.Login />} />}
        {adminKnown() && <Route path={A} element={<RequireUser admin><Admin.Layout /></RequireUser>}>
          <Route index element={<Admin.Overview />} />
          <Route path="channels" element={<Admin.Channels />} />
          <Route path="parser" element={<Admin.Parser />} />
          <Route path="review" element={<Admin.Review />} />
          <Route path="skipped" element={<Admin.Skipped />} />
          <Route path="users" element={<Admin.Users />} />
          <Route path="users/:id" element={<Admin.User />} />
          <Route path="members" element={<Admin.Members />} />
          <Route path="members/:id" element={<Admin.Member />} />
          <Route path="audit" element={<Admin.Audit />} />
          <Route path="feedback" element={<Admin.Feedback />} />
          <Route path="hosting" element={<Admin.Hosting />} />
          <Route path="early-access" element={<Admin.EarlyAccess />} />
          <Route path="plans" element={<Admin.Plans />} />
          <Route path="system" element={<Admin.System />} />
          <Route path="email" element={<Admin.Email />} />
          <Route path="bot" element={<Admin.Bot />} />
          <Route path="inbox" element={<Admin.Inbox />} />
          <Route path="support" element={<Admin.Support />} />
          <Route path="support/:chat" element={<Admin.SupportChat />} />
          <Route path="insights" element={<Admin.Insights />} />
          <Route path="revenue" element={<Admin.Revenue />} />
          <Route path="brokers" element={<Admin.Brokers />} />
          <Route path="activity" element={<Admin.Activity />} />
          <Route path="visitors" element={<Admin.Visitors />} />
          <Route path="team" element={<Admin.Team />} />
          <Route path="profile" element={<Admin.Profile />} />
        </Route>}
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
      <CookieConsent />
    </Suspense>
  )
}
