import { useNavigate } from 'react-router'
import { FeedbackHost, openFeedback } from '../../components/Feedback'
import { InstallCard } from '../../components/Install'
import { Button, Step } from '../../components/ui'
import { useTrading } from '../../lib/trading'
import { useSession } from '../../lib/session'
import { Confetti, TgArt } from './Telegram'

export default function Done() {
  const nav = useNavigate()
  const { user } = useSession()
  const live = useTrading().data?.mode === 'live'
  const n = user?.onboarding.channels ?? 0
  return (
    <Step
      back={false}
      art={<TgArt done />}
      title="You're all set"
      subtitle={`PipStream is now watching ${n} channel${n === 1 ? '' : 's'}. The next signal they post is copied to ${live ? 'your MetaTrader' : 'your practice account'}, and you'll get an alert.`}
      action={
        <Button block onClick={() => nav('/app', { replace: true })}>
          Go to Home
        </Button>
      }
    >
      <Confetti />
      <div className="rounded-2xl border border-line bg-surface p-4 text-[14.5px] text-ink-2">
        <p className="font-semibold text-ink">What to do next</p>
        <ol className="mt-2 list-decimal space-y-1.5 pl-5">
          <li>Watch a few signals and see how your channels do.</li>
          <li>Use the <b>Practice / Live</b> switch on Home to change where trades go. Try a MetaTrader <b>demo</b> account before real money. Results can differ.</li>
          <li>To stop at any time, tap <b>Pause copying</b> on Home.</li>
        </ol>
      </div>
      <p className="text-center text-sm text-ink-3">
        Was setup confusing anywhere? <button className="font-semibold text-brand" onClick={() => openFeedback({ category: 'onboarding', prompt: 'You just finished setup. What was unclear or slow?' })}>Tell us</button>
      </p>
      <FeedbackHost />
      <InstallCard />
    </Step>
  )
}
