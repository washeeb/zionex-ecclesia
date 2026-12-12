import '@washeeb/zionex-office-ui/styles.css'
import { Loader, PageBody, ZionexProvider, trackInput, useDark } from '@washeeb/zionex-office-ui'
import { type ReactNode } from 'react'
import { ZOE } from './brand'
import { Shell } from './components/Shell'
import { Account } from './pages/Account'
import { AttendanceReportPage } from './pages/attendance/AttendanceReport'
import { AttendanceSetupPage } from './pages/attendance/AttendanceSetup'
import { CheckInPage } from './pages/attendance/CheckIn'
import { ChildrenPage } from './pages/attendance/Children'
import { ServiceDetail } from './pages/attendance/ServiceDetail'
import { ServicesPage } from './pages/attendance/Services'
import { Audit } from './pages/Audit'
import { CarePage } from './pages/care/Care'
import { CareDetail } from './pages/care/CareDetail'
import { PrayerPage } from './pages/care/Prayer'
import { PrayerChainsPage } from './pages/care/PrayerChains'
import { ChurchDetailsPage } from './pages/ChurchDetails'
import { DepartmentsPage } from './pages/Departments'
import { EventDetail } from './pages/events/EventDetail'
import { RotaDetail } from './pages/planning/RotaDetail'
import { RotasPage } from './pages/planning/Rotas'
import { ServicePlanDetail } from './pages/planning/ServicePlanDetail'
import { ServicePlansPage } from './pages/planning/ServicePlans'
import { SongsPage } from './pages/planning/Songs'
import { EventsPage } from './pages/events/Events'
import { MyTasksPage, ProjectDetail, ProjectsPage } from './pages/projects/Projects'
import { LoansPage, PropertyDetail, PropertyPage } from './pages/inventory/Property'
import { SuppliesPage, SupplyDetail } from './pages/inventory/Supplies'
import { LivePage, SermonDetail, SermonsPage } from './pages/media/Media'
import { PodcastPage } from './pages/media/Podcast'
import { GroupDetail } from './pages/groups/GroupDetail'
import { GroupsPage } from './pages/groups/Groups'
import { LeadersPage } from './pages/groups/Leaders'
import { MinistriesPage } from './pages/groups/Ministries'
import { Home } from './pages/Home'
import { LicencePage } from './pages/Licence'
import { BackupsPage } from './pages/Backups'
import { ComposePage } from './pages/messages/Compose'
import { MessageDetail } from './pages/messages/MessageDetail'
import { MessagesPage } from './pages/messages/Messages'
import { MessageSettingsPage } from './pages/messages/Settings'
import { NoticesPage } from './pages/messages/Notices'
import { CountPage, CountsPage } from './pages/giving/Counts'
import { FundsPage, TotalsPage } from './pages/giving/Funds'
import { GiftsPage } from './pages/giving/Gifts'
import { OnlinePaymentsPage, PaymentSettingsPage } from './pages/giving/Online'
import { PledgesPage } from './pages/giving/Pledges'
import { ReceiptsPage } from './pages/giving/Receipts'
import { BudgetsPage, CashBookPage, IncomeExpenditurePage, MoneyAccountsPage, RemittancesPage } from './pages/finance/Finance'
import { StopsPage } from './pages/messages/Stops'
import { TemplatesPage } from './pages/messages/Templates'
import { FollowUpsPage } from './pages/members/FollowUps'
import { JourneyPage } from './pages/members/Journey'
import { MemberChangesPage } from './pages/members/MemberChanges'
import { MemberDetail } from './pages/members/MemberDetail'
import { MembersPage } from './pages/members/Members'
import { RolesPage } from './pages/Roles'
import { SetUpTwoStep, ChangePassword } from './pages/SetUpTwoStep'
import { Setup } from './pages/Setup'
import { SignIn } from './pages/SignIn'
import { StaffPage } from './pages/Staff'
import { StructurePage } from './pages/Structure'
import { Todo } from './pages/Todo'
import { usePath } from './router'
import { SessionProvider, useSession } from './session'

trackInput()

