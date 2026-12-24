/** Periods of the year, repeated every year, as [month, day] (both ends included). */
const SEASONS = [
  { name: 'snow', from: [12, 1], to: [1, 15] },
]

export function seasonOn(date) {
  const day = (date.getMonth() + 1) * 100 + date.getDate()
  const found = SEASONS.find(({ from, to }) => {
    const start = from[0] * 100 + from[1]
    const end = to[0] * 100 + to[1]
    // a period may run across the new year
    return start <= end ? day >= start && day <= end : day >= start || day <= end
  })
  return found?.name ?? null
}
