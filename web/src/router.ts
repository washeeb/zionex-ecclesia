import { currentPath, navigate, setBase, setRecentKey, usePath as useAt } from '@washeeb/zionex-office-ui'

// Pages live under /app/ and move with the ZionEX navigation (Back and Forward work; unsaved changes ask first).
setBase('/app')
setRecentKey('ecclesia-recent')

export function go(path: string): void {
  navigate(path)
}

/** The page on screen, without /app ("/staff"). */
export function usePath(): string {
  return useAt().path
}

/** The page's query (?new=1 opens a page's add form; ?q= searches its list). */
export function useQuery(): URLSearchParams {
  return useAt().query
}

/** Once ?new= has opened its form, take it off the address so Back and a refresh don't open it again. */
export function clearQuery(): void {
  navigate(currentPath(), true)
}
