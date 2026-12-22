import { NumberField, Section, Switch } from './Channels'

type Props = {
  on: boolean; onChange: (v: boolean) => void
  onNow: boolean; setOnNow: (v: boolean) => void
  safety: string; setSafety: (v: string) => void
  useTps: boolean; setUseTps: (v: boolean) => void
  hold: string; setHold: (v: string) => void
}

/** "Bank half, protect the rest": one switch, and its few choices once it is on. */
export function StrategySection({ on, onChange, onNow, setOnNow, safety, setSafety, useTps, setUseTps, hold, setHold }: Props) {
  return (
    <Section title="Strategy">
      <Switch
        title="Bank half, protect the rest"
        hint="When the channel says to take profit, half is closed and the stop loss on the other half moves to your entry price."
        on={on}
        onChange={onChange}
      />
      {on && (
        <>
          <Switch
            title={'Enter right away on "BUY NOW"'}
            hint={onNow ? 'Enters at the live price with a safety stop loss, then uses the channel\'s stop loss.' : 'Off: waits up to 15 minutes for the price in the signal, and skips it if the price never comes.'}
            on={onNow}
            onChange={setOnNow}
          />
          {onNow && <NumberField title="Safety stop loss" unit="pips" hint="On gold, 100 pips is $10" value={safety} onChange={setSafety} />}
          <Switch title="Use the channel's take profits" hint="Off: only the stop loss is used, and the second half keeps running." on={useTps} onChange={setUseTps} />
          <NumberField title="Close what is left after" unit="hours" placeholder="Never" hint="Counted from your entry. Leave empty for no time limit." value={hold === '0' ? '' : hold} onChange={setHold} />
        </>
      )}
    </Section>
  )
}
