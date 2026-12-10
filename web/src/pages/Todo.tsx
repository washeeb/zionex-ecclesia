import { Card, PageHead, Reminders, useLoad, type Reminder } from '@washeeb/zionex-office-ui'
import { get } from '../api'
import { ErrorBar } from '../components/ui'

/** To-do: everything waiting for this person, urgent first (the Church Portal shows the same in a panel). */
export function Todo() {
  const { data, error } = useLoad(() => get<{ reminders: Reminder[] }>('/api/portal'), [])
  return (
    <>
      <PageHead title="To-do" hint="What is waiting for you, most urgent first. Each line opens the page where you deal with it." />
      <ErrorBar error={error || null} />
      <Card>{data ? <Reminders items={data.reminders} empty="Nothing is waiting for you. Well done." /> : 'Loading…'}</Card>
    </>
  )
}
