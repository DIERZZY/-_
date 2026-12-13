export const authHeadings = {
  login: "Вход",
  register: "Регистрация",
  forgot: "Восстановление пароля",
  reset: "Новый пароль",
} as const;

export type AuthMode = keyof typeof authHeadings;

export function isAuthMode(value: string): value is AuthMode {
  return Object.hasOwn(authHeadings, value);
}
