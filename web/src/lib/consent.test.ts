// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.fn(() => Promise.resolve())
vi.mock('./api', () => ({ post: (...a: unknown[]) => post(...(a as [])) }))

describe('cookie consent', () => {
  beforeEach(() => {
    localStorage.clear()
    document.head.innerHTML = ''
    post.mockClear()
    vi.resetModules()
  })

  it('blocks optional scripts until the visitor accepts', async () => {
    const c = await import('./consent')
    c.loadOptionalScript('analytics', 'https://analytics.example/a.js')
    c.loadOptionalScript('marketing', 'https://ads.example/p.js')
    expect(c.hasConsent('analytics')).toBe(false)
    expect(document.querySelectorAll('script').length).toBe(0)

    c.saveConsent({ analytics: true, marketing: false }, 'custom')
    expect(document.querySelector('script[src="https://analytics.example/a.js"]')).not.toBeNull()
    expect(document.querySelector('script[src="https://ads.example/p.js"]')).toBeNull()
  })

  it('rejecting loads nothing and records the choice with version and categories', async () => {
    const c = await import('./consent')
    c.loadOptionalScript('analytics', 'https://analytics.example/a.js')
    c.saveConsent({ analytics: false, marketing: false }, 'reject_optional')
    expect(document.querySelectorAll('script').length).toBe(0)
    expect(c.readConsent()).toMatchObject({ v: c.COOKIE_POLICY_VERSION, analytics: false, marketing: false })
    expect(post).toHaveBeenCalledWith('consent', expect.objectContaining({ action: 'reject_optional', version: c.COOKIE_POLICY_VERSION,
      categories: { analytics: false, marketing: false } }))
  })

  it('a choice for an older policy version counts as no choice', async () => {
    localStorage.setItem('ps.consent', JSON.stringify({ id: 'x', v: '2020-01-01', at: '', analytics: true, marketing: true }))
    const c = await import('./consent')
    expect(c.readConsent()).toBeNull()
    expect(c.hasConsent('analytics')).toBe(false)
  })
})
