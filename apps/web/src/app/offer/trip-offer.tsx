"use client";

import dynamic from "next/dynamic";
import { ArrowRight, MapPin, Plus, Trash2 } from "lucide-react";
import { useRouter } from "next/navigation";
import { useMemo, useState, type FormEvent } from "react";
import { Access } from "@/components/access";
import { PlacePicker } from "@/components/place-picker";
import { Button } from "@/components/ui/button";
import { VehicleFields, vehicleFromForm } from "@/components/vehicle-fields";
import { api, useApi } from "@/lib/api";
import { duration, localDate, money, stopTime } from "@/lib/format";
import type { Coordinates, Place, Result, Rows, Trip, Vehicle } from "@/lib/types";

const RouteMap = dynamic(() => import("@/components/route-map"), { ssr: false, loading: () => <div className="map-fallback" role="status">Загружаем карту…</div> });

type DraftStop = { key: number; place: Place | null; meeting: string; lat: string; lng: string };
const emptyStop = (key: number): DraftStop => ({ key, place: null, meeting: "", lat: "", lng: "" });

export function TripOffer({ id }: { id?: string }) {
  return <div className="site-width page stack">
    <div><h1 className="page-title">{id ? "Черновик поездки" : "Предложить поездку"}</h1><p className="lede">Укажите места посадки и высадки. Стоимость появится после расчёта маршрута.</p></div>
    <Access target={id ? "/offer?trip_id=" + id : "/offer"}><LoadDraft id={id} /></Access>
  </div>;
}

function LoadDraft({ id }: { id?: string }) {
  const vehicles = useApi<Rows<Vehicle>>("/vehicles");
  const draft = useApi<Result<Trip>>(id ? "/trips/" + id : null);
  if (vehicles.loading || draft.loading) return <p role="status" className="muted">Загружаем данные…</p>;
  if (vehicles.error || draft.error) return <p role="alert" className="alert">{vehicles.error?.message ?? draft.error?.message}</p>;
  if (draft.data && (!draft.data.data.own || draft.data.data.status !== "draft")) return <p className="alert" role="alert">Этот черновик недоступен для редактирования.</p>;
  const initial = draft.data?.data;
  const vehicle = initial
    ? vehicles.data?.data.find((item) => item.id === initial.vehicle.id) ?? initial.vehicle
    : vehicles.data?.data[0];
  return <DraftForm key={initial?.id ?? "new"} vehicle={vehicle} initial={initial} />;
}

