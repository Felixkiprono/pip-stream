import { useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { createContext, useContext, type ReactNode } from 'react'
import { api, ApiError, post } from './api'
import type { User } from './types'
import { setAdminBase } from './admin'

type Session = { user: User | null; loading: boolean; error: Error | null; refresh: () => Promise<User | null> }
const Ctx = createContext<Session>({
  user: null,
  loading: true,
  error: null,
  refresh: async () => null,
})

export function SessionProvider({ children }: { children: ReactNode }) {
  const qc = useQueryClient()
  const q = useQuery({
    queryKey: ['me'],
    queryFn: async () => {
      const r = await api<{ user: User | null }>('auth/me')
      setAdminBase(r.user?.admin_path) // staff: where the console is
      return r
    },
    staleTime: 30_000,
  })
  return (
    <Ctx.Provider
      value={{
        user: q.data?.user ?? null,
        loading: q.isLoading,
        // auth/me failed (server error, network) and we have no answer: not the same as signed out
        error: q.data ? null : q.error,
        // re-asks the server and returns who it says is signed in (null: this browser has no session)
        refresh: async () => {
          await qc.invalidateQueries({ queryKey: ['me'] })
          return qc.getQueryData<{ user: User | null }>(['me'])?.user ?? null
        },
      }}
    >
      {children}
    </Ctx.Provider>
  )
}

export const useSession = () => useContext(Ctx)

/**
 * After a sign-in answered OK: ask the server again who is signed in, so a session the browser
 * didn't keep (cookie refused: plain http with secure cookies, wrong cookie domain) or a failing
 * auth/me shows an error here instead of a silent bounce from the next page back to /login.
 */
export async function confirmSignedIn(qc: QueryClient): Promise<User> {
  await qc.invalidateQueries({ queryKey: ['me'] })
  const st = qc.getQueryState<{ user: User | null }, Error>(['me'])
  if (st?.error && st.errorUpdatedAt >= st.dataUpdatedAt) {
    throw new ApiError((st.error as ApiError).status ?? 0, `Signed in, but checking your session failed: ${st.error.message}`)
  }
  const user = st?.data?.user
  if (!user) {
    throw new ApiError(0, "Signed in, but this browser didn't keep the session. Open the site's https:// address with cookies allowed, then sign in again.")
  }
  return user
}

const STAFF = ['viewer', 'support', 'admin', 'superadmin'] as const
export type StaffRole = (typeof STAFF)[number]

/** Every staff role (viewer, support, admin, superadmin) opens the admin console. */
export const isAdmin = (u?: User | null) => !!u && (STAFF as readonly string[]).includes(u.role)

/** At least this staff role: viewer < support < admin < superadmin. */
export const can = (u: User | null | undefined, min: StaffRole) => !!u && STAFF.indexOf(u.role as StaffRole) >= STAFF.indexOf(min)

/** Where a signed-in staff member's console is (the hidden path), or the customer app. */
export const homeFor = (u: User) => (isAdmin(u) && u.admin_path ? u.admin_path : nextStep(u))

/** Where a signed-in customer should land: the first unfinished onboarding step, else home. */
export function nextStep(u: User): string {
  const s = u.onboarding.steps
  if (!s.telegram) return '/start/telegram'
  if (!s.channels) return '/start/channels'
  if (!s.style) return '/start/style'
  return '/app'
}

/**
 * Sign out without waiting: the app forgets the account and shows the home page at once, and
 * the server ends the session in the background (the next sign-in waits for it, so the two
 * can't cross).
 */
let signingOut: Promise<unknown> = Promise.resolve()
export function signOut(qc: QueryClient, nav: (to: string, o?: { replace?: boolean }) => void) {
  qc.cancelQueries()
  qc.setQueryData(['me'], { user: null })
  nav('/', { replace: true })
  signingOut = post('auth/logout').catch(() => {}).finally(() => qc.removeQueries({ predicate: (q) => q.queryKey[0] !== 'me' }))
  return signingOut
}
export const afterSignOut = () => signingOut
