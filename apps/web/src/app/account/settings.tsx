"use client";

import { Download } from "lucide-react";
import { useState, type FormEvent } from "react";
import { useAccount } from "@/components/account-provider";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api";
import type { User } from "@/lib/types";
import { PayoutSettings } from "./payout-details";

export function AccountSettings({ user }: { user: User }) {
  const { refresh } = useAccount();
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [saving, setSaving] = useState(false);

  async function change(event: FormEvent<HTMLFormElement>, deletion = false) {
    event.preventDefault();
    const form = Object.fromEntries(new FormData(event.currentTarget));
    setError("");
    setMessage("");
    setSaving(true);
    try {
      if (deletion) {
        const response = await api<{ message: string }>("/me/deletion-request", { method: "POST", body: form });
        setMessage(response.message);
      } else {
        await api("/auth/me", { method: "PATCH", body: form });
        setMessage("Имя обновлено.");
      }
      refresh();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Изменения не сохранены.");
    } finally { setSaving(false); }
  }

  return <div className="stack narrow">
    <section className="panel stack">
      <h2>Профиль</h2><p className="muted">{user.email}</p>
      <form className="stack-sm" onSubmit={(event) => void change(event)}>
        <label className="field">Имя<input name="name" className="input" defaultValue={user.name} minLength={2} maxLength={80} required /></label>
        <div><Button type="submit" disabled={saving}>Сохранить имя</Button></div>
      </form>
    </section>
    {user.email_verified && <PayoutSettings />}
    <section className="panel stack">
      <h2>Данные аккаунта</h2><div><Button asChild variant="outline"><a href="/api/v1/me/export" download><Download size={18} aria-hidden="true" />Скачать свои данные</a></Button></div>
      {user.deletion_requested ? <p className="success">Запрос на удаление уже рассматривается.</p> : <details>
        <summary className="text-link cursor-pointer">Запросить удаление аккаунта</summary>
        <form className="stack mt-3" onSubmit={(event) => void change(event, true)}>
          <label className="field">Текущий пароль<input className="input" name="password" type="password" autoComplete="current-password" required /></label>
          <Button type="submit" variant="danger" disabled={saving}>Отправить запрос на удаление</Button>
        </form>
      </details>}
    </section>
    {message && <p className="success" role="status">{message}</p>}
    {error && <p className="alert" role="alert">{error}</p>}
  </div>;
}
