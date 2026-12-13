"use client";

import Link from "next/link";
import { ArrowLeft, MapPin, Send, UsersRound } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { Access } from "@/components/access";
import { useAccount } from "@/components/account-provider";
import { ReportForm } from "@/components/report-form";
import { Button } from "@/components/ui/button";
import { api, useApi } from "@/lib/api";
import { money, seatLabel, statusLabel, stopTime } from "@/lib/format";
import type { Booking, Message, Result, Rows } from "@/lib/types";
import { BookingPayment } from "./booking-payment";

const names: Record<string, string> = {
  confirm: "Подтвердить заявку", reject: "Отклонить заявку", cancel: "Отменить бронь",
  board: "Отметить посадку", arrive: "Отметить прибытие", no_show: "Отметить неявку",
};

export function BookingScreen({ id, returned }: { id: string; returned: boolean }) {
  return <div className="site-width page stack">
    <Link href="/account" className="row text-link"><ArrowLeft size={17} aria-hidden="true" />К кабинету</Link>
    <h1 className="page-title">Заявка на поездку</h1>
    <Access target={"/bookings/" + id + (returned ? "?payment=return" : "")}><BookingDetails id={id} returned={returned} /></Access>
  </div>;
}

function BookingDetails({ id, returned }: { id: string; returned: boolean }) {
  const { data, error, loading, refresh } = useApi<Result<Booking>>("/bookings/" + id);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState("");

  async function change(action: string) {
    if (["cancel", "reject", "no_show"].includes(action) && !window.confirm(names[action] + "?")) return;
    setActionError("");
    setBusy(true);
    try {
      await api("/bookings/" + id + "/transition", { method: "POST", body: { action } });
      refresh();
    } catch (failure) {
      setActionError(failure instanceof Error ? failure.message : "Статус не изменился.");
    } finally { setBusy(false); }
  }

  if (!data) return error ? <p className="alert" role="alert">{error.message}</p> : <p className="muted" role="status">Загружаем заявку…</p>;
  const booking = data.data;
  return <div className="two-column">
    <div className="stack">
      <section className="panel stack">
        <div className="spread"><h2>{booking.from.place.name} → {booking.to.place.name}</h2>
          <span className={"status " + booking.status}>{statusLabel[booking.status]}</span></div>
        <p className="lede">{booking.role === "driver" ? "Пассажир " + booking.passenger.name : "Водитель " + booking.trip.driver.name}</p>
        <ol className="stop-list">{[booking.from, booking.to].map((stop, index) => <li key={stop.id}>
          <div className="spread"><strong>{index === 0 ? "Посадка" : "Высадка"} · {stop.place.name}</strong><time className="small muted" dateTime={stop.planned_at ?? undefined}>{stopTime(stop, true)}</time></div>
          {stop.meeting_point && <div className="row muted small"><MapPin size={16} aria-hidden="true" />{stop.meeting_point}
            {stop.lat !== undefined && stop.lng !== undefined && <span>({stop.lat}, {stop.lng})</span>}</div>}
        </li>)}</ol>
        {booking.status === "requested" && <p className="small muted">Водитель ещё рассматривает заявку. Место закрепится после подтверждения.</p>}
        {booking.actions.length > 0 && <div className="row">{booking.actions.map((action) =>
          <Button type="button" disabled={busy || loading} variant={action === "cancel" || action === "reject" ? "danger" : "primary"} onClick={() => void change(action)} key={action}>{names[action] ?? action}</Button>)}</div>}
        {(error || actionError) && <p className="alert" role="alert">{error?.message ?? actionError}</p>}
      </section>
      {booking.can_read_messages && <Conversation id={id} writable={booking.can_message} />}
      {booking.can_review && <ReviewForm id={id} saved={refresh} />}
    </div>
    <aside className="panel stack">
      <h2>Детали брони</h2><p className="row"><UsersRound size={18} aria-hidden="true" />{booking.seats} {seatLabel(booking.seats)}</p>
      <div className="spread"><span>Итого</span><strong className="trip-price">{money(booking.amount_minor)}</strong></div>
      <BookingPayment key={booking.id} booking={booking} returned={returned} refresh={refresh} />
      {booking.history.length > 0 && <div className="stack-sm group-border"><h3>История заявки</h3>
        <ol className="stack-sm">{booking.history.map((entry, index) => <li key={index}><span>{statusLabel[entry.status]}</span>{entry.reason && <p className="small muted">{entry.reason}</p>}</li>)}</ol></div>}
      <ReportForm type="booking" id={booking.id} />
    </aside>
  </div>;
}

function Conversation({ id, writable }: { id: string; writable: boolean }) {
  const { user } = useAccount();
  const { data, error, refresh } = useApi<Rows<Message>>("/bookings/" + id + "/messages");
  const [busy, setBusy] = useState(false);
  const [sendError, setSendError] = useState("");

  useEffect(() => {
    if (!writable) return;
    const timer = setInterval(refresh, 8000);
    return () => clearInterval(timer);
  }, [refresh, writable]);

  async function send(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    setBusy(true);
    setSendError("");
    try {
      await api("/bookings/" + id + "/messages", { method: "POST", body: { body: new FormData(form).get("body") } });
      form.reset();
      refresh();
    } catch (failure) {
      setSendError(failure instanceof Error ? failure.message : "Сообщение не отправлено.");
    } finally { setBusy(false); }
  }

  return <section className="panel stack"><h2>Переписка</h2>
    {data?.data.length === 0 && <p className="muted">Сообщений пока нет.</p>}
    <div className="messages" role="log" aria-label="Сообщения">{data?.data.map((message) => <div key={message.id} className={"message" + (message.author.id === user?.id ? " mine" : "")}>
      <strong className="small">{message.author.name}</strong><p>{message.body}</p>
    </div>)}</div>
    {writable ? <form className="stack-sm" onSubmit={send}><label className="field">Сообщение<textarea className="textarea" name="body" maxLength={1500} required /></label>
      <div><Button type="submit" disabled={busy}><Send size={17} aria-hidden="true" />Отправить сообщение</Button></div></form> : <p className="small muted">Переписка закрыта.</p>}
    {(error || sendError) && <p className="alert" role="alert">{error?.message ?? sendError}</p>}
  </section>;
}

function ReviewForm({ id, saved }: { id: string; saved: () => void }) {
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError("");
    setBusy(true);
    const form = Object.fromEntries(new FormData(event.currentTarget));
    try {
      await api("/bookings/" + id + "/reviews", { method: "POST", body: { rating: Number(form.rating), body: form.body } });
      saved();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Отзыв не отправлен.");
    } finally { setBusy(false); }
  }
  return <section className="panel stack"><h2>Оставить отзыв</h2><form className="stack-sm" onSubmit={submit}>
    <label className="field">Оценка<select name="rating" className="select" defaultValue="5"><option>5</option><option>4</option><option>3</option><option>2</option><option>1</option></select></label>
    <label className="field">Отзыв<textarea className="textarea" name="body" maxLength={1000} required /></label>
    <div><Button type="submit" disabled={busy}>Опубликовать отзыв</Button></div>
    {error && <p className="alert" role="alert">{error}</p>}
  </form></section>;
}
