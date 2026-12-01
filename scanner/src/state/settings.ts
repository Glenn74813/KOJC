export type HidTerminator = 'Enter' | 'Tab' | 'none'

export interface Settings {
  sound: boolean
  vibration: boolean
  hidTerminator: HidTerminator
  /** keys arriving slower than this are treated as human typing */
  hidMaxInterKeyMs: number
  cameraId: string | null
}

export const DEFAULT_SETTINGS: Settings = {
  sound: true,
  vibration: true,
  hidTerminator: 'Enter',
  hidMaxInterKeyMs: 50,
  cameraId: null,
}
