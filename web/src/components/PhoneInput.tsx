import { ChevronDown } from 'lucide-react'
import { useMemo } from 'react'

import { COUNTRIES, type Country } from '../lib/countries'

export { COUNTRIES, type Country }

/** National number (a leading 0 is dropped) to international: "07700 900123" in the UK -> "+447700900123". */
export function toE164(country: Country, local: string): string {
  const digits = local.replace(/\D/g, '').replace(/^0+/, '')
  return `+${country.dial}${digits}`
}

function group(d: string): string {
  return d.replace(/(\d{3})(?=\d)/g, '$1 ').trim()
}

export function PhoneInput({
  country,
  setCountry,
  value,
  setValue,
  error,
  onEnter,
}: {
  country: Country
  setCountry: (c: Country) => void
  value: string
  setValue: (v: string) => void
  error?: string
  onEnter?: () => void
}) {
  const shown = useMemo(() => group(value.replace(/\D/g, '').replace(/^0+/, '')), [value])
  return (
    <div>
      <div className={`flex h-15 items-stretch overflow-hidden rounded-2xl border bg-surface transition focus-within:border-brand focus-within:ring-4 focus-within:ring-brand/15 ${error ? 'border-down' : 'border-line'}`}>
        <label className="relative flex items-center gap-1.5 border-r border-line pr-2 pl-4">
          <span className="text-2xl leading-none">{country.flag}</span>
          <span className="text-[17px] font-medium">+{country.dial}</span>
          <ChevronDown className="size-4 text-ink-3" />
          <select
            aria-label="Country"
            className="absolute inset-0 opacity-0"
            value={country.code}
            onChange={(e) => setCountry(COUNTRIES.find((c) => c.code === e.target.value) ?? country)}
          >
            {COUNTRIES.map((c) => (
              <option key={c.code} value={c.code}>
                {c.flag} {c.name} (+{c.dial})
              </option>
            ))}
          </select>
        </label>
        <input
          aria-label="Phone number"
          inputMode="tel"
          autoComplete="tel-national"
          autoFocus
          placeholder="Phone number"
          className="min-w-0 flex-1 bg-transparent px-3 text-[19px] tracking-wide outline-none tabular placeholder:text-ink-3"
          value={shown}
          onChange={(e) => setValue(e.target.value.replace(/[^\d]/g, '').slice(0, 15))}
          onKeyDown={(e) => e.key === 'Enter' && onEnter?.()}
        />
      </div>
      {error && <p className="mt-2 text-sm text-down">{error}</p>}
    </div>
  )
}
