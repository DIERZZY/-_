"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { LockKeyhole } from "lucide-react";
import { useState, type FormEvent } from "react";
import { useAccount } from "@/components/account-provider";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api";
import { authHeadings, type AuthMode } from "./auth-modes";

function destination(value?: string) {
  return value?.startsWith("/") && !value.startsWith("//") && !value.includes("\\") && !/[\u0000-\u001f]/.test(value) ? value : "/account";
}

export function AuthForm({ mode, target, initialEmail, token }: { mode: AuthMode; target?: string; initialEmail?: string; token?: string }) {
  const router = useRouter();
  const account = useAccount();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const newPassword = mode === "register" || mode === "reset";
  const next = target ? "?next=" + encodeURIComponent(destination(target)) : "";

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    setError("");
    setBusy(true);
    try {
      if (mode === "forgot") {
        const result = await api<{ message: string }>("/auth/forgot-password", { method: "POST", body: form });
        setSuccess(result.message);
        return;
      }
      if (mode === "reset") {
        await api("/auth/reset-password", { method: "POST", body: { ...form, token } });
        setSuccess("Пароль обновлён. Теперь можно войти.");
        return;
      }
      await api("/auth/" + mode, { method: "POST", body: form });
      account.refresh();
      router.replace(destination(target));
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Запрос не выполнен.");
    } finally {
      setBusy(false);
    }
  }

  return <div className="site-width page">
    <div className="panel form-panel stack">
      <div className="eyebrow"><LockKeyhole size={17} aria-hidden="true" /> Личный кабинет</div>
      <h1 className="page-title">{authHeadings[mode]}</h1>
      {mode === "forgot" && <p className="lede">Укажите адрес, который использовали при регистрации.</p>}
      {success && <p className="success" role="status">{success}</p>}
      {error && <p className="alert" role="alert">{error}</p>}
      {!success && <form className="stack" onSubmit={submit}>
        {mode === "register" && <label className="field">Имя<input name="name" className="input" autoComplete="name" required minLength={2} maxLength={80} /></label>}
        <label className="field">Электронная почта<input type="email" name="email" className="input" defaultValue={initialEmail} autoComplete="email" required maxLength={200} /></label>
        {mode !== "forgot" && <label className="field">Пароль<input type="password" name="password" className="input" autoComplete={newPassword ? "new-password" : "current-password"} required minLength={newPassword ? 12 : undefined} maxLength={64} />
          {newPassword && <span className="field-note">Минимум 12 символов</span>}</label>}
        {newPassword && <label className="field">Повторите пароль<input type="password" name="password_confirmation" className="input" autoComplete="new-password" required minLength={12} maxLength={64} /></label>}
        {mode === "register" && <label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-1 accent-[var(--forest)]" name="accepted_terms" value="1" required />
          <span>Принимаю <Link href="/info/terms" className="text-link">условия сервиса</Link>. С правилами обработки данных можно ознакомиться в <Link href="/info/privacy" className="text-link">политике конфиденциальности</Link>.</span></label>}
        <Button type="submit" disabled={busy || (mode === "reset" && !token)}>{busy ? "Подождите…" : { login: "Войти", register: "Зарегистрироваться", forgot: "Отправить ссылку", reset: "Сохранить пароль" }[mode]}</Button>
        {mode === "reset" && !token && <p className="alert" role="alert">Откройте ссылку из письма или запросите новую.</p>}
      </form>}
      <div className="row spread small">
        {mode === "login" ? <><Link className="text-link" href={"/auth/register" + next}>Создать аккаунт</Link><Link className="text-link" href="/auth/forgot">Забыли пароль?</Link></> :
          <Link className="text-link" href={"/auth/login" + next}>Войти в аккаунт</Link>}
      </div>
    </div>
  </div>;
}
