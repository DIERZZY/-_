"use client";

import Link from "next/link";
import { ArrowRight, Bell, CarFront, LogOut, Plus } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState, type FormEvent } from "react";
import { Access, VerifyEmail } from "@/components/access";
import { useAccount } from "@/components/account-provider";
import { Pagination } from "@/components/pagination";
import { Button } from "@/components/ui/button";
import { api, useApi } from "@/lib/api";
import { money, statusLabel, stopTime } from "@/lib/format";
import type { Booking, Notice, Page, Result, Rows, Trip } from "@/lib/types";
import { VehiclePanel } from "./vehicles";
import { AccountSettings } from "./settings";

const sections = { bookings: "Мои брони", trips: "Мои поездки", requests: "Заявки", vehicles: "Автомобили", notices: "Уведомления", settings: "Настройки" };
type Section = keyof typeof sections;

export function AccountScreen({ tab }: { tab: string }) {
  const current: Section = Object.hasOwn(sections, tab) ? tab as Section : "bookings";
  return <div className="site-width page stack">
    <h1 className="page-title">Личный кабинет</h1>
    <Access target={"/account?tab=" + current} verified={false}><Cabinet current={current} /></Access>
  </div>;
}

function Cabinet({ current }: { current: Section }) {
  const { user, refresh } = useAccount();
  const router = useRouter();
  const [logoutError, setLogoutError] = useState("");

  async function logout() {
    try {
      await api("/auth/logout", { method: "POST" });
      refresh();
      router.replace("/");
    } catch (failure) {
      setLogoutError(failure instanceof Error ? failure.message : "Не удалось выйти.");
    }
  }

  if (!user) return null;
  return <>
    <div className="spread"><p className="lede">{user.name}</p><Button type="button" variant="quiet" onClick={logout}><LogOut size={17} aria-hidden="true" />Выйти</Button></div>
    {logoutError && <p className="alert" role="alert">{logoutError}</p>}
    <nav className="tabs" aria-label="Разделы кабинета">
      {Object.entries(sections).map(([name, label]) => <Link key={name} href={"/account?tab=" + name} aria-current={current === name ? "page" : undefined}>{label}</Link>)}
      {(user.is_moderator || user.is_admin) && <Link href="/moderation">Модерация</Link>}
    </nav>
    {current === "settings" ? <AccountSettings user={user} /> :
      !user.email_verified ? <VerifyEmail email={user.email} /> :
        current === "vehicles" ? <VehiclePanel /> :
          current === "trips" ? <DriverTrips /> :
            current === "notices" ? <Notices /> : <BookingList key={current} driver={current === "requests"} />}
  </>;
}

function BookingList({ driver }: { driver: boolean }) {
  const [page, setPage] = useState(1);
  const { data, error, loading } = useApi<Page<Booking>>("/me/bookings?role=" + (driver ? "driver" : "passenger") + "&page=" + page);
  return <section className="stack" aria-label={driver ? "Заявки" : "Мои брони"}>
    <h2>{driver ? "Заявки на ваши поездки" : "Мои брони"}</h2>
    {loading && <p className="muted" role="status">Загружаем заявки…</p>}
    {error && <p className="alert" role="alert">{error.message}</p>}
    {data?.data.length === 0 && <p className="panel muted">{driver ? "На ваши поездки пока нет заявок." : "У вас пока нет броней."}</p>}
    {data?.data.map((booking) => <article className="panel stack-sm" key={booking.id}>
      <div className="spread"><h3>{booking.from.place.name} → {booking.to.place.name}</h3><span className={"status " + booking.status}>{statusLabel[booking.status]}</span></div>
      <p className="muted">{stopTime(booking.from, true)} · {driver ? booking.passenger.name : booking.trip.driver.name} · {money(booking.amount_minor)}</p>
      <Link className="text-link row" href={"/bookings/" + booking.id}>Открыть заявку <ArrowRight size={16} aria-hidden="true" /></Link>
    </article>)}
    {data && <Pagination page={page} last={data.meta.last_page} set={setPage} />}
  </section>;
}

