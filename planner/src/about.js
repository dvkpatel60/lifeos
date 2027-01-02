import { numbers } from './schema.js'

const words = value => new Set((value.toLowerCase().match(/\p{L}{4,}/gu) ?? []))

/**
 * Returns a check for texts that leave the plan, such as web searches and playbooks: true when one uses a word or number
 * that only the user's own lines contain. Strict on purpose. A dropped search is listed as "not checked".
 */
export function tellsAbout(about, source) {
  const lines = [...about.situation, about.better_means, about.goal ?? ''].join('\n')
  const open = words(source), openNumbers = numbers(source)
  const own = new Set([...words(lines)].filter(word => !open.has(word)))
  const ownNumbers = numbers(lines).filter(number => !openNumbers.includes(number))
  return value => [...words(value)].some(word => own.has(word)) || numbers(value).some(number => ownNumbers.includes(number))
}
