"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { api, useApi } from "@/lib/api";
import type { ModeratorAccount, Rows } from "@/lib/types";

const endpoint = "/moderation/accounts";
const statuses: Record<ModeratorAccount["status"], string> = {
  invited: "Ожидает подтверждения",
  active: "Активен",
  suspended: "Доступ ограничен",
};

export function ModeratorAccounts() {
  const { data, error, loading, refresh } = useApi<Rows<ModeratorAccount>>(endpoint);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [failure, setFailure] = useState("");

  async function send(path: string, form?: HTMLFormElement) {
    setMessage("");
    setFailure("");
    setBusy(true);
    try {
      const body = form ? Object.fromEntries(new FormData(form)) : undefined;
      await api(endpoint + path, { method: "POST", body });
      form?.reset();
      refresh();
      setMessage(form ? "Приглашение поставлено в очередь." : "Повторное приглашение поставлено в очередь.");
    } catch (problem) {
      setFailure(problem instanceof Error ? problem.message : "Не удалось отправить приглашение.");
    } finally {
      setBusy(false);
    }
  }

  return <section className="panel stack" aria-labelledby="moderation-team">
    <h2 id="moderation-team">Команда модерации</h2>
    <div className="grid-two items-start">
      <form className="stack-sm" onSubmit={(event) => { event.preventDefault(); void send("", event.currentTarget); }}>
        <label className="field">Имя модератора
          <input className="input" name="name" required minLength={2} maxLength={80} />
        </label>
        <label className="field">Электронная почта модератора
          <input className="input" name="email" type="email" required maxLength={200} />
        </label>
        <p className="small muted">Модератор получит приглашение и задаст пароль по ссылке из письма.</p>
        <div><Button type="submit" disabled={busy}>Отправить приглашение</Button></div>
      </form>
      <div className="stack-sm">
        {loading && !data && <p className="muted" role="status">Загружаем команду…</p>}
        {error && <p className="alert" role="alert">{error.message}</p>}
        <ul className="stack-sm">
          {data?.data.map((account) => <li className="group-border stack-sm" key={account.id}>
            <div className="row justify-between">
              <strong className="min-w-0 [overflow-wrap:anywhere]">{account.name}</strong>
              <span className="status">{statuses[account.status]}</span>
            </div>
            <p className="small muted [overflow-wrap:anywhere]">{account.email} · {account.is_admin ? "Администратор" : "Модератор"}</p>
            {account.status === "invited" && !account.is_admin && <div>
              <Button type="button" variant="outline" aria-label={"Отправить повторно — " + account.name} disabled={busy}
                onClick={() => void send("/" + account.id + "/resend")}>Отправить повторно</Button>
            </div>}
          </li>)}
        </ul>
      </div>
    </div>
    {message && <p className="success" role="status">{message}</p>}
    {failure && <p className="alert" role="alert">{failure}</p>}
  </section>;
}
