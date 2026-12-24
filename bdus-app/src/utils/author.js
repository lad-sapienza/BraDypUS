/**
 * Who made a change, as the history shows it: the user name, or the label of the
 * API key marked as such. A user that no longer exists keeps the id.
 */
export function authorLabel(t, name, isKey, userId = null) {
  if (name) return isKey ? `${name} (${t('api_key')})` : name
  if (isKey) return t('api_key')
  return Number(userId) ? `#${userId}` : '—'
}
