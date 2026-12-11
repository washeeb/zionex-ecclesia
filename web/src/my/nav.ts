import { navigate, setBase, usePath as useAt } from '@washeeb/zionex-office-ui'

// The member app's pages live under /my/ (Back and Forward work).
setBase('/my')

export const go = (path: string) => navigate(path)

export function usePath(): string {
  return useAt().path
}

export function useQuery(): URLSearchParams {
  return useAt().query
}
