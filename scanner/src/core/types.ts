/** Shapes from docs/device-api.md. Field names follow the wire format (snake_case). */
import type { InputMethod, ResultCode } from './resultCodes'

export type ReentryPolicy = 'none' | 'exit_scan_required' | 'unlimited'
export type GateType = 'entry' | 'exit' | 'entry_exit' | 'internal_checkpoint'

export interface ConfigGate {
  id: string
  code: string
  name: string
  type: GateType
  status: 'active' | 'inactive' | string
}

export interface ConfigSeatGroup {
  id: string
  code: string
  name: string
  color: string | null
  status: string
  allow_walkin: boolean
}

export interface ConfigAccess {
  seat_group_id: string
  gate_id: string
  is_primary: boolean
  from: string | null
  until: string | null
}

export interface ConfigTicketType {
  id: string
  code: string
  name: string
  is_walkin: boolean
  reentry_allowed: boolean | null
}

export interface ConfigKey {
  kid: number
  purpose: 'ticket' | 'walkin' | string
  public_key: string
  status: 'active' | 'retired' | string
}

export interface ConfigSupervisor {
  user_id: string
  name: string
  pin_salt: string
  pin_hash: string
  iterations: number
}

export interface ConfigEvent {
  id: string
  name: string
  status: string
  starts_at: string
  ends_at: string
  reentry_policy: ReentryPolicy
  duplicate_window_seconds: number | null
  config_version: number
  phone_salt: string
}

export interface ConfigPayload {
  v: number
  issued_at: string
  server_time_ms: number
  device: {
    id: string
    name: string | null
    type: string
    gate_id: string | null
    staff_user_id: string | null
    lease_expires_at: string | null
  }
  event: ConfigEvent | null
  gates: ConfigGate[]
  seat_groups: ConfigSeatGroup[]
  access: ConfigAccess[]
  ticket_types: ConfigTicketType[]
  keys: ConfigKey[]
  supervisors: ConfigSupervisor[]
}

export interface ConfigBundle {
  payload: string
  kid: number
  signature: string
}

/**
 * Wire row: [id, short_code, seat_group_id, ticket_type_id, status, credential_version, name, masked_phone, phone_hash, is_walkin, seat?,
 *            group_id?, group_leader?]
 */
export type TicketWireRow = [
  string,
  string | null,
  string | null,
  string | null,
  string,
  number,
  string | null,
  string | null,
  string | null,
  boolean,
  (string | null)?,
  (string | null)?,
  (boolean | null)?,
]

/** A downloaded ticket as stored on the phone. */
export interface LocalTicket {
  id: string
  shortCode?: string
  seatGroupId: string | null
  ticketTypeId: string | null
  status: string
  credentialVersion: number
  name: string
  /** lowercase name for substring search */
  nameLc: string
  maskedPhone: string | null
  phoneHash?: string
  isWalkin: boolean
  /** seat label in a numbered zone ("GA-01234"); absent for free seating */
  seat?: string
  /** group registrations: the group (one QR, the leader's, admits everyone after an ID check) */
  groupId?: string
  /** this ticket's QR is the one the group received */
  groupLeader?: boolean
  /** download generation; rows from older generations are purged after a full re-download */
  gen: number
}

/** Who is inside, per ticket (local scans merged with the server admissions feed). */
export interface AdmissionState {
  ticketId: string
  state: 'inside' | 'outside'
  /** unix ms of the first admission we know of (null if only known from the server feed) */
  firstAdmittedAt: number | null
  firstGateId: string | null
  firstDeviceId: string | null
  firstCheckinId: string | null
  /** unix ms of the latest in/out event we know of */
  lastEventAt: number
  lastDeviceId: string | null
  source: 'local' | 'server'
}

export interface CheckinEvent {
  id: string
  event_id: string
  ticket_id: string | null
  raw_code_hash: string | null
  input_method: InputMethod
  direction: 'in' | 'out'
  result_code: ResultCode
  seat_group_id: string | null
  assigned_gate_id: string | null
  scanned_gate_id: string | null
  operator_user_id: string | null
  override_by: string | null
  override_reason: string | null
  overrides_checkin_id: string | null
  device_scanned_at: number
  config_version: number
}
