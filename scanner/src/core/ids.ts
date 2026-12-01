import { monotonicFactory } from 'ulid'

const factory = monotonicFactory()

/** Lowercase monotonic ULID — check-in event ids double as the server idempotency key. */
export function newUlid(now: number = Date.now()): string {
  return factory(now).toLowerCase()
}
