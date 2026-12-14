import { useNavigate } from 'react-router'
import { FeedbackHost, openFeedback } from '../../components/Feedback'
import { InstallCard } from '../../components/Install'
import { Button, Step } from '../../components/ui'
import { useSession } from '../../lib/session'
import { Confetti, TgArt } from './Telegram'

export default function Done() {
  const nav = useNavigate()
  const { user } = useSession()
  const n = user?.onboarding.channels ?? 0
  return (
    <Step
      back={false}
      art={<TgArt done />}
      title="You're all set"
      subtitle={`PipStream is now watching ${n} channel${n === 1 ? '' : 's'}. The next signal they post is copied to your practice account, and you'll get an alert.`}
      action={
        <Button block onClick={() => nav('/app', { replace: true })}>
          Go to my dashboard
        </Button>
      }
    >
      <Confetti />
      <div className="rounded-2xl border border-line bg-surface p-4 text-[14.5px] text-ink-2">
        <p className="font-semibold text-ink">Test safely before any real money</p>
        <ol className="mt-2 list-decimal space-y-1.5 pl-5">
          <li>Watch a few signals land on the Practice account. Open each in <b>Activity</b> to see exactly how it was read and sized.</li>
          <li>Send yourself a test signal from <b>Channels → Test</b>, or try any post in the <b>Sandbox</b>.</li>
          <li>Then connect a MetaTrader <b>demo</b> account and keep testing until you're comfortable with how it behaves.</li>
          <li>Going live is your call, never a requirement. Demo results can differ from live (spreads, slippage, broker rules).</li>
          <li>To stop at any moment: <b>Pause copying</b> on Home.</li>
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
