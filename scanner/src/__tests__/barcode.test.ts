// @vitest-environment node
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { beforeAll, describe, expect, it } from 'vitest'
import { prepareZXingModule, readBarcodes, writeBarcode } from 'zxing-wasm/full'
import vectors from '../core/__fixtures__/qr-vectors.json'
import { decodeQr } from '../core/qr'

// The WASM is loaded from node_modules — never from the network.
const require = createRequire(import.meta.url)
const wasmPath = require.resolve('zxing-wasm/full/zxing_full.wasm')

beforeAll(async () => {
  const buf = readFileSync(wasmPath)
  const wasmBinary = buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength)
  await prepareZXingModule({ overrides: { wasmBinary }, fireImmediately: true })
})

describe('barcode round trip through zxing-wasm (same engine as the barcode-detector ponyfill)', () => {
  it('QR: writes and reads back a K1 ticket payload unchanged', async () => {
    const payload = vectors.vectors[0].payload
    const out = await writeBarcode(payload, { format: 'QRCode', scale: 4 })
    expect(out.error).toBe('')
    const res = await readBarcodes(out.image!, { formats: ['QRCode'] })
    expect(res[0]?.text).toBe(payload)
    expect(decodeQr(res[0].text)?.ticketId).toBe(vectors.vectors[0].ticket_id)
  })

  it('Code 128: writes and reads back a 10-char short code', async () => {
    const out = await writeBarcode('7KQ2M9XH4C', { format: 'Code128', scale: 3 })
    expect(out.error).toBe('')
    const res = await readBarcodes(out.image!, { formats: ['Code128'] })
    expect(res[0]?.format).toBe('Code128')
    expect(res[0]?.text).toBe('7KQ2M9XH4C')
  })
})
