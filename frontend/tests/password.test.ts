import { describe, expect, it } from 'vitest'
import { ApiError, errorLabel } from '../src/api/client'
import { isValidNewPassword, newPasswordMessage } from '../src/utils/password'

describe('new account password policy', () => {
  it.each([
    ['abcde', false],
    ['abcdef', true],
    ['🂡'.repeat(5), false],
    ['🂡'.repeat(6), true],
    ['界'.repeat(24), true],
    ['界'.repeat(24) + 'a', false],
    ['abcdef\0', false],
    ['abcdef\uD800', false],
  ])('checks Unicode code points and UTF-8 bytes for %j', (password, valid) => {
    expect(isValidNewPassword(password)).toBe(valid)
  })

  it('shows the same message for local validation and the server error', () => {
    expect(errorLabel(new ApiError('INVALID_PASSWORD', 400))).toBe(newPasswordMessage)
  })
})
