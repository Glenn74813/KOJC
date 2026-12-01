import { createContext, useContext, useSyncExternalStore } from 'react'
import type { RuntimeState, ScannerRuntime } from '../state/runtime'

export const RuntimeContext = createContext<ScannerRuntime | null>(null)

export function useRuntime(): ScannerRuntime {
  const rt = useContext(RuntimeContext)
  if (!rt) throw new Error('RuntimeContext missing')
  return rt
}

export function useRuntimeState(): RuntimeState {
  const rt = useRuntime()
  return useSyncExternalStore(rt.subscribe, rt.getState, rt.getState)
}
