"use client";

import Link from "next/link";
import { useState, type ReactNode } from "react";
import { api } from "@/lib/api";
import { useAccount } from "./account-provider";
import { Button } from "./ui/button";

export function Access({ children, target, verified = true }: { children: ReactNode; target: string; verified?: boolean }) {
  const { user, loading } = useAccount();
  if (loading) return <p className="muted" role="status">Загружаем аккаунт…</p>;
  if (!user) return <div className="panel stack"><p>Для этого действия нужен аккаунт.</p>
    <div className="row"><Button asChild><Link href={"/auth/login?next=" + encodeURIComponent(target)}>Войти</Link></Button>
      <Button asChild variant="outline"><Link href={"/auth/register?next=" + encodeURIComponent(target)}>Зарегистрироваться</Link></Button></div></div>;
  if (verified && !user.email_verified) return <VerifyEmail email={user.email} />;
  return children;
}

export function VerifyEmail({ email }: { email: string }) {
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const { refresh } = useAccount();

  async function send() {
    setBusy(true);
    setError("");
    try {
      await api("/auth/email/verification-notification", { method: "POST" });
      setMessage("Ссылка отправлена. Проверьте почту.");
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Письмо не отправлено.");
    } finally {
      setBusy(false);
    }
  }

  return <section className="panel stack"><h2>Подтвердите почту</h2><p className="lede">Откройте ссылку, отправленную на {email}.</p>
    <div className="row"><Button type="button" onClick={send} disabled={busy}>Отправить ещё раз</Button>
      <Button type="button" onClick={refresh} variant="outline">Я подтвердил почту</Button></div>
    {message && <p className="success" role="status">{message}</p>}
    {error && <p className="alert" role="alert">{error}</p>}
  </section>;
}
