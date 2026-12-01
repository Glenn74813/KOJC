import { useEffect, useState } from 'react'

/**
 * Browser-reported connectivity. Note: "online" only means a network
 * interface is up — not that the on-site server is reachable. Real server
 * reachability is tracked by the sync loop (milestone M9).
 */
export function useOnlineStatus(): boolean {
  const [online, setOnline] = useState(() => (typeof navigator === 'undefined' ? true : navigator.onLine))

  useEffect(() => {
    const update = () => setOnline(navigator.onLine)
    window.addEventListener('online', update)
    window.addEventListener('offline', update)
    return () => {
      window.removeEventListener('online', update)
      window.removeEventListener('offline', update)
    }
  }, [])

  return online
}
