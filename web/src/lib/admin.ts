// The admin console lives at a hidden path (PS_ADMIN_PATH on the server), never /admin. The
// public JavaScript doesn't contain it: the server puts it in a <meta name="ps-admin"> on the
// console's own pages, and auth/me tells signed-in staff (admin_path). Customers never learn it.

const fromMeta = typeof document !== 'undefined' ? document.querySelector<HTMLMetaElement>('meta[name="ps-admin"]')?.content || null : null

/** "/<hidden path>", or null when this browser doesn't know it. Live: updated once auth/me answers. */
export let A: string = fromMeta ?? ''

export const adminKnown = () => A !== ''

export function setAdminBase(path?: string | null) {
  if (path && !A) A = path
}

/** "admin/overview" -> "<hidden>/overview" for the API (/api/v1/<hidden>/...). */
export function adminApi(path: string): string {
  if (!path.startsWith('admin/') || !A) return path
  return A.slice(1) + path.slice(5)
}
