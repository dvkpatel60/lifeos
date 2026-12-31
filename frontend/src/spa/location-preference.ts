export const LOCATION_KEY = 'edi_location_v1'
export const LOCATION_CHANGED = 'lifeos-location-changed'
export interface Coordinates { latitude: number; longitude: number }

/** Two decimals is about a kilometre: enough for a forecast without saving an address. */
const coarse = (value: number) => Math.round(value * 100) / 100

export function savedLocation(value: string | null | undefined): Coordinates | null {
  if (!value || value === 'system') return null
  try {
    const data = JSON.parse(value) as Partial<Coordinates> | null
    return Number.isFinite(data?.latitude) && Number.isFinite(data?.longitude) ? { latitude: data!.latitude!, longitude: data!.longitude! } : null
  } catch { return null }
}

/** Asks the browser, which asks the person. Rejects with a message to show them. */
export function detectLocation(): Promise<Coordinates> {
  if (!window.isSecureContext || !navigator.geolocation) {
    return Promise.reject(new Error('Location needs HTTPS or localhost, in a browser that supports it.'))
  }
  return new Promise((resolve, reject) => navigator.geolocation.getCurrentPosition(
    ({ coords }) => resolve({ latitude: coarse(coords.latitude), longitude: coarse(coords.longitude) }),
    error => reject(new Error(error.code === error.PERMISSION_DENIED
      ? 'Location access is blocked. Allow it for this site in your browser settings.'
      : 'Your location could not be found. Try again.')),
    { timeout: 15000, maximumAge: 600000 },
  ))
}

export const browserTimezone = (): string => new Intl.DateTimeFormat().resolvedOptions().timeZone || ''