function dateTime(iso: string, zone: string): string {
  const value = new Date(iso);
  const time = new Intl.DateTimeFormat("sv-SE", { timeZone: zone, hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(value);
  return localDate(zone, value) + "T" + time;
}

function DraftForm({ vehicle, initial }: { vehicle?: Partial<Vehicle>; initial?: Trip }) {
  const [trip, setTrip] = useState(initial);
  const [preview, setPreview] = useState(initial?.route_version ? initial : undefined);
  const initialSeats = vehicle?.seats ?? Math.max(3, initial?.offered_seats ?? 0);
  const [maxSeats, setMaxSeats] = useState(initialSeats);
  const [offered, setOffered] = useState(Math.min(initial?.offered_seats ?? 3, initialSeats));
  const [departure, setDeparture] = useState(initial ? dateTime(initial.starts_at, initial.stops[0].place.timezone) : "");
  const [notes, setNotes] = useState(initial?.notes ?? "");
  const [stops, setStops] = useState<DraftStop[]>(initial ? initial.stops.map((stop) => ({
    key: stop.id, place: stop.place, meeting: stop.meeting_point ?? "", lat: String(stop.lat ?? stop.place.lat), lng: String(stop.lng ?? stop.place.lng),
  })) : [emptyStop(1), emptyStop(2)]);
  const [active, setActive] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [feedback, setFeedback] = useState("");
  const router = useRouter();
  const targetStop = stops.find((stop) => stop.key === active);
  const selectedPoints = useMemo<Coordinates[]>(() => targetStop?.place ? [[Number(targetStop.lng || targetStop.place.lng), Number(targetStop.lat || targetStop.place.lat)]] : [], [targetStop]);
  const previewPoints = useMemo<Coordinates[]>(() => preview?.stops.map((stop) => [stop.lng ?? stop.place.lng, stop.lat ?? stop.place.lat]) ?? [], [preview]);

  function editStop(key: number, patch: Partial<DraftStop>) {
    setStops((items) => items.map((item) => item.key === key ? { ...item, ...patch } : item));
    setPreview(undefined);
  }

  function addStop() {
    setStops((items) => [...items.slice(0, -1), emptyStop(Math.max(...items.map((item) => item.key)) + 1), items[items.length - 1]]);
    setPreview(undefined);
  }

  async function save(quote: boolean, form: FormData) {
    setError("");
    setFeedback("");
    if (stops.some((stop) => !stop.place || !stop.meeting.trim() || !stop.lat || !stop.lng)
      || new Set(stops.map((stop) => stop.place?.id)).size !== stops.length || !departure) {
      setError("Выберите разные города, задайте точки встречи и укажите дату выезда.");
      return;
    }

    setBusy(true);
    setPreview(undefined);
    try {
      const { data } = await api<Result<Trip>>(trip ? "/trips/" + trip.id : "/trips", {
        method: trip ? "PATCH" : "POST",
        body: { vehicle: vehicleFromForm(form), offered_seats: offered, departure_local: departure, notes, revision: trip?.revision,
          stops: stops.map((stop) => ({ place_id: stop.place?.id, meeting_point: stop.meeting, lat: Number(stop.lat), lng: Number(stop.lng) })) },
      });
      setTrip(data);
      setFeedback("Черновик сохранён.");
      if (quote) {
        const calculated = await api<Result<Trip>>("/trips/" + data.id + "/quote", { method: "POST" });
        setTrip(calculated.data);
        setPreview(calculated.data);
        setFeedback("Маршрут и цена рассчитаны.");
      }
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Не удалось сохранить поездку.");
    } finally {
      setBusy(false);
    }
  }

  async function publish() {
    if (!preview?.route_version) return;
    setError("");
    setBusy(true);
    try {
      await api("/trips/" + preview.id + "/publish", { method: "POST", body: { route_version: preview.route_version } });
      router.push("/trips/" + preview.id);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Не удалось опубликовать поездку.");
    } finally {
      setBusy(false);
    }
  }

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const submitter = (event.nativeEvent as SubmitEvent).submitter;
    void save(submitter?.getAttribute("value") !== "draft", new FormData(event.currentTarget));
  }

  function changeCapacity(seats: number) {
    if (!Number.isInteger(seats) || seats < 1 || seats > 8) return;
    setMaxSeats(seats);
    setOffered((value) => Math.min(value, seats));
  }

  return <div className="two-column">
    <form className="panel stack" onSubmit={submit}>
      <h2>Маршрут и места</h2>
      <VehicleFields vehicle={{ ...vehicle, seats: initialSeats }} disabled={busy} onChange={() => setPreview(undefined)} onSeatsChange={changeCapacity} />
      <label className="field">Свободные места<select className="select" value={offered} onChange={(event) => { setOffered(+event.target.value); setPreview(undefined); }}>
        {Array.from({ length: maxSeats }, (_, index) => <option key={index}>{index + 1}</option>)}</select></label>
      <label className="field">Дата и время выезда<input className="input" type="datetime-local" value={departure} required onChange={(event) => { setDeparture(event.target.value); setPreview(undefined); }} />
        <span className="field-note">По местному времени точки отправления.</span></label>
      {stops.map((stop, index) => <fieldset key={stop.key} className="stack-sm group-border">
        <legend className="font-semibold pr-2">{index === 0 ? "Отправление" : index === stops.length - 1 ? "Прибытие" : "Промежуточная остановка " + index}</legend>
        <PlacePicker label={"Город " + (index + 1)} value={stop.place} onChange={(place) => editStop(stop.key, { place, lat: place ? String(place.lat) : "", lng: place ? String(place.lng) : "" })} />
        <label className="field">Место встречи {index + 1}<input className="input" required maxLength={180} placeholder="Например, главный вход автовокзала" value={stop.meeting} onChange={(event) => editStop(stop.key, { meeting: event.target.value })} /></label>
        <div className="grid-two">
          <label className="field">Широта {index + 1}<input className="input" type="number" step="any" min={-90} max={90} required value={stop.lat} onChange={(event) => editStop(stop.key, { lat: event.target.value })} /></label>
          <label className="field">Долгота {index + 1}<input className="input" type="number" step="any" min={-180} max={180} required value={stop.lng} onChange={(event) => editStop(stop.key, { lng: event.target.value })} /></label>
        </div>
        <div className="row">
          <Button type="button" variant="outline" aria-expanded={active === stop.key} disabled={!stop.place} onClick={() => setActive(active === stop.key ? null : stop.key)}>
            <MapPin size={17} aria-hidden="true" />{active === stop.key ? "Свернуть карту" : "Выбрать точку на карте"}</Button>
          {index > 0 && index < stops.length - 1 && <Button type="button" variant="quiet" onClick={() => { setStops(stops.filter((item) => item.key !== stop.key)); setPreview(undefined); }}>
            <Trash2 size={17} aria-hidden="true" />Убрать остановку</Button>}
        </div>
        {active === stop.key && selectedPoints.length > 0 && <RouteMap points={selectedPoints} label={"Точка " + (index + 1)}
          onPick={([lng, lat]) => editStop(stop.key, { lat: String(lat), lng: String(lng) })} />}
      </fieldset>)}
      {stops.length < 7 && <div><Button type="button" variant="outline" onClick={addStop}><Plus size={17} aria-hidden="true" />Добавить остановку</Button></div>}
      <label className="field">Комментарий для пассажиров<textarea className="textarea" maxLength={1200} value={notes} onChange={(event) => { setNotes(event.target.value); setPreview(undefined); }} /></label>
      <div className="row"><Button type="submit" disabled={busy}>Рассчитать маршрут</Button>
        <Button type="submit" value="draft" variant="outline" disabled={busy}>Сохранить черновик</Button></div>
      {feedback && <p className="success" role="status">{feedback}</p>}
      {error && <p className="alert" role="alert">{error}</p>}
    </form>
    <section className="panel stack" aria-label="Расчёт поездки"><h2>Расчёт поездки</h2>
      {!preview ? <p className="lede">После расчёта здесь появятся время на остановках, расстояние и стоимость одного места.</p> : <>
        <ol className="stop-list">{preview.stops.map((stop) => <li key={stop.id}><strong>{stop.place.name}</strong><p className="muted small">{stopTime(stop, true)}</p></li>)}</ol>
        <RouteMap points={previewPoints} geometry={preview.geometry} />
        <div className="spread"><span>{Math.round((preview.distance_m ?? 0) / 1000)} км · {duration(preview.duration_s)}</span><strong className="trip-price">{money(preview.segment.price_minor)}</strong></div>
        <p className="small muted">Цена одного места на полном маршруте. На промежуточный участок цена рассчитывается отдельно.</p>
        <Button type="button" disabled={busy} onClick={publish}>Опубликовать поездку <ArrowRight size={17} aria-hidden="true" /></Button>
      </>}
    </section>
  </div>;
}
