import { FluentProvider } from '@fluentui/react-components'
import { useEffect, useState, type ReactNode } from 'react'
import { Shell } from './components/Shell'
import { Loading } from './components/ui'
import { Account } from './pages/Account'
import { Audit } from './pages/Audit'
import { ChurchDetailsPage } from './pages/ChurchDetails'
import { DepartmentsPage } from './pages/Departments'
import { Home } from './pages/Home'
import { LicencePage } from './pages/Licence'
import { RolesPage } from './pages/Roles'
import { SetUpTwoStep, ChangePassword } from './pages/SetUpTwoStep'
import { Setup } from './pages/Setup'
import { SignIn } from './pages/SignIn'
import { StaffPage } from './pages/Staff'
import { StructurePage } from './pages/Structure'
import { usePath } from './router'
import { SessionProvider, useSession } from './session'
import { darkTheme, lightTheme } from './theme'

function useDark(): boolean {
  const q = '(prefers-color-scheme: dark)'
  const [dark, setDark] = useState(() => window.matchMedia?.(q).matches ?? false)
  useEffect(() => {
    const m = window.matchMedia?.(q)
    const on = () => setDark(m.matches)
    m?.addEventListener('change', on)
    return () => m?.removeEventListener('change', on)
  }, [])
  return dark
}

const PAGES: Record<string, () => ReactNode> = {
  '/': () => <Home />,
  '/setup': () => <Setup />,
  '/church': () => <ChurchDetailsPage />,
  '/structure': () => <StructurePage />,
  '/departments': () => <DepartmentsPage />,
  '/staff': () => <StaffPage />,
  '/roles': () => <RolesPage />,
  '/licence': () => <LicencePage />,
  '/audit': () => <Audit />,
  '/account': () => <Account />,
}

function Screens() {
  const { loading, me } = useSession()
  const path = usePath()
  if (loading) return <div style={{ padding: 32 }}><Loading /></div>
  if (!me) return <SignIn />
  if (me.must_set_up_two_step) return <SetUpTwoStep />
  if (me.must_change_password) return <ChangePassword />
  const page = PAGES[path] ?? PAGES['/']

  return <Shell>{page()}</Shell>
}

export function App() {
  const dark = useDark()
  return (
    <FluentProvider theme={dark ? darkTheme : lightTheme} style={{ height: '100%' }}>
      <SessionProvider>
        <Screens />
      </SessionProvider>
    </FluentProvider>
  )
}
