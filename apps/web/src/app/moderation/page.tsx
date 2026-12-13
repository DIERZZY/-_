"use client";

import { useState, type FormEvent } from "react";
import { Access } from "@/components/access";
import { useAccount } from "@/components/account-provider";
import { Pagination } from "@/components/pagination";
import { Button } from "@/components/ui/button";
import { api, useApi } from "@/lib/api";
import { money } from "@/lib/format";
import type { FuelRate, Page, Report, Rows, Result } from "@/lib/types";
import { ModeratorAccounts } from "./moderator-accounts";

export default function ModerationPage() {
  return <div className="site-width page stack"><h1 className="page-title">Модерация</h1><Access target="/moderation"><Moderation /></Access></div>;
}

function Moderation() {
  const { user } = useAccount();
  if (!user?.is_moderator && !user?.is_admin) return <p className="alert" role="alert">Для доступа нужны права модератора.</p>;
  return <>
    {user.is_admin && <ModeratorAccounts />}
    <div className="two-column"><ReportList /><FuelRates /></div>
  </>;
}

function ReportList() {
  const [page, setPage] = useState(1);
  const { data, error, loading, refresh } = useApi<Page<Report>>("/moderation/reports?page=" + page);
  return <section className="stack"><h2>Обращения</h2>
    {loading && <p className="muted" role="status">Загружаем обращения…</p>}
    {error && <p className="alert" role="alert">{error.message}</p>}
    {data?.data.length === 0 && <p className="panel muted">Обращений пока нет.</p>}
    {data?.data.map((report) => <ReportCard key={report.id} report={report} refresh={refresh} />)}
    {data && <Pagination page={data.meta.current_page} last={data.meta.last_page} set={setPage} label="Страницы обращений" />}
  </section>;
}

function ReportCard({ report, refresh }: { report: Report; refresh: () => void }) {
  const [view, setView] = useState(false);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const details = useApi<Result<{ messages: { body: string; created_at: string }[] }>>(view ? "/moderation/reports/" + report.id : null);
  const typeNames: Record<string, string> = { trip: "Поездка", booking: "Заявка", review: "Отзыв", user: "Аккаунт" };
  const statuses: Record<string, string> = { open: "На рассмотрении", dismissed: "Отклонено", resolved: "Решено" };
  const canHide = report.target_type === "trip" || report.target_type === "review";

  async function resolve(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const data = Object.fromEntries(new FormData(event.currentTarget));
    if (data.action === "erase_account" && !window.confirm("Обезличить данные аккаунта по этому запросу?")) return;
    setBusy(true);
    setError("");
    try {
      await api("/moderation/reports/" + report.id + "/resolve", { method: "POST", body: data });
      refresh();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Решение не сохранено.");
    } finally { setBusy(false); }
  }

  return <article className="panel stack-sm">
    <div className="spread"><h3>{typeNames[report.target_type]} №{report.target_id}</h3><span className="status">{statuses[report.status]}</span></div>
    <p className="small muted">Отправитель {report.reporter.name}</p><p className="whitespace-pre-wrap break-words">{report.body}</p>
    {report.target_type === "booking" && <div><Button type="button" variant="outline" aria-expanded={view} onClick={() => setView(!view)}>Материалы обращения</Button>
      {view && details.data && <div className="stack-sm mt-2">{details.data.data.messages.length === 0 ? <p className="muted">Сообщений нет.</p> :
        details.data.data.messages.map((message, index) => <p className="message" key={index}>{message.body}</p>)}</div>}
      {view && details.error && <p className="alert" role="alert">{details.error.message}</p>}</div>}
    {report.status === "open" && <form className="stack-sm group-border" onSubmit={resolve}>
      <label className="field">Решение<select name="action" className="select">
        <option value="resolve">Закрыть обращение</option><option value="dismiss">Отклонить</option>
        {canHide && <><option value={"hide_" + report.target_type}>Скрыть публикацию</option><option value="suspend_account">Ограничить аккаунт автора</option></>}
        {report.target_type === "user" && <option value="erase_account">Обезличить аккаунт</option>}
      </select></label>
      <label className="field">Причина<textarea className="textarea" name="reason" minLength={5} maxLength={500} required /></label>
      <Button type="submit" variant="outline" disabled={busy}>Сохранить решение</Button>
      {error && <p className="alert" role="alert">{error}</p>}
    </form>}
  </article>;
}

function FuelRates() {
  const { data, error, loading, refresh } = useApi<Rows<FuelRate>>("/moderation/fuel-rates");
  const [saveError, setSaveError] = useState("");
  const [busy, setBusy] = useState(false);
  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const values = Object.fromEntries(new FormData(form));
    setBusy(true);
    setSaveError("");
    try {
      await api("/moderation/fuel-rates", { method: "POST", body: { fuel_type: values.fuel_type, source: values.source, price_minor: Math.round(Number(values.price_rub) * 100) } });
      form.reset();
      refresh();
    } catch (failure) {
      setSaveError(failure instanceof Error ? failure.message : "Цена не добавлена.");
    } finally { setBusy(false); }
  }
  return <section className="panel stack"><h2>Цены топлива</h2>
    {loading && <p className="muted" role="status">Загружаем справочник…</p>}
    {(error || saveError) && <p className="alert" role="alert">{error?.message ?? saveError}</p>}
    {data?.data.slice(0, 6).map((rate) => <div key={rate.id} className="group-border"><div className="spread"><strong>{rate.fuel_type === "petrol" ? "Бензин" : "Дизель"}</strong>
      <span>{money(rate.price_minor)}/л</span></div><p className="small muted">{rate.source}</p></div>)}
    <form className="stack-sm group-border" onSubmit={save}>
      <label className="field">Топливо<select name="fuel_type" className="select"><option value="petrol">Бензин</option><option value="diesel">Дизель</option></select></label>
      <label className="field">Цена литра, ₽<input className="input" name="price_rub" type="number" step=".01" min=".01" max="1000" required /></label>
      <label className="field">Источник<input className="input" name="source" minLength={5} maxLength={500} required /></label>
      <Button type="submit" disabled={busy}>Добавить цену</Button>
    </form>
  </section>;
}
