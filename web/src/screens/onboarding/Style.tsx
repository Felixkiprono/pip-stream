import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useNavigate } from 'react-router'
import { TradeSize } from '../../components/TradeSize'
import { Button, ErrorNote, Spinner, Step } from '../../components/ui'
import { api } from '../../lib/api'
import { saveRule } from '../../lib/rules'
import { useTrading } from '../../lib/trading'
import { useSession } from '../../lib/session'
import type { MyChannel, Rule, Style as StyleT } from '../../lib/types'

export default function Style() {
  const nav = useNavigate()
  const qc = useQueryClient()
  const { refresh } = useSession()
  const styles = useQuery({ queryKey: ['styles'], queryFn: () => api<{ styles: StyleT[] }>('styles') })
  const chans = useQuery({ queryKey: ['channels'], queryFn: () => api<{ channels: MyChannel[] }>('channels') })
  const [style, setStyle] = useState<Rule['style']>('balanced')
  const [lots, setLots] = useState('0.02')
  const account = useTrading().data?.accounts.find((a) => a.id === chans.data?.channels[0]?.rule?.broker_account_id)
  const [busy, setBusy] = useState(false)
  const [err, setErr] = useState('')

  async function save() {
    setBusy(true)
    setErr('')
    try {
      for (const c of chans.data?.channels ?? []) {
        await saveRule(c.id, { style, fixed_lots: style === 'fixed' ? Math.max(Number(lots) || 0.01, 0.01) : undefined, broker_account_id: c.rule?.broker_account_id })
      }
      await refresh()
      qc.invalidateQueries({ queryKey: ['channels'] })
      nav('/start/plan')
    } catch (e) {
      setErr((e as Error).message)
    } finally {
      setBusy(false)
    }
  }

  const n = chans.data?.channels.length ?? 0
  return (
    <Step
      step={6}
      title="How big should each trade be?"
      subtitle="Not sure? Keep what is picked. You can change it any time."
      action={
        <Button block busy={busy} disabled={!n} onClick={save}>
          Continue
        </Button>
      }
    >
      {styles.isLoading ? <Spinner /> : <TradeSize value={style} onChange={setStyle} styles={styles.data?.styles ?? []} lots={lots} setLots={setLots} account={account} />}
      <ErrorNote>{err}</ErrorNote>
    </Step>
  )
}
