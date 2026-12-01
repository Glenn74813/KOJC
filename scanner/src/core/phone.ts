/** Philippine mobile numbers → +639XXXXXXXXX (mirror of app/app/Support/PhoneNumber.php). */
export function normalizePhPhone(input: string): string | null {
  const digits = input.replace(/\D+/g, '')
  if (digits.length === 12 && digits.startsWith('639')) return '+63' + digits.slice(2)
  if (digits.length === 11 && digits.startsWith('09')) return '+63' + digits.slice(1)
  if (digits.length === 10 && digits.startsWith('9')) return '+63' + digits
  return null
}
