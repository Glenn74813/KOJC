import Dexie, { type EntityTable } from 'dexie'
import type { AdmissionState, CheckinEvent, LocalTicket } from '../core/types'

export type { AdmissionState, LocalTicket } from '../core/types'

/** Small key/value store: enrollment state, config bundle, sync cursors, settings. */
export interface MetaEntry {
  key: string
  value: unknown
}

/** A scan waiting to be uploaded. Removed only after the server acknowledges (or rejects) it. */
export interface QueuedScan {
  id: string // ULID generated on the device = idempotency key
  createdAt: number
  payload: CheckinEvent
  attempts?: number
}

/** The device's ECDSA P-256 key. The private key is non-extractable; IndexedDB stores the CryptoKey object itself. */
export interface DeviceKeyRow {
  id: 'device'
  privateKey: CryptoKey
  publicKey: CryptoKey
  publicKeySpki: string
}

export class ScannerDB extends Dexie {
  meta!: EntityTable<MetaEntry, 'key'>
  scanQueue!: EntityTable<QueuedScan, 'id'>
  tickets!: EntityTable<LocalTicket, 'id'>
  admissions!: EntityTable<AdmissionState, 'ticketId'>
  deviceKey!: EntityTable<DeviceKeyRow, 'id'>

  constructor(name = 'kojc-scanner') {
    super(name)
    this.version(1).stores({
      meta: 'key',
      scanQueue: 'id, createdAt',
      tickets: 'id, &shortCode',
    })
    this.version(2).stores({
      meta: 'key',
      scanQueue: 'id, createdAt',
      tickets: 'id, &shortCode, phoneHash, gen',
      admissions: 'ticketId',
      deviceKey: 'id',
    })
    // v3: tickets know their group. Phones updated from v2 download the ticket list again to learn the groups.
    this.version(3)
      .stores({
        meta: 'key',
        scanQueue: 'id, createdAt',
        tickets: 'id, &shortCode, phoneHash, gen, groupId',
        admissions: 'ticketId',
        deviceKey: 'id',
      })
      .upgrade((tx) => tx.table('meta').put({ key: 'fullDownloadDone', value: false }))
  }
}

export const db = new ScannerDB()

export async function getMeta<T>(key: string, fallback: T, database: ScannerDB = db): Promise<T> {
  const row = await database.meta.get(key)
  return row === undefined ? fallback : (row.value as T)
}

export async function setMeta(key: string, value: unknown, database: ScannerDB = db): Promise<void> {
  await database.meta.put({ key, value })
}

/** Meta keys (one place so wipe() knows what to keep). */
export const META = {
  token: 'token',
  deviceId: 'deviceId',
  deviceUuid: 'deviceUuid',
  serverUrl: 'serverUrl',
  backupServerUrl: 'backupServerUrl',
  useBackup: 'useBackup',
  bundle: 'configBundle',
  bundlePublicKey: 'bundlePublicKey',
  bundleVerified: 'bundleVerified',
  deltaSeq: 'ticketDeltaSeq',
  ticketGen: 'ticketGen',
  fullDownloadDone: 'fullDownloadDone',
  admissionsCursor: 'admissionsCursor',
  /** "server URL|event id" the ticket list and the delta/admission cursors belong to */
  cursorScope: 'cursorScope',
  lastSyncAt: 'lastSyncAt',
  lastUploadAt: 'lastUploadAt',
  lastHeartbeatAt: 'lastHeartbeatAt',
  clockOffsetMs: 'clockOffsetMs',
  leaseExpiresAt: 'leaseExpiresAt',
  suspended: 'suspended',
  settings: 'settings',
  wipedReason: 'wipedReason',
  pinLockout: 'pinLockout',
} as const

/** Kept across a wipe: the phone's identity and the operator's preferences. */
const KEEP_ON_WIPE: string[] = [META.deviceUuid, META.serverUrl, META.backupServerUrl, META.useBackup, META.settings]

/**
 * Removes event data, config, credentials and the device key (CREDENTIAL_INVALID / DEVICE_REVOKED / DEVICE_LOST).
 * The scan queue is deliberately KEPT: a scan stays queued until the server acknowledges it. Leftover scans can
 * be exported from the enrollment screen and are uploaded with the new credential after re-enrollment.
 */
export async function wipeDevice(reason: string, database: ScannerDB = db): Promise<void> {
  await database.transaction('rw', [database.meta, database.tickets, database.admissions, database.deviceKey], async () => {
    await Promise.all([database.tickets.clear(), database.admissions.clear(), database.deviceKey.clear()])
    const keys = (await database.meta.toCollection().primaryKeys()) as string[]
    await database.meta.bulkDelete(keys.filter((k) => !KEEP_ON_WIPE.includes(k)))
    await database.meta.put({ key: META.wipedReason, value: reason })
  })
}
