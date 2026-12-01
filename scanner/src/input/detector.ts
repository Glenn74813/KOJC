/**
 * Barcode detector factory: native BarcodeDetector when it supports both QR and
 * Code 128, else the zxing-wasm ponyfill with the WASM served from our own
 * origin (bundled by Vite and precached by the service worker — never a CDN).
 */
import { BarcodeDetector as PonyfillDetector, prepareZXingModule } from 'barcode-detector/ponyfill'
import wasmUrl from 'zxing-wasm/reader/zxing_reader.wasm?url'

export const SCAN_FORMATS = ['qr_code', 'code_128'] as const

export interface Detected {
  rawValue: string
  format: string
}
export interface Detector {
  kind: 'native' | 'wasm'
  detect(source: HTMLVideoElement | HTMLCanvasElement | ImageBitmap): Promise<Detected[]>
}

let prepared = false
function prepareWasm(): void {
  if (prepared) return
  prepared = true
  prepareZXingModule({
    overrides: {
      locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? wasmUrl : prefix + path),
    },
  })
}

interface NativeDetectorCtor {
  new (o: { formats: string[] }): { detect(s: unknown): Promise<Detected[]> }
  getSupportedFormats(): Promise<string[]>
}

export async function createDetector(): Promise<Detector> {
  const Native = (globalThis as unknown as { BarcodeDetector?: NativeDetectorCtor }).BarcodeDetector
  if (Native && Native !== (PonyfillDetector as unknown)) {
    try {
      const supported = await Native.getSupportedFormats()
      if (SCAN_FORMATS.every((f) => supported.includes(f))) {
        const d = new Native({ formats: [...SCAN_FORMATS] })
        return { kind: 'native', detect: (s) => d.detect(s) }
      }
    } catch {
      /* fall through to wasm */
    }
  }
  prepareWasm()
  const d = new PonyfillDetector({ formats: [...SCAN_FORMATS] })
  return { kind: 'wasm', detect: async (s) => (await d.detect(s)).map((b) => ({ rawValue: b.rawValue, format: b.format })) }
}
