"use client";

import dynamic from "next/dynamic";
import Link from "next/link";
import { ArrowLeft, ArrowRight, CarFront, Star, UsersRound } from "lucide-react";
import { useRouter } from "next/navigation";
import { useMemo, useRef, useState, type FormEvent } from "react";
import { useAccount } from "@/components/account-provider";
import { ReportForm } from "@/components/report-form";
import { tripHref } from "@/components/trip-card";
import { Button } from "@/components/ui/button";
import { api, useApi } from "@/lib/api";
import { duration, money, seatLabel, stopTime } from "@/lib/format";
import type { Booking, Coordinates, Result, Rows, Trip } from "@/lib/types";

const RouteMap = dynamic(() => import("@/components/route-map"), { ssr: false, loading: () => <div className="map-fallback" role="status">Загружаем карту…</div> });

export function TripDetail({ id, from, to }: { id: string; from?: string; to?: string }) {
  const query = new URLSearchParams();
  if (from && to) { query.set("from_stop_id", from); query.set("to_stop_id", to); }
  const { data, error, loading } = useApi<Result<Trip>>("/trips/" + id + "?" + query.toString());
  if (loading && !data) return <div className="site-width page"><p className="muted" role="status">Загружаем поездку…</p></div>;
  if (!data || error) return <div className="site-width narrow page stack"><h1 className="page-title">Поездка</h1><p className="alert" role="alert">{error?.message ?? "Поездка не найдена."}</p><Link className="text-link" href="/search">К поиску поездок</Link></div>;
  return <Detail trip={data.data} />;
}

type Review = { id: number; rating: number; body: string; name: string };

function Detail({ trip }: { trip: Trip }) {
  const { user } = useAccount();
  const { from, to, free_seats, price_minor } = trip.segment;
  const mapPoints = useMemo<Coordinates[]>(() => trip.stops.map((stop) => [stop.lng ?? stop.place.lng, stop.lat ?? stop.place.lat]), [trip.stops]);
  const reviews = useApi<Rows<Review>>("/drivers/" + trip.driver.id + "/reviews");
  return <div className="site-width page stack">
    <Link href="/search" className="row text-link"><ArrowLeft size={17} aria-hidden="true" />К поиску</Link>
    <div><h1 className="page-title">{from.place.name} <ArrowRight className="inline" size={32} aria-hidden="true" /> {to.place.name}</h1>
      <p className="lede">{stopTime(from, true)} — {stopTime(to, true)}{trip.duration_s ? " · " + duration(trip.duration_s) : ""}</p></div>
    <div className="two-column">
      <div className="stack">
        <section className="panel stack"><h2>Маршрут</h2>
          <ol className="stop-list">{trip.stops.map((stop) => <li key={stop.id}>
            <div className="spread"><strong>{stop.place.name}</strong><time className="muted small" dateTime={stop.planned_at ?? undefined}>{stopTime(stop, true)}</time></div>
            {stop.meeting_point && <p className="small muted">{stop.meeting_point}</p>}
          </li>)}</ol>
          <RouteMap points={mapPoints} geometry={trip.geometry} />
          {!trip.own && <p className="small muted">Точные места встречи по вашему участку появятся после подтверждения заявки.</p>}
        </section>
        <section className="panel stack">
          <h2>Водитель</h2><div className="row"><span className="avatar" aria-hidden="true">{trip.driver.name.slice(0, 1)}</span><strong>{trip.driver.name}</strong>
            {trip.driver.rating !== null && <span className="row small muted"><Star size={16} aria-hidden="true" />{trip.driver.rating} ({trip.driver.reviews_count})</span>}</div>
          <p className="row"><CarFront size={20} aria-hidden="true" />{trip.vehicle.make} {trip.vehicle.model}, {trip.vehicle.color.toLowerCase()}</p>
          {trip.notes && <p className="lede whitespace-pre-wrap break-words">{trip.notes}</p>}
          {reviews.data?.data.map((review) => <div className="group-border stack-sm" key={review.id}>
            <strong>{review.name} · {review.rating} из 5</strong><p className="lede break-words">{review.body}</p>
            {user?.email_verified && <ReportForm type="review" id={review.id} />}
          </div>)}
          {user?.email_verified && !trip.own && <ReportForm type="trip" id={trip.id} />}
        </section>
      </div>
      <aside className="panel stack" aria-label="Бронирование">
        <div><div className="trip-price">{money(price_minor)}</div><p className="muted small">за место на выбранном участке</p></div>
        <p className="row"><UsersRound size={19} aria-hidden="true" />{free_seats} {seatLabel(free_seats)} доступно</p>
        {trip.own ? <Button asChild variant="outline"><Link href="/account?tab=trips">Управлять поездкой</Link></Button> :
          trip.bookable ? <BookingForm trip={trip} /> : <p className="alert">Приём заявок на этот участок закрыт.</p>}
      </aside>
    </div>
  </div>;
}

function BookingForm({ trip }: { trip: Trip }) {
  const { user, loading } = useAccount();
  const { from, to, free_seats, price_minor } = trip.segment;
  const [seats, setSeats] = useState(1);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const key = useRef<string | null>(null);
  const router = useRouter();

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setBusy(true);
    setError("");
    key.current ??= crypto.randomUUID();
    try {
      const { data } = await api<Result<Booking>>("/trips/" + trip.id + "/bookings", {
        method: "POST", key: key.current, body: { from_stop_id: from.id, to_stop_id: to.id, seats, amount_minor: seats * price_minor, route_version: trip.route_version },
      });
      router.push("/bookings/" + data.id);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Заявка не отправлена.");
    } finally {
      setBusy(false);
    }
  }

  if (loading) return <p className="muted" role="status">Проверяем аккаунт…</p>;
  if (!user) return <Button asChild><Link href={"/auth/login?next=" + encodeURIComponent(tripHref(trip))}>Войти и подать заявку</Link></Button>;
  if (!user.email_verified) return <Button asChild variant="outline"><Link href="/account">Подтвердить почту</Link></Button>;

  return <form className="stack" onSubmit={submit}>
    <label className="field">Число мест<select className="select" value={seats} onChange={(event) => { setSeats(+event.target.value); key.current = null; }}>
      {Array.from({ length: free_seats }, (_, number) => <option value={number + 1} key={number}>{number + 1}</option>)}
    </select></label>
    <div className="spread"><span>Итого</span><strong className="trip-price">{money(seats * price_minor)}</strong></div>
    <p className="small muted">Способ расчёта можно выбрать в заявке после подтверждения водителем.</p>
    <Button type="submit" disabled={busy}>{busy ? "Отправляем…" : "Отправить заявку"}</Button>
    {error && <p className="alert" role="alert">{error}</p>}
  </form>;
}