function DriverTrips() {
  const [page, setPage] = useState(1);
  const { data, error, loading, refresh } = useApi<Page<Trip>>("/me/trips?page=" + page);
  return <section className="stack">
    <div className="spread"><h2>Мои поездки</h2><Button asChild><Link href="/offer"><Plus size={18} aria-hidden="true" />Предложить поездку</Link></Button></div>
    {loading && <p className="muted" role="status">Загружаем поездки…</p>}
    {error && <p className="alert" role="alert">{error.message}</p>}
    {data?.data.length === 0 && <p className="panel muted">Создайте первую поездку, чтобы принимать заявки.</p>}
    {data?.data.map((trip) => <DriverTrip key={trip.id} trip={trip} refresh={refresh} />)}
    {data && <Pagination page={page} last={data.meta.last_page} set={setPage} />}
  </section>;
}

function DriverTrip({ trip, refresh }: { trip: Trip; refresh: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const router = useRouter();
  const actions = trip.actions ?? [];

  async function action(value: string, reason?: string) {
    setBusy(true);
    setError("");
    try {
      if (value === "copy") {
        const { data } = await api<Result<Trip>>("/trips/" + trip.id + "/copy", { method: "POST" });
        router.push("/offer?trip_id=" + data.id);
      } else {
        await api("/trips/" + trip.id + "/transition", { method: "POST", body: { action: value, reason } });
        refresh();
      }
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Действие не выполнено.");
    } finally { setBusy(false); }
  }

  function close(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    void action(actions.includes("cancel") ? "cancel" : "abort", String(new FormData(event.currentTarget).get("reason") ?? ""));
  }

  return <article className="panel stack-sm">
    <div className="spread"><h3>{trip.segment.from.place.name} → {trip.segment.to.place.name}</h3><span className={"status " + trip.status}>{statusLabel[trip.status]}</span></div>
    <p className="muted row"><CarFront size={17} aria-hidden="true" />{trip.vehicle.make} {trip.vehicle.model} · {stopTime(trip.segment.from, true)}</p>
    <div className="row">
      {actions.includes("edit") ? <Button asChild variant="outline"><Link href={"/offer?trip_id=" + trip.id}>Открыть черновик</Link></Button> :
        <Button asChild variant="outline"><Link href={"/trips/" + trip.id}>Открыть поездку</Link></Button>}
      {actions.includes("start") && <Button disabled={busy} type="button" onClick={() => void action("start")}>Отметить выезд</Button>}
      {actions.includes("finish") && <Button disabled={busy} type="button" onClick={() => void action("finish")}>Завершить поездку</Button>}
      {actions.includes("copy") && <Button disabled={busy} type="button" variant="quiet" onClick={() => void action("copy")}>Создать копию</Button>}
    </div>
    {(actions.includes("cancel") || actions.includes("abort")) && <details>
      <summary className="text-link cursor-pointer">{actions.includes("cancel") ? "Отменить поездку" : "Прервать поездку"}</summary>
      <form className="stack-sm mt-2" onSubmit={close}><label className="field">Причина<textarea className="textarea" name="reason" maxLength={250} required /></label>
        <Button type="submit" variant="danger" disabled={busy}>Подтвердить</Button></form>
    </details>}
    {error && <p className="alert" role="alert">{error}</p>}
  </article>;
}

function Notices() {
  const { data, error, loading, refresh } = useApi<Rows<Notice>>("/me/notices");
  const [noticeError, setNoticeError] = useState("");
  async function mark(id: number) {
    try {
      await api("/me/notices/" + id + "/read", { method: "POST" });
      refresh();
    } catch (failure) {
      setNoticeError(failure instanceof Error ? failure.message : "Не удалось отметить уведомление.");
    }
  }
  return <section className="stack"><h2>Уведомления</h2>
    {loading && <p className="muted" role="status">Загружаем уведомления…</p>}
    {(error || noticeError) && <p className="alert" role="alert">{error?.message ?? noticeError}</p>}
    {data?.data.length === 0 && <p className="panel muted">Уведомлений пока нет.</p>}
    <div className="notice-list">{data?.data.map((notice) => <div className="panel stack-sm" key={notice.id}>
      <p className="row"><Bell size={17} aria-hidden="true" />{notice.body}</p>
      <div className="row">
        {notice.booking_id && <Link href={"/bookings/" + notice.booking_id} className="text-link">Открыть бронь</Link>}
        {!notice.read_at && <Button type="button" variant="quiet" onClick={() => void mark(notice.id)}>Отметить прочитанным</Button>}
      </div>
    </div>)}</div>
  </section>;
}
