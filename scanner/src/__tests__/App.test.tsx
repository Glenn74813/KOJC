import { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, describe, expect, it } from 'vitest'
import App from '../App'
import { ScannerDB, META, setMeta } from '../db'
import { ScannerRuntime } from '../state/runtime'
import { makeConfig } from './helpers/fixtures'
import { bundleOf } from './helpers/mockServer'

;(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true

const dbs: ScannerDB[] = []
afterEach(async () => {
  document.body.innerHTML = ''
  for (const d of dbs.splice(0)) await d.delete()
})

async function render(rt: ScannerRuntime) {
  const el = document.createElement('div')
  document.body.appendChild(el)
  const root = createRoot(el)
  await act(async () => root.render(<App runtime={rt} />))
  await act(async () => {
    await rt.load()
  })
  return { el, root }
}

describe('App shell', () => {
  it('an unenrolled device shows the enrollment screen, not the scanner', async () => {
    const database = new ScannerDB('app-unenrolled')
    dbs.push(database)
    const rt = new ScannerRuntime({ database, autoStartSync: false, defaultServerUrl: 'http://localhost:8100' })
    const { el, root } = await render(rt)
    expect(el.textContent).toContain('This device is not enrolled')
    expect(el.textContent).toContain('Pairing code')
    expect(el.querySelector('[data-testid="gate-code"]')).toBeNull()
    expect(el.querySelector('video')).toBeNull()
    expect((el.querySelector('input') as HTMLInputElement).value).toBe('http://localhost:8100')
    act(() => root.unmount())
  })

  it('shows leftover unsynced scans with an export button after a wipe', async () => {
    const database = new ScannerDB('app-leftover')
    dbs.push(database)
    await database.scanQueue.put({ id: '01jabcdefghjkmnpqrstvwxyz0', createdAt: 1, payload: {} as never })
    const rt = new ScannerRuntime({ database, autoStartSync: false })
    const { el, root } = await render(rt)
    expect(el.textContent).toContain('1 scan from a previous enrollment was not uploaded')
    expect(el.textContent).toContain('Export scans (JSON)')
    act(() => root.unmount())
  })

  it('an enrolled device shows the gate banner and unsynced counter', async () => {
    const database = new ScannerDB('app-enrolled')
    dbs.push(database)
    await setMeta(META.token, 'd.s', database)
    await setMeta(META.deviceId, 'dev', database)
    await setMeta(META.bundle, bundleOf(makeConfig()), database)
    const rt = new ScannerRuntime({ database, autoStartSync: false })
    const { el, root } = await render(rt)
    expect(el.querySelector('[data-testid="gate-code"]')?.textContent).toBe('GATE G1')
    expect(el.querySelector('[data-testid="sync-strip"]')?.textContent).toContain('unsynced')
    expect(el.textContent).not.toContain('This device is not enrolled')
    act(() => root.unmount())
  })
})
