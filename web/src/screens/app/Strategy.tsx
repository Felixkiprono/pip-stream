import { NumberField, Section, Switch } from './Channels'

type Props = {
  on: boolean; onChange: (v: boolean) => void
  lots: number
  onNow: boolean; setOnNow: (v: boolean) => void
  useTps: boolean; setUseTps: (v: boolean) => void
  hold: string; setHold: (v: string) => void
}

/** "Bank half, protect the rest": one switch, and its few choices once it is on. Only accounts with
 *  access see it (User.algorithm). */
export function StrategySection({ on, onChange, lots, onNow, setOnNow, useTps, setUseTps, hold, setHold }: Props) {
  return (
    <Section title="Strategy">
      <Switch
        title="Bank half, protect the rest"
        hint={useTps
          ? 'On the channel\'s first profit post, half is closed and the stop loss moves to your entry price. The rest closes at the channel\'s take profits.'
          : `On the channel's first profit post, half is closed and the stop loss moves to your entry price.${lots >= 0.04 ? ' Then half of what is left closes every 50 pips.' : ''}`}
        on={on}
        onChange={onChange}
      />
      {on && (
        <>
          <Switch
            title={'Enter right away on "BUY NOW"'}
            hint={onNow ? 'Enters at the live price with no stop loss, then takes the stop loss from the next signal. If none comes within 3 minutes, the trade is closed.' : 'Off: waits up to 15 minutes for the price in the signal, and skips it if the price never comes.'}
            on={onNow}
            onChange={setOnNow}
          />
          <Switch title="Use the channel's take profits" hint="Off: only the stop loss is used, and the last part keeps running." on={useTps} onChange={setUseTps} />
          <NumberField title="Close what is left after" unit="hours" placeholder="Never" hint="Counted from your entry. Leave empty for no time limit." value={hold === '0' ? '' : hold} onChange={setHold} />
        </>
      )}
    </Section>
  )
}
