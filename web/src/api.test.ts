import { describe, expect, it } from 'vitest'
import { messageOf } from './api'

describe('messageOf', () => {
  it('shows the first validation message, then the rule broken, then a plain one', () => {
    expect(messageOf({ errors: { email: ['Enter a valid e-mail address.'] }, message: 'x' }, 422)).toBe('Enter a valid e-mail address.')
    expect(messageOf({ message: 'This is the last owner.' }, 422)).toBe('This is the last owner.')
    expect(messageOf({ message: 'Server Error' }, 500)).toMatch(/went wrong on the server/)
    expect(messageOf({}, 403)).toBe('You may not do that.')
  })
})
