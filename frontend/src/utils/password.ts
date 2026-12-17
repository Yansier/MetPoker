const minimumCharacters = 6
const maximumBytes = 72

export const newPasswordMessage = '新密码须至少包含 6 个字符，最多 72 个 UTF-8 字节，且不能包含空字符（NUL）。'

export function isValidNewPassword(password: string): boolean {
  return !/[\u0000\uD800-\uDFFF]/u.test(password)
    && new TextEncoder().encode(password).length <= maximumBytes
    && Array.from(password).length >= minimumCharacters
}