const PAGES: Record<string, { render: () => ReactNode; narrow?: boolean }> = {
  '/': { render: () => <Home /> },
  '/todo': { render: () => <Todo />, narrow: true },
  '/setup': { render: () => <Setup />, narrow: true },
  '/church': { render: () => <ChurchDetailsPage />, narrow: true },
  '/structure': { render: () => <StructurePage /> },
  '/departments': { render: () => <DepartmentsPage /> },
  '/members': { render: () => <MembersPage /> },
  '/follow-ups': { render: () => <FollowUpsPage /> },
  '/member-changes': { render: () => <MemberChangesPage />, narrow: true },
  '/journey': { render: () => <JourneyPage />, narrow: true },
  '/events': { render: () => <EventsPage /> },
  '/projects': { render: () => <ProjectsPage /> },
  '/my-tasks': { render: () => <MyTasksPage /> },
  '/property': { render: () => <PropertyPage /> },
  '/property-loans': { render: () => <LoansPage /> },
  '/supplies': { render: () => <SuppliesPage /> },
  '/live': { render: () => <LivePage /> },
  '/sermons': { render: () => <SermonsPage /> },
  '/podcast': { render: () => <PodcastPage /> },
  '/service-plans': { render: () => <ServicePlansPage /> },
  '/rotas': { render: () => <RotasPage /> },
  '/songs': { render: () => <SongsPage /> },
  '/messages': { render: () => <MessagesPage /> },
  '/messages/new': { render: () => <ComposePage />, narrow: true },
  '/message-templates': { render: () => <TemplatesPage /> },
  '/message-stops': { render: () => <StopsPage /> },
  '/message-settings': { render: () => <MessageSettingsPage />, narrow: true },
  '/announcements': { render: () => <NoticesPage /> },
  '/giving': { render: () => <GiftsPage /> },
  '/offering-counts': { render: () => <CountsPage /> },
  '/pledges': { render: () => <PledgesPage /> },
  '/giving-funds': { render: () => <FundsPage />, narrow: true },
  '/giving-totals': { render: () => <TotalsPage /> },
  '/cash-book': { render: () => <CashBookPage /> },
  '/remittances': { render: () => <RemittancesPage /> },
  '/budgets': { render: () => <BudgetsPage /> },
  '/income-expenditure': { render: () => <IncomeExpenditurePage /> },
  '/money-accounts': { render: () => <MoneyAccountsPage /> },
  '/online-payments': { render: () => <OnlinePaymentsPage /> },
  '/receipts': { render: () => <ReceiptsPage /> },
  '/payment-settings': { render: () => <PaymentSettingsPage />, narrow: true },
  '/groups': { render: () => <GroupsPage /> },
  '/ministries': { render: () => <MinistriesPage /> },
  '/leaders': { render: () => <LeadersPage /> },
  '/check-in': { render: () => <CheckInPage /> },
  '/children': { render: () => <ChildrenPage /> },
  '/services': { render: () => <ServicesPage /> },
  '/attendance-report': { render: () => <AttendanceReportPage /> },
  '/attendance-setup': { render: () => <AttendanceSetupPage /> },
  '/care': { render: () => <CarePage /> },
  '/prayer': { render: () => <PrayerPage />, narrow: true },
  '/prayer-chains': { render: () => <PrayerChainsPage />, narrow: true },
  '/staff': { render: () => <StaffPage /> },
  '/roles': { render: () => <RolesPage /> },
  '/licence': { render: () => <LicencePage />, narrow: true },
  '/backups': { render: () => <BackupsPage /> },
  '/audit': { render: () => <Audit /> },
  '/account': { render: () => <Account />, narrow: true },
}

const centred = { display: 'grid', placeItems: 'center', height: '100%' }

function Screens({ dark }: { dark: boolean }) {
  const { loading, me, shell } = useSession()
  const path = usePath()
  if (loading) return <div style={centred}><Loader variation={ZOE} /></div>
  if (!me) return <SignIn />
  if (me.must_set_up_two_step) return <SetUpTwoStep />
  if (me.must_change_password) return <ChangePassword />
  if (!shell) return <div style={centred}><Loader variation={ZOE} /></div>
  // One record's own page: /members/<id>, /services/<id>, /care/<id>, /groups/<id>, /events/<id>, /service-plans/<id>, /rotas/<id>, /messages/<id>, /offering-counts/<id>, /projects/<id>, /property/<id>, /supplies/<id>, /sermons/<id>.
  const member = path.match(/^\/members\/([0-9a-f-]{36})$/)
  const service = path.match(/^\/services\/([0-9a-f-]{36})$/)
  const care = path.match(/^\/care\/([0-9a-f-]{36})$/)
  const group = path.match(/^\/groups\/([0-9a-f-]{36})$/)
  const event = path.match(/^\/events\/([0-9a-f-]{36})$/)
  const plan = path.match(/^\/service-plans\/([0-9a-f-]{36})$/)
  const rota = path.match(/^\/rotas\/([0-9a-f-]{36})$/)
  const message = path.match(/^\/messages\/([0-9a-f-]{36})$/)
  const count = path.match(/^\/offering-counts\/([0-9a-f-]{36})$/)
  const project = path.match(/^\/projects\/([0-9a-f-]{36})$/)
  const asset = path.match(/^\/property\/([0-9a-f-]{36})$/)
  const supply = path.match(/^\/supplies\/([0-9a-f-]{36})$/)
  const sermon = path.match(/^\/sermons\/([0-9a-f-]{36})$/)
  const page = member ? { render: () => <MemberDetail id={member[1]} />, narrow: false }
    : service ? { render: () => <ServiceDetail id={service[1]} />, narrow: false }
    : care ? { render: () => <CareDetail id={care[1]} />, narrow: true }
    : group ? { render: () => <GroupDetail id={group[1]} />, narrow: false }
    : event ? { render: () => <EventDetail id={event[1]} />, narrow: false }
    : plan ? { render: () => <ServicePlanDetail id={plan[1]} />, narrow: false }
    : rota ? { render: () => <RotaDetail id={rota[1]} />, narrow: false }
    : message ? { render: () => <MessageDetail id={message[1]} />, narrow: false }
    : count ? { render: () => <CountPage id={count[1]} />, narrow: false }
    : project ? { render: () => <ProjectDetail id={project[1]} />, narrow: false }
    : asset ? { render: () => <PropertyDetail id={asset[1]} />, narrow: false }
    : supply ? { render: () => <SupplyDetail id={supply[1]} />, narrow: false }
    : sermon ? { render: () => <SermonDetail id={sermon[1]} />, narrow: false } : (PAGES[path] ?? PAGES['/'])

  return (
    <Shell dark={dark}>
      <PageBody key={path} narrow={page.narrow} label={path === '/' ? ZOE.portal : undefined}>{page.render()}</PageBody>
    </Shell>
  )
}

/** The person's own light or dark choice (kept on the server once signed in; the computer's setting before). */
function Themed() {
  const { shell } = useSession()
  const dark = useDark(shell?.prefs.appearance ?? 'system')
  return (
    <ZionexProvider variation={ZOE} dark={dark}>
      <Screens dark={dark} />
    </ZionexProvider>
  )
}

export function App() {
  return (
    <SessionProvider>
      <Themed />
    </SessionProvider>
  )
}
