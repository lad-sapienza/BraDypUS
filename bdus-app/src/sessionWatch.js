/**
 * Ends the session in the UI when the JWT runs out.
 *
 * A page left open keeps working only as far as it needs no server: filters, dialogs, tabs
 * and toggles open and close but nothing loads, and the user sees a frozen interface. The
 * API client already redirects on a 401 and the router guard on a navigation, but neither
 * runs for those local actions. This checks the token on a timer and when the tab comes
 * back to the foreground (timers sleep in background tabs), and sends the user to the login
 * of the same application with a notice.
 */
import { getToken, clearToken, isExpired, decodePayload } from '@/token'

const POLL_MS = 15_000

export function startSessionWatch(router, auth) {
  function check() {
    const token = getToken()
    if (!token || !isExpired(token)) return
    const app = decodePayload(token)?.app
    clearToken()
    auth.user = null
    router.replace({ path: app ? `/${app}/login` : '/login', query: { expired: '1' } })
  }

  setInterval(check, POLL_MS)
  document.addEventListener('visibilitychange', () => { if (!document.hidden) check() })
  window.addEventListener('focus', check)
  return check
}
